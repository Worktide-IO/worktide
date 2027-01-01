<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Catalog\ProductValueStore;
use App\Entity\Enum\Capability;
use App\Entity\ProductAttributeOption;
use App\Entity\User;
use App\Security\Voter\WorktidePermission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * POST /v1/product_attribute_options/{id}/merge
 * Body: { "into": "<uuid|iri>" }
 *
 * The way to get rid of a used option (erp-plan 2.7): every product that had
 * {id} gets "into" instead, then {id} is removed — in one transaction, so a
 * failure leaves both options and all values as they were. Both options must
 * belong to the same attribute. Needs `catalog.manage_attributes`.
 */
final class ProductAttributeOptionMergeController
{
    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
        private readonly ProductValueStore $values,
    ) {}

    #[Route(
        path: '/v1/product_attribute_options/{id}/merge',
        name: 'api_product_attribute_options_merge',
        requirements: ['id' => '[0-9a-f-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(string $id, Request $request): JsonResponse
    {
        if (!$this->security->getUser() instanceof User) {
            throw new AccessDeniedHttpException();
        }

        $from = $this->find($id);
        $workspace = $from->getWorkspace();
        if (!$this->security->isGranted(Capability::CatalogManageAttributes->value, $workspace)) {
            throw new AccessDeniedHttpException('Changing attributes needs the permission to manage attributes.');
        }

        $body = json_decode($request->getContent() ?: '{}', true);
        $ref = \is_array($body) ? ($body['into'] ?? null) : null;
        if (!\is_string($ref) || $ref === '') {
            throw new BadRequestHttpException('"into" is required.');
        }
        $into = $this->find(str_contains($ref, '/') ? basename($ref) : $ref);
        if ($into->getAttribute() !== $from->getAttribute()) {
            throw new UnprocessableEntityHttpException('Options can only be merged within the same attribute.');
        }
        if ($into === $from) {
            throw new UnprocessableEntityHttpException('An option cannot be merged into itself.');
        }

        $moved = $this->em->wrapInTransaction(function () use ($from, $into): int {
            $moved = $this->values->mergeOption($from, $into);
            $this->em->remove($from);
            $this->em->flush();

            return $moved;
        });

        return new JsonResponse([
            'into' => '/v1/product_attribute_options/' . $into->getId()->toRfc4122(),
            'products' => $moved,
        ]);
    }

    /** 404 also for options of workspaces the caller cannot see — no existence leak. */
    private function find(string $id): ProductAttributeOption
    {
        try {
            $option = $this->em->find(ProductAttributeOption::class, Uuid::fromString($id));
        } catch (\InvalidArgumentException) {
            throw new BadRequestHttpException('Invalid option id.');
        }
        if ($option === null || !$this->security->isGranted(WorktidePermission::VIEW, $option->getWorkspace())) {
            throw new NotFoundHttpException('Option not found.');
        }

        return $option;
    }
}
