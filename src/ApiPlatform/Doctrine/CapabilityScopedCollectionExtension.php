<?php

declare(strict_types=1);

namespace App\ApiPlatform\Doctrine;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Enum\Capability;
use App\Entity\BillingRun;
use App\Entity\AccountingExport;
use App\Entity\AccountingExportSettings;
use App\Entity\BankStatement;
use App\Entity\BankTransaction;
use App\Entity\DunningLevel;
use App\Entity\Payment;
use App\Entity\PaymentAllocation;
use App\Entity\HourlyRate;
use App\Entity\IncomingInvoice;
use App\Entity\User;
use App\Entity\WorkspaceMember;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Finance data whose lists only show workspaces where the caller holds a
 * capability — incoming invoices (`incoming_invoice.capture`, a role override
 * can take it away from members), hourly rates and billing runs. Items are
 * guarded by the Get operation's security.
 */
final class CapabilityScopedCollectionExtension implements QueryCollectionExtensionInterface
{
    private const array CAPABILITIES = [
        IncomingInvoice::class => Capability::IncomingInvoiceCapture,
        HourlyRate::class => Capability::HourlyRateManage,
        BillingRun::class => Capability::BillingRunExecute,
        Payment::class => Capability::PaymentManage,
        AccountingExport::class => Capability::AccountingExport,
        AccountingExportSettings::class => Capability::AccountingExport,
        BankStatement::class => Capability::PaymentManage,
        BankTransaction::class => Capability::PaymentManage,
        DunningLevel::class => Capability::PaymentManage,
        PaymentAllocation::class => Capability::PaymentManage,
    ];

    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
    ) {}

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $capability = self::CAPABILITIES[$resourceClass] ?? null;
        if ($capability === null || $this->security->isGranted('ROLE_SUPER_ADMIN')) {
            return;
        }
        $user = $this->security->getUser();
        $allowed = [];
        if ($user instanceof User) {
            foreach ($this->em->getRepository(WorkspaceMember::class)->findBy(['user' => $user, 'isActive' => true]) as $member) {
                if ($this->security->isGranted($capability->value, $member->getWorkspace())) {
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
