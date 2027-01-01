<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\BillingRun;
use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Customer;
use App\Entity\Enum\BillingCycle;
use App\Entity\Enum\SubscriptionStatus;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\HourlyRate;
use App\Entity\Project;
use App\Entity\ProjectStatus;
use App\Entity\Service;
use App\Entity\ServiceAssignment;
use App\Entity\ServiceVersion;
use App\Entity\TimeEntry;
use App\Entity\TypeOfWork;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Tests\Support\FakePdfRenderer;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E3 — hourly rates and billing runs: rate resolution, preview, drafts
 * with linked time and subscription periods, posting marks time billed,
 * cancelling releases it, rollback, access.
 */
final class BillingRunsTest extends WebTestCase
{
    use TenantFixtureTrait;

    protected function setUp(): void
    {
        $this->bootTenant();
    }

    protected function tearDown(): void
    {
        $this->rollbackTenant();
        parent::tearDown();
    }

    public function testPreviewRunPostAndCancel(): void
    {
        $ctx = $this->seed();
        $admin = $this->jwt($ctx['admin']);

        $this->preview($admin, $ctx);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $body = $this->jsonBody();
        self::assertSame(['count' => 1, 'minutes' => 45], $body['unassigned'], 'time without a customer is reported, not billed');
        self::assertCount(1, $body['customers']);
        $bill = $body['customers'][0];
        self::assertTrue($bill['billable']);
        self::assertSame('DE-19', $bill['taxCode']['code']);
        self::assertSame(215, $bill['minutes']);
        self::assertSame(5, $bill['timeEntryCount']);
        $lines = array_map(static fn (array $l) => [$l['name'], $l['quantity'], $l['unitPriceMinor'], $l['netMinor']], $bill['lines']);
        self::assertSame([
            // Dec 10, member: person rate 80 (the project rate starts Dec 15).
            // Dec 20 and 24 admin, Dec 21 member: the project rate 120 beats the
            // person rate and the travel rate 50.
            ['Website – Entwicklung', '1.5000', 8000, 12000],
            ['Website – Entwicklung', '1.5833', 12000, 19000], // 95 min
            ['Website – Reise', '0.5000', 12000, 6000],
            ['Hosting', '1', 2900, 2900],
        ], $lines);
        self::assertSame(['2026-12-15', '2027-01-14'], [$bill['lines'][3]['periodStart'], $bill['lines'][3]['periodEnd']], 'the monthly period that starts in December');
        self::assertSame(39900, $bill['netMinor']);

        $this->startRun($admin, $ctx, [$ctx['customer']->getId()->toRfc4122()]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $created = $this->jsonBody();
        self::assertCount(1, $created['documents']);
        self::assertSame(39900, $created['documents'][0]['netMinor']);

        $doc = $this->reload($created['documents'][0]['@id']);
        self::assertSame('invoice', $doc->getType()->value);
        self::assertTrue($doc->isDraft());
        self::assertSame('2026-12-01', $doc->getServicePeriodStart()?->format('Y-m-d'));
        self::assertSame('2026-12-31', $doc->getServiceDate()?->format('Y-m-d'));
        self::assertSame('Leistungen 01.12.2026 – 31.12.2026', $doc->getSubject());
        self::assertSame(
            ['text:Leistungen nach Aufwand', 'item:Website – Entwicklung', 'item:Website – Entwicklung', 'item:Website – Reise', 'text:Laufende Leistungen', 'item:Hosting'],
            array_map(static fn ($l) => $l->getLineType()->value . ':' . $l->getName(), $doc->getLines()->toArray()),
        );
        self::assertSame('Zeitraum 15.12.2026 – 14.01.2027', $doc->getLines()->last()->getDescription());
        self::assertSame(5, $this->linkedEntries($doc));
        $run = $this->em->find(BillingRun::class, $created['id']);
        self::assertSame([1, 5, 1], [$run->getDocumentCount(), $run->getTimeEntryCount(), $run->getSubscriptionLineCount()]);

        // Nothing is billed twice.
        $this->preview($admin, $ctx);
        self::assertSame([], array_filter($this->jsonBody()['customers'], static fn (array $b) => $b['lines'] !== []));
        $this->startRun($admin, $ctx, [$ctx['customer']->getId()->toRfc4122()]);
        self::assertSame(409, $this->responseStatus());

        // An entry on the draft is frozen, also for its author.
        $entryIri = '/v1/time_entries/' . $ctx['memberEntry']->getId()->toRfc4122();
        $this->apiRequest('DELETE', $entryIri, $this->jwt($ctx['member']));
        self::assertSame(403, $this->responseStatus());

        // Posting bills the entries.
        $this->action($ctx['admin'], $doc, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([5, 5], $this->billedState($doc), 'all five entries billed');
        $html = (string) self::getContainer()->get(FakePdfRenderer::class)->lastHtml;
        self::assertStringContainsString('Leistungszeitraum', $html);
        self::assertStringContainsString('01.12.2026 – 31.12.2026', $html);

        // Cancelling releases them and the subscription period.
        $this->action($ctx['admin'], $doc, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([0, 0], $this->billedState($doc));
        $this->preview($admin, $ctx);
        $bill = $this->jsonBody()['customers'][0];
        self::assertSame(39900, $bill['netMinor'], 'everything can be billed again');
    }

    public function testAnEntryOnADraftCannotBeChanged(): void
    {
        $ctx = $this->seed();
        $this->startRun($this->jwt($ctx['admin']), $ctx, [$ctx['customer']->getId()->toRfc4122()]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        // Last request of the test: the guard aborts the flush, which leaves
        // the EntityManager the test shares with the kernel unusable.
        $this->apiPatch('/v1/time_entries/' . $ctx['memberEntry']->getId()->toRfc4122(), $this->jwt($ctx['member']), ['durationMinutes' => 120]);
        self::assertSame(403, $this->responseStatus(), 'changing it would make the invoice wrong');
        self::assertStringContainsString('on an invoice', $this->rawBody());
    }

    public function testRollbackDeletesDraftsAndReleasesTime(): void
    {
        $ctx = $this->seed();
        $admin = $this->jwt($ctx['admin']);
        $this->startRun($admin, $ctx, [$ctx['customer']->getId()->toRfc4122()]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $runIri = $this->jsonBody()['@id'];
        $docIri = $this->jsonBody()['documents'][0]['@id'];

        $this->apiGet('/v1/billing_runs?workspace=' . $ctx['ws']->getId()->toRfc4122(), $admin);
        self::assertSame(1, $this->jsonBody()['totalItems']);

        $this->apiRequest('POST', $runIri . '/rollback', $admin, ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(['deleted' => 1, 'kept' => 0], $this->jsonBody());
        $this->em->clear();
        self::assertNull($this->em->find(BusinessDocument::class, basename($docIri)));
        self::assertSame(0, (int) $this->em->createQuery('SELECT COUNT(t.id) FROM ' . TimeEntry::class . ' t WHERE t.workspace = :ws AND t.invoiceLine IS NOT NULL')->setParameter('ws', $ctx['ws']->getId()->toBinary())->getSingleScalarResult());

        $this->apiRequest('POST', $runIri . '/rollback', $admin, ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertSame(409, $this->responseStatus());

        // Deleting a single line of a new draft releases its entries as well.
        $this->startRun($admin, $ctx, [$ctx['customer']->getId()->toRfc4122()]);
        $doc = $this->reload($this->jsonBody()['documents'][0]['@id']);
        $travel = array_values(array_filter($doc->getLines()->toArray(), static fn ($l) => $l->getName() === 'Website – Reise'))[0];
        $this->apiRequest('DELETE', '/v1/business_document_lines/' . $travel->getId()->toRfc4122(), $admin);
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
        self::assertSame(4, $this->linkedEntries($doc));
    }

    public function testRoundingAndSingleEntries(): void
    {
        $ctx = $this->seed();
        $this->preview($this->jwt($ctx['admin']), $ctx, ['roundingMinutes' => 15, 'detail' => 'entries']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $bill = $this->jsonBody()['customers'][0];
        $time = array_values(array_filter($bill['lines'], static fn (array $l) => $l['kind'] === 'time'));
        self::assertSame(['10.12.2026 · Website – Entwicklung', '20.12.2026 · Website – Entwicklung', '20.12.2026 · Website – Reise', '21.12.2026 · Website – Entwicklung', '24.12.2026 · Website – Entwicklung'], array_column($time, 'name'), 'one line per entry, in date order');
        self::assertSame(['1.5000', '1.0000', '0.5000', '0.5000', '0.2500'], array_column($time, 'quantity'), '20 minutes rounded up to 30, the rest already multiples of 15');
        self::assertStringContainsString('Logo', (string) $time[0]['description'], 'the note of the entry');

        $this->preview($this->jwt($ctx['admin']), $ctx, ['roundingMinutes' => 7]);
        self::assertSame(422, $this->responseStatus());
        $this->preview($this->jwt($ctx['admin']), $ctx, ['from' => '2026-12-31', 'to' => '2026-12-01']);
        self::assertSame(422, $this->responseStatus());
    }

    public function testEntriesWithoutRateAreReported(): void
    {
        $ctx = $this->seed();
        foreach ($this->em->getRepository(HourlyRate::class)->findBy(['workspace' => $this->managed($ctx['ws'])]) as $rate) {
            $this->em->remove($rate);
        }
        $this->em->flush();
        $this->preview($this->jwt($ctx['admin']), $ctx);
        $bill = $this->jsonBody()['customers'][0];
        self::assertSame([['code' => 'no_rate', 'count' => 5, 'minutes' => 215]], $bill['warnings']);
        self::assertSame(['Hosting'], array_column($bill['lines'], 'name'), 'the subscription is still billed');
    }

    public function testForeignCurrencyIsReportedAndNotDrafted(): void
    {
        $ctx = $this->seed();
        $ws = $this->managed($ctx['ws']);
        $swiss = $this->makeCustomer($ws, 'Zürich AG')->setCountry('DE')->setAddressLine1('Bahnhofstrasse 1')->setZip('8001')->setCity('Zürich')->setDefaultCurrency('CHF');
        $status = $this->em->getRepository(ProjectStatus::class)->findOneBy(['workspace' => $ws]);
        $project = (new Project())->setWorkspace($ws)->setName('Shop')->setKey('SHP')->setColor('#000000')->setStatus($status)->setCustomer($swiss);
        $this->em->persist($project);
        $entry = (new TimeEntry())->setUser($this->managed($ctx['admin']))->setProject($project)
            ->setStartsAt(new \DateTimeImmutable('2026-12-12 09:00'))->setEndsAt(new \DateTimeImmutable('2026-12-12 10:00'))->setDurationMinutes(60);
        $entry->setWorkspace($ws);
        $this->em->persist($entry);
        $this->em->flush();

        $admin = $this->jwt($ctx['admin']);
        $this->preview($admin, $ctx);
        $bills = array_column($this->jsonBody()['customers'], null, 'currency');
        self::assertSame([['code' => 'currency_mismatch', 'count' => 1, 'minutes' => 60]], $bills['CHF']['warnings'], 'EUR rates are not applied to a CHF invoice');
        self::assertSame([], $bills['CHF']['lines']);
        self::assertFalse($bills['CHF']['billable']);

        $this->startRun($admin, $ctx, [$ctx['customer']->getId()->toRfc4122(), $swiss->getId()->toRfc4122()]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(['Kunde GmbH'], array_column($this->jsonBody()['documents'], 'customerName'), 'no empty invoice for the CHF customer');
    }

    public function testAccessAndRateValidation(): void
    {
        $ctx = $this->seed();
        $member = $this->jwt($ctx['member']);
        $wsIri = '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122();

        $this->preview($member, $ctx);
        self::assertSame(403, $this->responseStatus(), 'members do not run billing');
        $this->apiGet('/v1/hourly_rates?workspace=' . $ctx['ws']->getId()->toRfc4122(), $member);
        self::assertSame(0, $this->jsonBody()['totalItems'], 'rates are internal prices');
        $this->apiRequest('POST', '/v1/hourly_rates', $member, ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['workspace' => $wsIri, 'rateMinor' => 1], \JSON_THROW_ON_ERROR));
        self::assertSame(403, $this->responseStatus());

        $admin = $this->jwt($ctx['admin']);
        $this->apiGet('/v1/hourly_rates?workspace=' . $ctx['ws']->getId()->toRfc4122(), $admin);
        self::assertSame(4, $this->jsonBody()['totalItems']);
        self::assertContains('Website', array_column($this->jsonBody()['member'], 'projectName'), 'names for the list');
        self::assertContains('Reise', array_column($this->jsonBody()['member'], 'typeOfWorkName'));
        $this->apiRequest('POST', '/v1/hourly_rates', $admin, ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['workspace' => $wsIri, 'rateMinor' => 9000, 'currency' => 'EUR'], \JSON_THROW_ON_ERROR));
        self::assertSame(422, $this->responseStatus(), 'a second workspace default without a start date');
        $other = $this->makeCustomer($this->managed($ctx['ws']), 'Andere AG');
        $this->em->flush();
        $this->apiRequest('POST', '/v1/hourly_rates', $admin, ['CONTENT_TYPE' => 'application/ld+json'], json_encode([
            'workspace' => $wsIri, 'rateMinor' => 9000, 'currency' => 'EUR',
            'customer' => '/v1/customers/' . $other->getId()->toRfc4122(),
            'project' => '/v1/projects/' . $ctx['project']->getId()->toRfc4122(),
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(422, $this->responseStatus(), 'project of another customer');
        $this->apiRequest('POST', '/v1/hourly_rates', $admin, ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['workspace' => $wsIri, 'rateMinor' => 9500, 'currency' => 'EUR', 'validFrom' => '2027-01-01'], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        $module = $this->em->getRepository(WorkspaceModule::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => WorkspaceModuleCode::BillingServices]);
        $this->em->remove($module);
        $this->em->flush();
        $this->preview($admin, $ctx);
        self::assertSame(404, $this->responseStatus(), 'module off');
    }

    /** @return array{ws: Workspace, admin: User, member: User, customer: Customer, project: Project, memberEntry: TimeEntry} */
    private function seed(): array
    {
        $ws = $this->makeWorkspace('bill' . bin2hex(random_bytes(3)));
        $admin = $this->makeUser('admin-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        $admin->setFirstName('Ada')->setLastName('Admin');
        $member->setFirstName('Mia')->setLastName('Member');
        $this->makeMember($admin, $ws, WorkspaceMemberRole::Admin);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        $this->em->flush();
        foreach ([WorkspaceModuleCode::Sales, WorkspaceModuleCode::BillingServices] as $code) {
            $m = (new WorkspaceModule())->setCode($code);
            $m->setWorkspace($ws);
            $this->em->persist($m);
            $this->em->flush();
        }
        $profile = (new CompanyProfile())
            ->setLegalName('Agentur GmbH')->setAddressLine1('Werkstraße 5')->setZip('64283')->setCity('Darmstadt')
            ->setCountry('DE')->setTaxNumber('007/123/45678')->setIban('DE89370400440532013000');
        $profile->setWorkspace($ws);
        $this->em->persist($profile);

        $customer = $this->makeCustomer($ws, 'Kunde GmbH')->setCountry('DE')->setAddressLine1('Hauptstraße 1')->setZip('10115')->setCity('Berlin');
        $status = (new ProjectStatus())->setWorkspace($ws)->setName('Aktiv')->setColor('#888')->setPosition(0)->setIsCompleted(false)->setIsArchived(false);
        $this->em->persist($status);
        $project = (new Project())->setWorkspace($ws)->setName('Website')->setKey('WEB')->setColor('#000000')->setStatus($status)->setCustomer($customer);
        $internal = (new Project())->setWorkspace($ws)->setName('Intern')->setKey('INT')->setColor('#000000')->setStatus($status);
        $this->em->persist($project);
        $this->em->persist($internal);
        $dev = (new TypeOfWork())->setName('Entwicklung');
        $travel = (new TypeOfWork())->setName('Reise');
        foreach ([$dev, $travel] as $t) {
            $t->setWorkspace($ws);
            $this->em->persist($t);
        }

        $rate = static function (int $minor, ?Project $p = null, ?User $u = null, ?TypeOfWork $t = null, ?string $from = null) use ($ws): HourlyRate {
            $r = (new HourlyRate())->setRateMinor($minor)->setCurrency('EUR')->setProject($p)->setUser($u)->setTypeOfWork($t)
                ->setValidFrom($from !== null ? new \DateTimeImmutable($from) : null);
            $r->setWorkspace($ws);

            return $r;
        };
        foreach ([$rate(10000), $rate(5000, t: $travel), $rate(8000, u: $member), $rate(12000, p: $project, from: '2026-12-15')] as $r) {
            $this->em->persist($r);
        }

        $entry = function (User $u, ?Project $p, ?TypeOfWork $t, string $start, int $minutes, array $flags = []) use ($ws): TimeEntry {
            $e = (new TimeEntry())->setUser($u)->setProject($p)->setTypeOfWork($t)
                ->setStartsAt(new \DateTimeImmutable($start))
                ->setEndsAt(($flags['running'] ?? false) ? null : (new \DateTimeImmutable($start))->modify("+{$minutes} minutes"))
                ->setDurationMinutes($minutes)
                ->setIsBillable($flags['billable'] ?? true)
                ->setIsBilled($flags['billed'] ?? false)
                ->setNote($flags['note'] ?? null);
            $e->setWorkspace($ws);
            $this->em->persist($e);

            return $e;
        };
        $memberEntry = $entry($member, $project, $dev, '2026-12-10 09:00', 90, ['note' => 'Logo überarbeitet']);
        $entry($admin, $project, $dev, '2026-12-20 09:00', 60);
        $entry($member, $project, $dev, '2026-12-21 14:00', 20);
        $entry($admin, $project, $travel, '2026-12-20 11:00', 30);
        $entry($admin, $project, $dev, '2026-12-21 09:00', 60, ['billable' => false]);
        $entry($admin, $project, $dev, '2026-12-22 09:00', 60, ['billed' => true]);
        $entry($admin, $project, $dev, '2026-12-23 09:00', 0, ['running' => true]); // empty
        $entry($admin, $project, $dev, '2026-12-24 09:00', 15, ['running' => true, 'note' => 'nur Dauer']); // duration only, no end: billed
        $entry($admin, $project, $dev, '2026-11-30 09:00', 60);
        $entry($admin, $internal, $dev, '2026-12-05 09:00', 45);

        $assign = function (BillingCycle $cycle, int $price, string $started, SubscriptionStatus $status, string $name) use ($ws, $customer): void {
            $service = (new Service())->setName($name);
            $service->setWorkspace($ws);
            $this->em->persist($service);
            $v = (new ServiceVersion())->setService($service)->setNetPriceCents($price)->setBillingCycle($cycle);
            $v->setWorkspace($ws);
            $this->em->persist($v);
            $a = (new ServiceAssignment())->setCustomer($customer)->setServiceVersion($v)->setStartedOn(new \DateTimeImmutable($started))->setStatus($status);
            $this->em->persist($a);
        };
        $assign(BillingCycle::Monthly, 2900, '2026-10-15', SubscriptionStatus::Active, 'Hosting');
        $assign(BillingCycle::Yearly, 50000, '2026-01-01', SubscriptionStatus::Active, 'Wartung');
        $assign(BillingCycle::Monthly, 1000, '2026-10-01', SubscriptionStatus::Paused, 'Backup');
        $this->em->flush();

        return ['ws' => $ws, 'admin' => $admin, 'member' => $member, 'customer' => $customer, 'project' => $project, 'memberEntry' => $memberEntry];
    }

    /** @param array<string, mixed> $extra */
    private function preview(string $jwt, array $ctx, array $extra = []): void
    {
        $this->apiRequest('POST', '/v1/billing_runs/preview', $jwt, ['CONTENT_TYPE' => 'application/json'], json_encode(array_merge([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(),
            'from' => '2026-12-01',
            'to' => '2026-12-31',
        ], $extra), \JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $customers */
    private function startRun(string $jwt, array $ctx, array $customers): void
    {
        $this->apiRequest('POST', '/v1/billing_runs', $jwt, ['CONTENT_TYPE' => 'application/json'], json_encode([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(),
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'customers' => $customers,
        ], \JSON_THROW_ON_ERROR));
    }

    private function action(User $user, BusinessDocument $doc, string $action): void
    {
        $this->apiRequest('POST', '/v1/business_documents/' . $doc->getId()->toRfc4122() . '/' . $action, $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/json'], '{}');
    }

    private function reload(string $iri): BusinessDocument
    {
        $this->em->clear();

        return $this->em->find(BusinessDocument::class, basename($iri));
    }

    private function linkedEntries(BusinessDocument $doc): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(t.id) FROM ' . TimeEntry::class . ' t JOIN t.invoiceLine l WHERE l.document = :doc')
            ->setParameter('doc', $doc->getId()->toBinary())->getSingleScalarResult();
    }

    /** @return array{0: int, 1: int} of the five billable December entries: how many are billed, how many are on an invoice line */
    private function billedState(BusinessDocument $doc): array
    {
        $this->em->clear();
        $rows = $this->em->createQuery('SELECT t.isBilled AS billed, IDENTITY(t.invoiceLine) AS line FROM ' . TimeEntry::class . ' t WHERE t.workspace = :ws AND t.startsAt IN (:starts)')
            ->setParameter('ws', $doc->getWorkspace()->getId()->toBinary())
            ->setParameter('starts', ['2026-12-10 09:00:00', '2026-12-20 09:00:00', '2026-12-20 11:00:00', '2026-12-21 14:00:00', '2026-12-24 09:00:00'])
            ->getArrayResult();
        self::assertCount(5, $rows);

        return [\count(array_filter($rows, static fn ($r) => $r['billed'])), \count(array_filter($rows, static fn ($r) => $r['line'] !== null))];
    }

    /**
     * @template T of object
     * @param T $entity
     * @return T
     */
    private function managed(object $entity): object
    {
        return $this->em->contains($entity) ? $entity : $this->em->find($entity::class, $entity->getId());
    }
}
