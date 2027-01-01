<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Enum\Capability;
use App\Entity\User;
use App\Entity\Workspace;
use App\Security\PermissionResolver;
use App\Trash\TrashRegistry;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * The workspace trash: records removed through the API are soft-deleted
 * ({@see \App\State\SoftDeleteRemoveProcessorDecorator}) and hidden from every
 * read, which made them unrecoverable for users even though the rows still
 * exist. This lists and restores them.
 *
 *   GET  /v1/trash[?type=task&limit=100]
 *   POST /v1/trash/{type}/{id}/restore
 *
 * Both need `trash.restore` (owner/admin by default) in the workspace given by
 * the X-Workspace-Id header or `?workspace=`. There is deliberately no
 * fallback to "the user's first workspace": restoring is a write and must name
 * its target. Records of types with their own visibility rules are also
 * checked against the entity voter (VIEW), see {@see TrashRegistry}; a record
 * the caller may not see is treated as absent, both in the list and on
 * restore (404, no existence disclosure).
 *
 * "Deleted by" is the last editor (AuditableTrait::updatedByUser): the soft
 * delete is itself an update, so that is the person who deleted it.
 */
final class TrashController
{
    private const DEFAULT_LIMIT = 100;
    private const MAX_LIMIT = 500;

    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
        private readonly PermissionResolver $permissions,
        private readonly TrashRegistry $registry,
    ) {}

    #[Route(path: '/v1/trash', name: 'api_trash_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $workspace = $this->authorizedWorkspace($request);

        $only = $request->query->get('type');
        if (\is_string($only) && $only !== '' && $this->registry->classFor($only) === null) {
            throw new BadRequestHttpException(sprintf('Unknown trash type "%s".', $only));
        }
        $limit = max(1, min(self::MAX_LIMIT, (int) $request->query->get('limit', (string) self::DEFAULT_LIMIT)));

        $items = [];
        $counts = [];
        foreach ($this->registry->all() as $type => [$class, $checkVoter]) {
            if (\is_string($only) && $only !== '' && $type !== $only) {
                continue;
            }
            /** @var list<object> $rows */
            $rows = $this->em->createQueryBuilder()
                ->select('e')
                ->from($class, 'e')
                ->where('e.workspace = :ws')
                ->andWhere('e.deletedAt IS NOT NULL')
                ->orderBy('e.deletedAt', 'DESC')
                ->setMaxResults(self::MAX_LIMIT)
                ->setParameter('ws', $workspace)
                ->getQuery()
                ->getResult();

            $visible = 0;
            foreach ($rows as $entity) {
                if ($checkVoter && !$this->security->isGranted('VIEW', $entity)) {
                    continue;
                }
                ++$visible;
                $items[] = $this->describe($type, $entity);
            }
            if ($visible > 0) {
                $counts[$type] = $visible;
            }
        }

        usort($items, static fn (array $a, array $b): int => strcmp((string) $b['deletedAt'], (string) $a['deletedAt']));

        return new JsonResponse([
            'items' => \array_slice($items, 0, $limit),
            'total' => \count($items),
            'counts' => $counts,
        ]);
    }

    #[Route(path: '/v1/trash/{type}/{id}/restore', name: 'api_trash_restore', methods: ['POST'])]
    public function restore(Request $request, string $type, string $id): JsonResponse
    {
        $workspace = $this->authorizedWorkspace($request);

        $class = $this->registry->classFor($type);
        if ($class === null || !Uuid::isValid($id)) {
            throw new NotFoundHttpException();
        }
        $entity = $this->em->find($class, Uuid::fromString($id));
        if ($entity === null
            || $entity->getWorkspace() !== $workspace
            || !$entity->isDeleted()
            || ($this->registry->checksVoter($type) && !$this->security->isGranted('VIEW', $entity))
        ) {
            throw new NotFoundHttpException();
        }

        $entity->restore();
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConflictHttpException(
                'A record with the same unique key was created after this one was deleted. Rename or remove that record first.',
            );
        }

        return new JsonResponse($this->describe($type, $entity));
    }

    private function authorizedWorkspace(Request $request): Workspace
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }
        $param = $request->query->get('workspace') ?? $request->headers->get('X-Workspace-Id');
        if (!\is_string($param) || $param === '') {
            throw new BadRequestHttpException('workspace parameter or X-Workspace-Id header required.');
        }
        if (str_contains($param, '/')) {
            $param = basename($param);
        }
        $workspace = Uuid::isValid($param) ? $this->em->find(Workspace::class, Uuid::fromString($param)) : null;
        // Unknown workspace and "not allowed" answer alike, so ids cannot be probed.
        if ($workspace === null || !$this->permissions->can($user, Capability::TrashRestore, $workspace)) {
            throw new AccessDeniedHttpException('You may not open the trash of this workspace.');
        }

        return $workspace;
    }

    /** @return array{type: string, id: string, label: string, deletedAt: string|null, deletedBy: array{id: string, name: string}|null} */
    private function describe(string $type, object $entity): array
    {
        $by = method_exists($entity, 'getUpdatedByUser') ? $entity->getUpdatedByUser() : null;

        return [
            'type' => $type,
            'id' => $entity->getId()->toRfc4122(),
            'label' => $this->registry->label($entity),
            'deletedAt' => $entity->getDeletedAt()?->format(\DateTimeInterface::ATOM),
            'deletedBy' => $by instanceof User
                ? ['id' => $by->getId()->toRfc4122(), 'name' => $by->getFullName()]
                : null,
        ];
    }
}
