<?php

declare(strict_types=1);

namespace App\Tests\Functional\Lead;

use App\Entity\Enum\Capability;
use App\Entity\Enum\LeadActivityType;
use App\Entity\Enum\LeadStageOutcome;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Lead;
use App\Entity\LeadActivity;
use App\Entity\LeadContact;
use App\Entity\LeadPipelineStage;
use App\Entity\RolePermissionOverride;
use App\Entity\User;
use App\Entity\Workspace;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Key-account acquisition, part 1: configurable pipeline stages per workspace,
 * contacts per account, one next step per lead and the "Kontakt dokumentieren"
 * flow that ties them together.
 */
final class LeadAcquisitionTest extends WebTestCase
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

    // --- stages -----------------------------------------------------------

    public function testNewWorkspaceGetsDefaultPipeline(): void
    {
        $ws = $this->makeWorkspace('pipe');
        $this->em->flush();

        $stages = $this->stages($ws);
        self::assertSame(
            ['Offen', 'Recherche', 'Erstansprache', 'Im Dialog', 'Termin', 'Angebot', 'Gewonnen', 'Verloren', 'Zurückgestellt'],
            array_map(static fn (LeadPipelineStage $s) => $s->getName(), $stages),
        );
        self::assertCount(1, array_filter($stages, static fn (LeadPipelineStage $s) => $s->isDefault()));
        self::assertSame(LeadStageOutcome::Won, $stages[6]->getOutcome());
    }

    public function testStageCollectionIsScopedToOwnWorkspace(): void
    {
        $ctx = $this->seed();
        $foreign = $this->makeWorkspace('foreign');
        $this->em->flush();

        $this->apiGet('/v1/lead_pipeline_stages', $this->jwt($ctx['admin']));
        self::assertSame(200, $this->responseStatus());
        $ids = array_map(static fn (array $m) => $m['@id'], $this->jsonBody()['member']);
        foreach ($this->stages($foreign) as $stage) {
            self::assertNotContains('/v1/lead_pipeline_stages/' . $stage->getId()?->toRfc4122(), $ids);
        }
    }

    public function testMemberCannotCreateStage(): void
    {
        $ctx = $this->seed();
        $this->apiPost('/v1/lead_pipeline_stages', $this->jwt($ctx['member']), [
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()?->toRfc4122(),
            'name' => 'Messe',
        ], ld: true);
        self::assertSame(403, $this->responseStatus());
    }

    public function testStageWithLeadsCannotBeDeleted(): void
    {
        $ctx = $this->seed();
        $stage = $ctx['lead']->getStage();
        self::assertNotNull($stage);

        $this->apiRequest('DELETE', '/v1/lead_pipeline_stages/' . $stage->getId()?->toRfc4122(), $this->jwt($ctx['admin']));
        self::assertSame(409, $this->responseStatus(), 'a stage still holding leads must be refused, not 500 on the FK');
    }

    // --- lead stage -------------------------------------------------------

    public function testNewLeadLandsInDefaultStage(): void
    {
        $ctx = $this->seed();
        $this->apiPost('/v1/leads', $this->jwt($ctx['admin']), [
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()?->toRfc4122(),
            'name' => 'Planwerk Ingenieure',
        ], ld: true);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame($this->iri($this->stageNamed($ctx['ws'], 'Offen')), $this->jsonBody()['stage']);
    }

    public function testStageIsNotWritableViaPatch(): void
    {
        $ctx = $this->seed();
        $target = $this->stageNamed($ctx['ws'], 'Angebot');

        $this->apiPatch('/v1/leads/' . $ctx['lead']->getId()?->toRfc4122(), $this->jwt($ctx['admin']), ['stage' => $this->iri($target)]);
        $this->em->clear();
        $lead = $this->em->find(Lead::class, $ctx['lead']->getId());
        self::assertSame('Offen', $lead?->getStage()?->getName(), 'stage changes must go through the action endpoints');
    }

    public function testSetStageMovesLeadAndLogsNames(): void
    {
        $ctx = $this->seed();
        $target = $this->stageNamed($ctx['ws'], 'Erstansprache');

        $this->apiPost('/v1/leads/' . $ctx['lead']->getId()?->toRfc4122() . '/stage', $this->jwt($ctx['admin']), [
            'stage' => $target->getId()?->toRfc4122(),
        ]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame($target->getId()?->toRfc4122(), $this->jsonBody()['stage']);

        $this->em->clear();
        $lead = $this->em->find(Lead::class, $ctx['lead']->getId());
        self::assertSame('Erstansprache', $lead?->getStage()?->getName());
        self::assertNotNull($lead?->getStageEnteredAt());

        $change = $this->activities($ctx['lead'], LeadActivityType::StageChange);
        self::assertCount(1, $change);
        self::assertSame('Offen', $change[0]->getPayload()['from'] ?? null);
        self::assertSame('Erstansprache', $change[0]->getPayload()['to'] ?? null);
    }

    public function testSetStageAcceptsIri(): void
    {
        $ctx = $this->seed();
        $target = $this->stageNamed($ctx['ws'], 'Termin');

        $this->apiPost('/v1/leads/' . $ctx['lead']->getId()?->toRfc4122() . '/stage', $this->jwt($ctx['admin']), ['stage' => $this->iri($target)]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
    }

    public function testSetStageToCurrentStageWritesNoActivity(): void
    {
        $ctx = $this->seed();
        $current = $ctx['lead']->getStage();

        $this->apiPost('/v1/leads/' . $ctx['lead']->getId()?->toRfc4122() . '/stage', $this->jwt($ctx['admin']), [
            'stage' => $current?->getId()?->toRfc4122(),
        ]);
        self::assertSame(200, $this->responseStatus());
        self::assertCount(0, $this->activities($ctx['lead'], LeadActivityType::StageChange));
    }

    public function testSetStageRejectsForeignWorkspaceStage(): void
    {
        $ctx = $this->seed();
        $foreign = $this->makeWorkspace('foreign');
        $this->em->flush();

        $this->apiPost('/v1/leads/' . $ctx['lead']->getId()?->toRfc4122() . '/stage', $this->jwt($ctx['admin']), [
            'stage' => $this->stageNamed($foreign, 'Gewonnen')->getId()?->toRfc4122(),
        ]);
        self::assertSame(400, $this->responseStatus(), 'a stage of another workspace is "unknown", never applied');
    }

    public function testMemberCanSetStage(): void
    {
        $ctx = $this->seed();
        $this->apiPost('/v1/leads/' . $ctx['lead']->getId()?->toRfc4122() . '/stage', $this->jwt($ctx['member']), [
            'stage' => $this->stageNamed($ctx['ws'], 'Termin')->getId()?->toRfc4122(),
        ]);
        self::assertSame(200, $this->responseStatus(), 'working the pipeline is member work (lead.update)');
    }

    public function testRevokedLeadUpdateBlocksMember(): void
    {
        $ctx = $this->seed();
        $this->revoke($ctx['ws'], WorkspaceMemberRole::Member, Capability::LeadUpdate);

        $this->apiPost('/v1/leads/' . $ctx['lead']->getId()?->toRfc4122() . '/stage', $this->jwt($ctx['member']), [
            'stage' => $this->stageNamed($ctx['ws'], 'Termin')->getId()?->toRfc4122(),
        ]);
        self::assertSame(403, $this->responseStatus());
        $this->apiPatch('/v1/leads/' . $ctx['lead']->getId()?->toRfc4122(), $this->jwt($ctx['member']), ['notes' => 'x']);
        self::assertSame(403, $this->responseStatus());
    }

    public function testGuestCannotEditLead(): void
    {
        $ctx = $this->seed();
        $guest = $this->makeUser('guest-' . uniqid() . '@example.test');
        $this->makeMember($guest, $ctx['ws'], WorkspaceMemberRole::Guest);
        $this->em->flush();

        $this->apiPost($this->documentUri($ctx['lead']), $this->jwt($guest), ['type' => 'call', 'summary' => 'x']);
        self::assertSame(403, $this->responseStatus());
    }

    public function testMemberCannotDeleteLeadButAdminCan(): void
    {
        $ctx = $this->seed();
        $uri = '/v1/leads/' . $ctx['lead']->getId()?->toRfc4122();

        $this->apiRequest('DELETE', $uri, $this->jwt($ctx['member']));
        self::assertSame(403, $this->responseStatus(), 'lead.delete is not a member default');
        $this->apiRequest('DELETE', $uri, $this->jwt($ctx['admin']));
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
    }

    public function testMemberCanCreateLeadAndContact(): void
    {
        $ctx = $this->seed();
        $this->apiPost('/v1/leads', $this->jwt($ctx['member']), [
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()?->toRfc4122(),
            'name' => 'Grünbau Gruppe',
        ], ld: true);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        $this->apiPost('/v1/lead_contacts', $this->jwt($ctx['member']), [
            'lead' => '/v1/leads/' . $ctx['lead']->getId()?->toRfc4122(),
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()?->toRfc4122(),
            'name' => 'Tobias Kern',
        ], ld: true);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
    }

    public function testOutsiderCannotCreateLeadInForeignWorkspace(): void
    {
        $ctx = $this->seed();
        $outsider = $this->makeUser('intruder-' . uniqid() . '@example.test');
        $this->makeMember($outsider, $this->makeWorkspace('intruder'), WorkspaceMemberRole::Owner);
        $this->em->flush();

        $this->apiPost('/v1/leads', $this->jwt($outsider), [
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()?->toRfc4122(),
            'name' => 'Untergeschoben',
        ], ld: true);
        self::assertContains($this->responseStatus(), [400, 403], $this->rawBody());
        self::assertNull($this->em->getRepository(Lead::class)->findOneBy(['name' => 'Untergeschoben']));
    }

    public function testOutsiderCannotPostActivityOnForeignLead(): void
    {
        $ctx = $this->seed();
        $outsider = $this->makeUser('intruder-' . uniqid() . '@example.test');
        $own = $this->makeWorkspace('intruder');
        $this->makeMember($outsider, $own, WorkspaceMemberRole::Owner);
        $this->em->flush();

        $this->apiPost('/v1/lead_activities', $this->jwt($outsider), [
            'lead' => '/v1/leads/' . $ctx['lead']->getId()?->toRfc4122(),
            'workspace' => '/v1/workspaces/' . $own->getId()?->toRfc4122(),
            'type' => 'note',
            'payload' => ['note' => 'untergeschoben'],
        ], ld: true);
        self::assertContains($this->responseStatus(), [400, 403], $this->rawBody());
        self::assertCount(0, $this->activities($ctx['lead'], null));
    }

    public function testConvertMovesToWonStage(): void
    {
        $ctx = $this->seed();
        $this->stageNamed($ctx['ws'], 'Gewonnen')->setName('Rahmenvertrag'); // renamed: outcome must drive it
        $this->em->flush();

        $this->apiPost('/v1/leads/' . $ctx['lead']->getId()?->toRfc4122() . '/convert', $this->jwt($ctx['admin']), []);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        $this->em->clear();
        $lead = $this->em->find(Lead::class, $ctx['lead']->getId());
        self::assertSame('Rahmenvertrag', $lead?->getStage()?->getName());
        self::assertNotNull($lead?->getConvertedCustomer());
    }

    // --- Kontakt dokumentieren -------------------------------------------

    public function testDocumentContactAppliesEverything(): void
    {
        $ctx = $this->seed();
        $dialog = $this->stageNamed($ctx['ws'], 'Im Dialog');

        $this->apiPost($this->documentUri($ctx['lead']), $this->jwt($ctx['admin']), [
            'type' => 'call',
            'channel' => 'phone',
            'contact' => $ctx['contact']->getId()?->toRfc4122(),
            'occurredAt' => '2026-12-17T10:30:00+01:00',
            'summary' => 'Paketlösung ab Werk ist für 2027 ein Thema. Wünscht Referenzprojekt und Muster.',
            'stage' => $dialog->getId()?->toRfc4122(),
            'nextStep' => 'Referenzprojekt und Muster senden',
            'nextStepDueOn' => '2026-12-28',
            'nextStepAssignee' => $ctx['admin']->getId()?->toRfc4122(),
        ]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $body = $this->jsonBody();
        self::assertArrayHasKey('activityId', $body);
        self::assertSame($dialog->getId()?->toRfc4122(), $body['stage']);

        $this->em->clear();
        $lead = $this->em->find(Lead::class, $ctx['lead']->getId());
        self::assertNotNull($lead);
        self::assertSame('Im Dialog', $lead->getStage()?->getName());
        self::assertSame('Referenzprojekt und Muster senden', $lead->getNextStep());
        self::assertSame('2026-12-28', $lead->getNextStepDueOn()?->format('Y-m-d'));
        self::assertTrue($lead->getNextStepAssignee()?->getId()?->equals($ctx['admin']->getId()));
        self::assertSame('2026-12-17', $lead->getLastContactedAt()?->format('Y-m-d'));
        self::assertSame(LeadActivityType::Call, $lead->getLastContactType());

        $contact = $this->em->find(LeadContact::class, $ctx['contact']->getId());
        self::assertSame('2026-12-17', $contact?->getLastContactedAt()?->format('Y-m-d'));

        $calls = $this->activities($lead, LeadActivityType::Call);
        self::assertCount(1, $calls);
        self::assertSame('Dr. Katrin Vogt', $calls[0]->getContact()?->getName());
        self::assertStringStartsWith('Paketlösung', (string) ($calls[0]->getPayload()['summary'] ?? ''));
        self::assertTrue($calls[0]->getActor()?->getId()?->equals($ctx['admin']->getId()));
        self::assertCount(1, $this->activities($lead, LeadActivityType::StageChange));
    }

    public function testDocumentWithoutNextStepKeysLeavesNextStepUntouched(): void
    {
        $ctx = $this->seed();
        $ctx['lead']->setNextStep('Nachfassen per Telefon')->setNextStepDueOn(new \DateTimeImmutable('2027-01-05'));
        $this->em->flush();

        $this->apiPost($this->documentUri($ctx['lead']), $this->jwt($ctx['admin']), ['type' => 'email_sent', 'summary' => 'Zweite Mail mit Projektbezug']);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        $this->em->clear();
        $lead = $this->em->find(Lead::class, $ctx['lead']->getId());
        self::assertSame('Nachfassen per Telefon', $lead?->getNextStep());
        self::assertSame('Offen', $lead?->getStage()?->getName(), 'no stage key → stage unchanged');
    }

    public function testDocumentCanClearNextStep(): void
    {
        $ctx = $this->seed();
        $ctx['lead']->setNextStep('Nachfassen')->setNextStepDueOn(new \DateTimeImmutable('2027-01-05'));
        $this->em->flush();

        $this->apiPost($this->documentUri($ctx['lead']), $this->jwt($ctx['admin']), [
            'type' => 'note', 'summary' => 'Erledigt', 'nextStep' => null, 'nextStepDueOn' => null,
        ]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        $this->em->clear();
        $lead = $this->em->find(Lead::class, $ctx['lead']->getId());
        self::assertNull($lead?->getNextStep());
        self::assertNull($lead?->getNextStepDueOn());
    }

    public function testNoteDoesNotCountAsContact(): void
    {
        $ctx = $this->seed();
        $this->apiPost($this->documentUri($ctx['lead']), $this->jwt($ctx['admin']), [
            'type' => 'note', 'summary' => 'Drei Personen identifiziert.', 'contact' => $ctx['contact']->getId()?->toRfc4122(),
        ]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        $this->em->clear();
        self::assertNull($this->em->find(Lead::class, $ctx['lead']->getId())?->getLastContactedAt());
        self::assertNull($this->em->find(LeadContact::class, $ctx['contact']->getId())?->getLastContactedAt());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidDocumentBodies(): iterable
    {
        yield 'missing summary' => [['type' => 'call']];
        yield 'blank summary' => [['type' => 'call', 'summary' => '   ']];
        yield 'missing type' => [['summary' => 'x']];
        yield 'unknown type' => [['type' => 'fax', 'summary' => 'x']];
        yield 'system type stage_change' => [['type' => 'stage_change', 'summary' => 'x']];
        yield 'system type discovered' => [['type' => 'discovered', 'summary' => 'x']];
        yield 'unknown channel' => [['type' => 'call', 'channel' => 'pigeon', 'summary' => 'x']];
        yield 'bad date' => [['type' => 'call', 'summary' => 'x', 'nextStepDueOn' => '28.12.2026']];
        yield 'bad occurredAt' => [['type' => 'call', 'summary' => 'x', 'occurredAt' => 'gestern']];
        yield 'unknown stage' => [['type' => 'call', 'summary' => 'x', 'stage' => '01900000-0000-7000-8000-000000000000']];
    }

    /** @param array<string, mixed> $payload */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidDocumentBodies')]
    public function testDocumentRejectsInvalidInput(array $payload): void
    {
        $ctx = $this->seed();
        $this->apiPost($this->documentUri($ctx['lead']), $this->jwt($ctx['admin']), $payload);
        self::assertSame(400, $this->responseStatus(), $this->rawBody());
        self::assertCount(0, $this->activities($ctx['lead'], null), 'a rejected request writes nothing');
    }

    public function testDocumentRejectsContactOfAnotherLead(): void
    {
        $ctx = $this->seed();
        $other = $this->makeLead($ctx['ws'], 'Grünbau Gruppe');
        $foreignContact = $this->makeContact($other, 'Sabine Lorenz');
        $this->em->flush();

        $this->apiPost($this->documentUri($ctx['lead']), $this->jwt($ctx['admin']), [
            'type' => 'call', 'summary' => 'x', 'contact' => $foreignContact->getId()?->toRfc4122(),
        ]);
        self::assertSame(400, $this->responseStatus());
    }

    public function testDocumentRejectsAssigneeOutsideWorkspace(): void
    {
        $ctx = $this->seed();
        $stranger = $this->makeUser('stranger-' . uniqid() . '@example.test');
        $this->em->flush();

        $this->apiPost($this->documentUri($ctx['lead']), $this->jwt($ctx['admin']), [
            'type' => 'call', 'summary' => 'x', 'nextStep' => 'x', 'nextStepAssignee' => $stranger->getId()?->toRfc4122(),
        ]);
        self::assertSame(400, $this->responseStatus());
    }

    public function testMemberCanDocument(): void
    {
        $ctx = $this->seed();
        $this->apiPost($this->documentUri($ctx['lead']), $this->jwt($ctx['member']), ['type' => 'call', 'summary' => 'Erstgespräch']);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
    }

    public function testOutsiderGets404ForForeignLead(): void
    {
        $ctx = $this->seed();
        $outsider = $this->makeUser('outsider-' . uniqid() . '@example.test');
        $this->makeMember($outsider, $this->makeWorkspace('out'), WorkspaceMemberRole::Owner);
        $this->em->flush();

        $this->apiPost($this->documentUri($ctx['lead']), $this->jwt($outsider), ['type' => 'call', 'summary' => 'x']);
        self::assertContains($this->responseStatus(), [403, 404]);
        self::assertCount(0, $this->activities($ctx['lead'], null));
    }

    // --- contacts -----------------------------------------------------------

    public function testContactCannotBePlantedOnForeignLead(): void
    {
        $ctx = $this->seed();
        $outsider = $this->makeUser('planter-' . uniqid() . '@example.test');
        $own = $this->makeWorkspace('own');
        $this->makeMember($outsider, $own, WorkspaceMemberRole::Owner);
        $this->em->flush();

        $this->apiPost('/v1/lead_contacts', $this->jwt($outsider), [
            'lead' => '/v1/leads/' . $ctx['lead']->getId()?->toRfc4122(),
            'workspace' => '/v1/workspaces/' . $own->getId()?->toRfc4122(),
            'name' => 'Eindringling',
        ], ld: true);
        self::assertContains($this->responseStatus(), [400, 403, 404], $this->rawBody());

        $this->em->clear();
        self::assertCount(1, $this->em->getRepository(LeadContact::class)->findBy(['lead' => $ctx['lead']->getId()]));
    }

    public function testAdminCanAddContactAndWorkspaceFollowsLead(): void
    {
        $ctx = $this->seed();
        $this->apiPost('/v1/lead_contacts', $this->jwt($ctx['admin']), [
            'lead' => '/v1/leads/' . $ctx['lead']->getId()?->toRfc4122(),
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()?->toRfc4122(),
            'name' => 'Tobias Kern',
            'jobTitle' => 'Strategischer Einkauf',
            'buyingRole' => 'co_decider',
            'hook' => 'Lieferantenbündelung: ein Ansprechpartner für Zisterne, Filter und Steuerung.',
        ], ld: true);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame('co_decider', $this->jsonBody()['buyingRole']);
    }

    // --- helpers --------------------------------------------------------------

    /** @return array{ws: Workspace, admin: User, member: User, lead: Lead, contact: LeadContact} */
    private function seed(): array
    {
        $ws = $this->makeWorkspace('lead');
        $admin = $this->makeUser('admin-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        $this->makeMember($admin, $ws, WorkspaceMemberRole::Admin);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        $lead = $this->makeLead($ws, 'Nordhaus Fertigbau GmbH');
        $contact = $this->makeContact($lead, 'Dr. Katrin Vogt');
        $this->em->flush();

        return ['ws' => $ws, 'admin' => $admin, 'member' => $member, 'lead' => $lead, 'contact' => $contact];
    }

    private function revoke(Workspace $ws, WorkspaceMemberRole $role, Capability $capability): void
    {
        $override = (new RolePermissionOverride())->setRole($role)->setCapability($capability)->setIsGranted(false);
        $override->setWorkspace($ws);
        $this->em->persist($override);
        $this->em->flush();
    }

    private function makeLead(Workspace $ws, string $name): Lead
    {
        $lead = (new Lead())->setName($name);
        $lead->setWorkspace($ws);
        $this->em->persist($lead);

        return $lead;
    }

    private function makeContact(Lead $lead, string $name): LeadContact
    {
        $contact = (new LeadContact())->setLead($lead)->setName($name);
        $this->em->persist($contact);

        return $contact;
    }

    /** @return list<LeadPipelineStage> */
    private function stages(Workspace $ws): array
    {
        return $this->em->getRepository(LeadPipelineStage::class)->findBy(['workspace' => $ws], ['position' => 'ASC']);
    }

    private function stageNamed(Workspace $ws, string $name): LeadPipelineStage
    {
        foreach ($this->stages($ws) as $stage) {
            if ($stage->getName() === $name) {
                return $stage;
            }
        }
        self::fail("No stage $name");
    }

    /** @return list<LeadActivity> */
    private function activities(Lead $lead, ?LeadActivityType $type): array
    {
        $criteria = ['lead' => $lead->getId()];
        if ($type !== null) {
            $criteria['type'] = $type;
        }

        return $this->em->getRepository(LeadActivity::class)->findBy($criteria);
    }

    private function iri(LeadPipelineStage $stage): string
    {
        return '/v1/lead_pipeline_stages/' . $stage->getId()?->toRfc4122();
    }

    private function documentUri(Lead $lead): string
    {
        return '/v1/leads/' . $lead->getId()?->toRfc4122() . '/document';
    }

    /** @param array<string, mixed> $payload */
    private function apiPost(string $uri, string $token, array $payload, bool $ld = false): void
    {
        $this->apiRequest('POST', $uri, $token, [
            'CONTENT_TYPE' => $ld ? 'application/ld+json' : 'application/json',
        ], json_encode($payload, \JSON_THROW_ON_ERROR));
    }
}
