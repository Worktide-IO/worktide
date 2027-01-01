<?php

declare(strict_types=1);

namespace App\Erp\Accounting;

use App\Entity\AccountingExport;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\Sales\DocumentRuleException;

/**
 * A way of handing posted documents and payments to accounting (erp-plan
 * 2.6): DATEV now, Lexoffice later. Both work on the same principle — what
 * was handed over is marked and not handed over twice.
 */
interface AccountingExporter
{
    public function format(): string;

    public function plan(Workspace $ws, \DateTimeImmutable $from, \DateTimeImmutable $to): ExportPlan;

    /** @throws DocumentRuleException when the plan has problems or nothing to export */
    public function export(Workspace $ws, \DateTimeImmutable $from, \DateTimeImmutable $to, User $by): AccountingExport;

    /**
     * Releases what the export marked, so the next export hands it over again.
     *
     * @throws DocumentRuleException when it is not the newest export
     */
    public function delete(AccountingExport $export, User $by): void;
}
