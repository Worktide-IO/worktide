<?php

declare(strict_types=1);

namespace App\ApiPlatform\Doctrine;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Enum\Capability;
use App\Entity\IncomingInvoice;
use App\Entity\User;
use App\Entity\WorkspaceMember;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Incoming invoices are finance data: the list only shows workspaces where
 * the caller holds `incoming_invoice.capture` (a role override can take it
 * away from members). Items are guarded by the Get operation's security.
 */
final class IncomingInvoiceCaptureExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
    ) {}

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if ($resourceClass !== IncomingInvoice::class || $this->security->isGranted('ROLE_SUPER_ADMIN')) {
            return;
        }
        $user = $this->security->getUser();
        $allowed = [];
        if ($user instanceof User) {
            foreach ($this->em->getRepository(WorkspaceMember::class)->findBy(['user' => $user, 'isActive' => true]) as $member) {
                if ($this->security->isGranted(Capability::IncomingInvoiceCapture->value, $member->getWorkspace())) {
                    $allowed[] = $member->getWorkspace()->getId()->toBinary();
                }
            }
        }
        if ($allowed === []) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }
        $param = $queryNameGenerator->generateParameterName('captureWs');
        $queryBuilder
            ->andWhere(sprintf('%s.workspace IN (:%s)', $queryBuilder->getRootAliases()[0], $param))
            ->setParameter($param, $allowed, ArrayParameterType::BINARY);
    }
}
