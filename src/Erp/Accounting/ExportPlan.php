<?php

declare(strict_types=1);

namespace App\Erp\Accounting;

use App\Entity\BusinessDocument;
use App\Entity\Payment;
use App\Erp\Accounting\Datev\DatevBooking;

/**
 * What an export of a period would hand over, and what keeps it from it.
 * Blocking problems must be fixed first (missing accounts, consultant
 * number); notes only inform (a payment not yet assigned to a customer
 * waits for a later export).
 */
final class ExportPlan
{
    /** @var list<DatevBooking> */
    public array $bookings = [];

    /** @var list<BusinessDocument> booked with their image */
    public array $documents = [];

    /** @var list<BusinessDocument> cancelled dunning notices booked back */
    public array $reversals = [];

    /** @var list<BusinessDocument> dunning notices cancelled before any export: marked, nothing booked */
    public array $settled = [];

    /** @var list<Payment> */
    public array $payments = [];

    /** @var list<array{message: string, parameters: array<string, string>}> */
    public array $problems = [];

    /** @var list<array{message: string, parameters: array<string, string>}> */
    public array $notes = [];

    /** @param array<string, string> $parameters */
    public function problem(string $message, array $parameters = []): void
    {
        $this->problems[] = ['message' => $message, 'parameters' => $parameters];
    }

    /** @param array<string, string> $parameters */
    public function note(string $message, array $parameters = []): void
    {
        $this->notes[] = ['message' => $message, 'parameters' => $parameters];
    }

    public function isEmpty(): bool
    {
        return $this->documents === [] && $this->reversals === [] && $this->settled === [] && $this->payments === [];
    }
}
