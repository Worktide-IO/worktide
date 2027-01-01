<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\BusinessDocument;
use App\Entity\DunningLevel;
use App\Entity\Enum\Capability;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\Dunning\DunningNoticeFactory;
use App\Erp\Dunning\DunningPlanner;
use App\Erp\Sales\BusinessDocumentPoster;
use App\Erp\Sales\DocumentRuleException;
use App\Module\ModuleRegistry;
use App\Security\Voter\WorktidePermission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The dunning run (erp-plan 2.6, E4c).
 *
 * GET  /v1/dunning_proposals?workspace=…   invoices due for their next level today
 * POST /v1/dunning_notices                 {workspace, invoices: [iri…], post?: bool}
 *      drafts one notice per invoice at its next level, posts them if asked;
 *      each invoice succeeds or fails on its own — one bad invoice does not
 *      stop the run.
 *
 * Notices are ordinary business documents from then on: edited, posted,
 * sent and cancelled through the document endpoints.
 */
final class DunningController
{
    private const int MAX_INVOICES = 200;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly ModuleRegistry $modules,
        private readonly DunningPlanner $planner,
        private readonly DunningNoticeFactory $factory,
        private readonly BusinessDocumentPoster $poster,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route(path: '/v1/dunning_proposals', name: 'api_dunning_proposals', methods: ['GET'])]
    public function proposals(Request $request): JsonResponse
    {
        $ws = $this->workspace($request->query->get('workspace'));
        $items = [];
        foreach ($this->planner->proposals($ws, self::today()) as $p) {
            $customer = $p->invoice->getCustomer();
            $items[] = [
                'invoice' => [
                    '@id' => '/v1/business_documents/' . $p->invoice->getId()->toRfc4122(),
                    'id' => $p->invoice->getId()->toRfc4122(),
                    'number' => $p->invoice->getNumber(),
                    'documentDate' => $p->invoice->getDocumentDate()->format('Y-m-d'),
                    'dueDate' => $p->invoice->getDueDate()?->format('Y-m-d'),
                    'currency' => $p->invoice->getCurrency(),
                    'grossMinor' => $p->invoice->getGrossMinor(),
                    'openMinor' => $p->invoice->getOpenMinor(),
                    'dunnedLevel' => $p->invoice->getDunnedLevel(),
                    'dunnedOn' => $p->invoice->getDunnedOn()?->format('Y-m-d'),
                ],
                'customer' => $customer === null ? null : [
                    '@id' => '/v1/customers/' . $customer->getId()->toRfc4122(),
                    'name' => $customer->getName(),
                ],
                'level' => [
                    '@id' => '/v1/dunning_levels/' . $p->level->getId()->toRfc4122(),
                    'level' => $p->level->getLevel(),
                    'name' => $p->level->getName(),
                    'feeMinor' => $p->level->getFeeMinor(),
                ],
                'daysOverdue' => $p->daysOverdue,
                'draft' => $p->draft === null ? null : '/v1/business_documents/' . $p->draft->getId()->toRfc4122(),
            ];
        }

        return new JsonResponse(['items' => $items]);
    }

    #[Route(path: '/v1/dunning_notices', name: 'api_dunning_notices', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->user();
        try {
            $body = $request->toArray();
        } catch (\Throwable) {
            return $this->problem(400, 'The request body is not valid JSON.');
        }
        $ws = $this->workspace($body['workspace'] ?? null);
        $refs = $body['invoices'] ?? null;
        if (!\is_array($refs) || $refs === [] || \count($refs) > self::MAX_INVOICES || !array_is_list($refs)) {
            return $this->problem(422, 'Choose between 1 and {{ max }} invoices.', ['{{ max }}' => (string) self::MAX_INVOICES]);
        }
        $post = (bool) ($body['post'] ?? false);
        // Of the proposals, to pick each invoice's next level; a not-yet-due invoice can still be dunned on purpose.
        $levels = $this->em->getRepository(DunningLevel::class)->findBy(['workspace' => $ws, 'active' => true], ['level' => 'ASC']);
        $today = self::today();

        $results = [];
        foreach (array_unique(array_map(static fn ($r) => \is_string($r) ? basename($r) : '', $refs)) as $id) {
            $invoice = Uuid::isValid($id) ? $this->em->find(BusinessDocument::class, Uuid::fromString($id)) : null;
            if ($invoice === null || $invoice->getWorkspace() !== $ws) {
                $results[] = ['invoice' => $id, 'error' => $this->translator->trans('Document not found.', [], 'validators')];
                continue;
            }
            $level = null;
            foreach ($levels as $l) {
                if ($l->getLevel() > $invoice->getDunnedLevel()) {
                    $level = $l;
                    break;
                }
            }
            try {
                if ($level === null) {
                    throw new DocumentRuleException('Invoice {{ number }} has reached the last dunning level.', ['{{ number }}' => (string) $invoice->getNumber()], conflict: true);
                }
                $notice = $this->factory->draft($invoice, $level, $user, $today);
                if ($post) {
                    $this->poster->post($notice, $user);
                }
                $results[] = [
                    'invoice' => '/v1/business_documents/' . $invoice->getId()->toRfc4122(),
                    'notice' => [
                        '@id' => '/v1/business_documents/' . $notice->getId()->toRfc4122(),
                        'id' => $notice->getId()->toRfc4122(),
                        'number' => $notice->getNumber(),
                        'status' => $notice->getStatus()->value,
                        'totalMinor' => $notice->getDunningSnapshot()['totalMinor'] ?? null,
                    ],
                ];
            } catch (DocumentRuleException $e) {
                // Refused before any write, or — when posting failed — the notice stays a draft to fix.
                $results[] = [
                    'invoice' => '/v1/business_documents/' . $id,
                    'error' => $this->translator->trans($e->getMessage(), $e->parameters, 'validators'),
                ];
            }
        }
        $created = \count(array_filter($results, static fn ($r) => isset($r['notice'])));

        return new JsonResponse(['created' => $created, 'results' => $results], $created > 0 ? 201 : 422);
    }

    private static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today');
    }

    private function workspace(mixed $raw): Workspace
    {
        $id = \is_string($raw) ? basename($raw) : '';
        $ws = Uuid::isValid($id) ? $this->em->find(Workspace::class, Uuid::fromString($id)) : null;
        if ($ws === null
            || !$this->security->isGranted(WorktidePermission::VIEW, $ws)
            || !$this->modules->isEnabled($ws, WorkspaceModuleCode::Payments)
            || !$this->modules->isEnabled($ws, WorkspaceModuleCode::Sales)) {
            throw new NotFoundHttpException('Workspace not found.');
        }
        if (!$this->security->isGranted(Capability::PaymentManage->value, $ws)) {
            throw new AccessDeniedHttpException('You are not allowed to manage payments in this workspace.');
        }

        return $ws;
    }

    private function user(): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }

        return $user;
    }

    /** @param array<string, string> $parameters */
    private function problem(int $status, string $template, array $parameters = []): JsonResponse
    {
        return new JsonResponse([
            '@type' => 'Error',
            'title' => 'An error occurred',
            'status' => $status,
            'detail' => $this->translator->trans($template, $parameters, 'validators'),
        ], $status);
    }
}
