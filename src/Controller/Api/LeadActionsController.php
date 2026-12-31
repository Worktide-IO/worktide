<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Customer;
use App\Entity\Enum\CustomerStatus;
use App\Entity\Enum\LeadActivityChannel;
use App\Entity\Enum\LeadActivityType;
use App\Entity\Enum\LeadStageOutcome;
use App\Entity\Lead;
use App\Entity\LeadActivity;
use App\Entity\LeadContact;
use App\Entity\LeadPipelineStage;
use App\Entity\User;
use App\Repository\LeadPipelineStageRepository;
use App\Repository\WorkspaceMemberRepository;
use App\Security\Voter\WorktidePermission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * Acquisition actions on a {@see Lead}.
 *
 * A lead's stage is deliberately not writable through the generic PATCH: it
 * must only change through /stage, /document and /convert so every move leaves
 * a stage_change activity behind. The document endpoint validates the whole
 * request before mutating the lead, then flushes once.
 */
final class LeadActionsController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly LeadPipelineStageRepository $stageRepository,
        private readonly WorkspaceMemberRepository $workspaceMemberRepository,
    ) {}

    #[Route(
        '/v1/leads/{id}/stage',
        name: 'api_lead_set_stage',
        requirements: ['id' => Requirement::UUID_V7],
        methods: ['POST'],
    )]
    public function setStage(string $id, Request $request): JsonResponse
    {
        [$lead, $user] = $this->loadEditable($id);
        $raw = $this->json($request)['stage'] ?? null;
        $new = $this->resolveStage($lead, $raw);

        $this->moveStage($lead, $new, $user);
        $this->em->flush();

        return new JsonResponse([
            'id' => $lead->getId()?->toRfc4122(),
            'stage' => $new->getId()->toRfc4122(),
        ]);
    }

    #[Route(
        '/v1/leads/{id}/convert',
        name: 'api_lead_convert',
        requirements: ['id' => Requirement::UUID_V7],
        methods: ['POST'],
    )]
    public function convert(string $id): JsonResponse
    {
        [$lead, $user] = $this->loadEditable($id);
        if ($lead->getConvertedCustomer() !== null) {
            throw new ConflictHttpException('Lead already converted.');
        }

        $won = $this->stageRepository->findFirstByOutcome($lead->getWorkspace(), LeadStageOutcome::Won);
        if ($won === null) {
            throw new ConflictHttpException('No won stage configured for this workspace.');
        }

        $customer = (new Customer())
            ->setWorkspace($lead->getWorkspace())
            ->setName($lead->getName())
            ->setIsCompany($lead->isCompany())
            ->setStatus(CustomerStatus::Active);
        if ($lead->getEmail() !== null) {
            $customer->setEmail($lead->getEmail());
        }
        if ($lead->getPhone() !== null) {
            $customer->setPhone($lead->getPhone());
        }
        if ($lead->getWebsite() !== null) {
            $customer->setWebsite($lead->getWebsite());
        }
        $this->em->persist($customer);

        $lead->setConvertedCustomer($customer);
        $this->moveStage($lead, $won, $user, outcome: 'converted');
        $this->em->flush();

        return new JsonResponse([
            'leadId' => $lead->getId()?->toRfc4122(),
            'customerId' => $customer->getId()?->toRfc4122(),
        ], 201);
    }

    #[Route(
        '/v1/leads/{id}/document',
        name: 'api_lead_document',
        requirements: ['id' => Requirement::UUID_V7],
        methods: ['POST'],
    )]
    public function document(string $id, Request $request): JsonResponse
    {
        [$lead, $user] = $this->loadEditable($id);
        $data = $this->json($request);

        // Validate everything first so a rejected request writes nothing.
        if (!array_key_exists('type', $data) || !is_string($data['type'])) {
            throw new BadRequestHttpException('Invalid type.');
        }
        $type = LeadActivityType::tryFrom($data['type']);
        if ($type === null || in_array($type, [LeadActivityType::StageChange, LeadActivityType::Discovered, LeadActivityType::Enriched], true)) {
            throw new BadRequestHttpException('Invalid type.');
        }

        if (!array_key_exists('summary', $data) || !is_string($data['summary']) || trim($data['summary']) === '') {
            throw new BadRequestHttpException('Invalid summary.');
        }
        $summary = trim($data['summary']);

        $channel = null;
        if (array_key_exists('channel', $data) && $data['channel'] !== null) {
            if (!is_string($data['channel'])) {
                throw new BadRequestHttpException('Invalid channel.');
            }
            $channel = LeadActivityChannel::tryFrom($data['channel']);
            if ($channel === null) {
                throw new BadRequestHttpException('Invalid channel.');
            }
        }

        $contact = null;
        if (array_key_exists('contact', $data) && $data['contact'] !== null) {
            $contact = $this->resolveContact($lead, $data['contact']);
        }

        $occurredAt = new \DateTimeImmutable();
        if (array_key_exists('occurredAt', $data)) {
            $rawOccurredAt = $data['occurredAt'];
            if (!is_string($rawOccurredAt) || !preg_match('/^\d{4}-\d{2}-\d{2}/', $rawOccurredAt)) {
                throw new BadRequestHttpException('Invalid occurredAt.');
            }
            try {
                $occurredAt = new \DateTimeImmutable($rawOccurredAt);
            } catch (\Exception) {
                throw new BadRequestHttpException('Invalid occurredAt.');
            }
        }

        $newStage = null;
        if (array_key_exists('stage', $data) && $data['stage'] !== null) {
            $newStage = $this->resolveStage($lead, $data['stage']);
        }

        $nextStep = null;
        if (array_key_exists('nextStep', $data)) {
            $rawNextStep = $data['nextStep'];
            if ($rawNextStep !== null && !is_string($rawNextStep)) {
                throw new BadRequestHttpException('Invalid nextStep.');
            }
            $nextStep = $rawNextStep;
        }

        $nextStepDueOn = null;
        if (array_key_exists('nextStepDueOn', $data)) {
            $rawDue = $data['nextStepDueOn'];
            if ($rawDue !== null) {
                if (!is_string($rawDue)) {
                    throw new BadRequestHttpException('Invalid nextStepDueOn.');
                }
                $due = \DateTimeImmutable::createFromFormat('!Y-m-d', $rawDue);
                if ($due === false || $due->format('Y-m-d') !== $rawDue) {
                    throw new BadRequestHttpException('Invalid nextStepDueOn.');
                }
                $nextStepDueOn = $due;
            }
        }

        $nextStepAssignee = null;
        if (array_key_exists('nextStepAssignee', $data)) {
            $nextStepAssignee = $data['nextStepAssignee'] === null
                ? null
                : $this->resolveAssignee($lead, $data['nextStepAssignee']);
        }

        // Mutate only after every field has been validated.
        if ($newStage !== null) {
            $this->moveStage($lead, $newStage, $user, $occurredAt);
        }

        if (array_key_exists('nextStep', $data)) {
            $lead->setNextStep($nextStep);
        }
        if (array_key_exists('nextStepDueOn', $data)) {
            $lead->setNextStepDueOn($nextStepDueOn);
        }
        if (array_key_exists('nextStepAssignee', $data)) {
            $lead->setNextStepAssignee($nextStepAssignee);
        }

        $activity = (new LeadActivity())
            ->setLead($lead)
            ->setWorkspace($lead->getWorkspace())
            ->setType($type)
            ->setChannel($channel)
            ->setContact($contact)
            ->setOccurredAt($occurredAt)
            ->setActor($user)
            ->setPayload(['summary' => $summary]);
        $this->em->persist($activity);

        if ($type !== LeadActivityType::Note) {
            $lead->markContacted($occurredAt, $type);
            if ($contact !== null) {
                $contact->markContacted($occurredAt);
            }
        }

        $this->em->flush();

        return new JsonResponse([
            'activityId' => $activity->getId()?->toRfc4122(),
            'leadId' => $lead->getId()?->toRfc4122(),
            'stage' => $lead->getStage()?->getId()?->toRfc4122(),
            'nextStep' => $lead->getNextStep(),
            'nextStepDueOn' => $lead->getNextStepDueOn()?->format('Y-m-d'),
        ], 201);
    }

    /**
     * @return array{0: Lead, 1: User}
     */
    private function loadEditable(string $id): array
    {
        $lead = $this->em->find(Lead::class, Uuid::fromString($id));
        if (!$lead instanceof Lead) {
            throw new NotFoundHttpException();
        }
        if (!$this->security->isGranted(WorktidePermission::EDIT, $lead->getWorkspace())) {
            throw new AccessDeniedHttpException();
        }
        /** @var User $user */
        $user = $this->security->getUser();

        return [$lead, $user];
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Request $request): array
    {
        $raw = $request->getContent();
        if (!\is_string($raw) || $raw === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('Body must be JSON.');
        }

        return \is_array($decoded) ? $decoded : [];
    }

    /**
     * Moves the lead and records the stage_change activity — names AND ids in
     * the payload, so the history still reads right after a stage is renamed or
     * deleted. Moving to the current stage is a no-op without an activity.
     */
    private function moveStage(Lead $lead, LeadPipelineStage $to, User $actor, ?\DateTimeImmutable $at = null, ?string $outcome = null): void
    {
        $from = $lead->getStage();
        if ($from === $to) {
            return;
        }
        $lead->setStage($to, $at);

        $activity = (new LeadActivity())
            ->setLead($lead)
            ->setWorkspace($lead->getWorkspace())
            ->setType(LeadActivityType::StageChange)
            ->setActor($actor)
            ->setOutcome($outcome)
            ->setPayload([
                'from' => $from?->getName(),
                'to' => $to->getName(),
                'fromId' => $from?->getId()?->toRfc4122(),
                'toId' => $to->getId()?->toRfc4122(),
            ]);
        if ($at !== null) {
            $activity->setOccurredAt($at);
        }
        $this->em->persist($activity);
    }

    /**
     * A stage of another workspace gets the same "Unknown stage." as a missing
     * one: a different answer would confirm that the id exists in some tenant.
     */
    private function resolveStage(Lead $lead, mixed $raw): LeadPipelineStage
    {
        $uuid = $this->extractUuid($raw, '/v1/lead_pipeline_stages/');
        if ($uuid === null) {
            throw new BadRequestHttpException('Unknown stage.');
        }

        $stage = $this->stageRepository->find($uuid);
        if (!$stage instanceof LeadPipelineStage) {
            throw new BadRequestHttpException('Unknown stage.');
        }

        $stageWsId = $stage->getWorkspace()->getId();
        $leadWsId = $lead->getWorkspace()->getId();
        if ($stageWsId === null || $leadWsId === null || !$stageWsId->equals($leadWsId)) {
            throw new BadRequestHttpException('Unknown stage.');
        }

        return $stage;
    }

    private function resolveContact(Lead $lead, mixed $raw): LeadContact
    {
        $uuid = $this->extractUuid($raw, '/v1/lead_contacts/');
        if ($uuid === null) {
            throw new BadRequestHttpException('Unknown contact.');
        }

        $contact = $this->em->find(LeadContact::class, $uuid);
        if (!$contact instanceof LeadContact) {
            throw new BadRequestHttpException('Unknown contact.');
        }

        $contactLeadId = $contact->getLead()->getId();
        $leadId = $lead->getId();
        if ($contactLeadId === null || $leadId === null || !$contactLeadId->equals($leadId)) {
            throw new BadRequestHttpException('Unknown contact.');
        }

        return $contact;
    }

    private function resolveAssignee(Lead $lead, mixed $raw): User
    {
        $uuid = $this->extractUuid($raw, '/v1/users/');
        if ($uuid === null) {
            throw new BadRequestHttpException('Assignee is not a member of this workspace.');
        }

        $user = $this->em->find(User::class, $uuid);
        if (!$user instanceof User) {
            throw new BadRequestHttpException('Assignee is not a member of this workspace.');
        }

        $member = $this->workspaceMemberRepository->findOneBy([
            'workspace' => $lead->getWorkspace(),
            'user' => $user,
            'isActive' => true,
        ]);
        if ($member === null) {
            throw new BadRequestHttpException('Assignee is not a member of this workspace.');
        }

        return $user;
    }

    private function extractUuid(mixed $raw, string $iriPrefix): ?Uuid
    {
        if (!\is_string($raw)) {
            return null;
        }

        $id = str_starts_with($raw, $iriPrefix)
            ? substr($raw, \strlen($iriPrefix))
            : $raw;

        if (!Uuid::isValid($id)) {
            return null;
        }

        return Uuid::fromString($id);
    }
}
