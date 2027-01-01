<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Channel;
use App\Entity\Enum\ChannelCapability;
use App\Entity\Enum\OutboundMessageStatus;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\OutboundMessage;
use App\Entity\User;
use App\Entity\Workspace;
use App\Message\SendOutboundMessage;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Inbox replies (POST /v1/outbound_messages) are handed to the sender — only
 * from a mailbox the author may send from, with server-owned delivery state.
 */
final class OutboundMessageSendTest extends WebTestCase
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

    public function testReplyIsQueuedAndDispatchedWithServerOwnedState(): void
    {
        $ctx = $this->seed();
        $shared = $this->mailbox($ctx['ws'], true, null);

        $this->post($ctx['member'], $ctx['ws'], $shared, [
            'status' => 'sent', 'sentAt' => '2026-01-01T00:00:00+00:00', 'externalId' => 'forged', 'attemptCount' => 7,
            'createdByUser' => '/v1/users/' . $ctx['admin']->getId()->toRfc4122(),
        ]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(1, $this->dispatched(), 'handed to the async sender');

        $this->em->clear();
        $m = $this->em->find(OutboundMessage::class, Uuid::fromString($this->jsonBody()['id']));
        self::assertSame(OutboundMessageStatus::Queued, $m->getStatus());
        self::assertNull($m->getSentAt());
        self::assertNull($m->getExternalId());
        self::assertSame(0, $m->getAttemptCount());
        self::assertSame($ctx['member']->getId()->toRfc4122(), $m->getCreatedByUser()?->getId()->toRfc4122(), 'author is the caller');

        $this->client->enableProfiler();
        $this->apiPatch('/v1/outbound_messages/' . $m->getId()->toRfc4122(), $this->jwt($this->managed($ctx['admin'])), ['subject' => 'Re: Frage (korrigiert)']);
        self::assertSame(0, $this->dispatched(), 'an edit is not a second send');
    }

    public function testOnlyFromAMailboxTheAuthorMaySendFrom(): void
    {
        $ctx = $this->seed();
        $own = $this->mailbox($ctx['ws'], false, $ctx['member']);
        $colleagues = $this->mailbox($ctx['ws'], false, $ctx['member2']);
        $shared = $this->mailbox($ctx['ws'], true, null);
        $inboundOnly = $this->mailbox($ctx['ws'], true, null, [ChannelCapability::Inbound->value]);

        $this->post($ctx['member'], $ctx['ws'], $own);
        self::assertSame(201, $this->responseStatus(), 'own personal mailbox');

        $this->post($ctx['member'], $ctx['ws'], $colleagues);
        self::assertContains($this->responseStatus(), [400, 403], 'a colleague\'s personal mailbox (invisible to members: 400)');
        self::assertSame(0, $this->dispatched());

        $this->post($ctx['admin'], $ctx['ws'], $colleagues);
        self::assertSame(403, $this->responseStatus(), 'admins see it, but do not send in a colleague\'s name');
        self::assertSame(0, $this->dispatched());

        $this->post($ctx['guest'], $ctx['ws'], $shared);
        self::assertContains($this->responseStatus(), [400, 403, 404], 'guests do not send from team mailboxes');
        self::assertSame(0, $this->dispatched());

        $this->post($ctx['member'], $ctx['ws'], $inboundOnly);
        self::assertSame(422, $this->responseStatus(), 'mailbox without outbound');

        $this->post($ctx['member'], $ctx['ws'], $shared, ['kind' => 'auto']);
        self::assertSame(422, $this->responseStatus(), 'auto-replies are the system\'s');
        self::assertSame(0, $this->dispatched());

        $other = $this->seed();
        $foreign = $this->mailbox($other['ws'], true, null);
        $this->post($ctx['member'], $ctx['ws'], $foreign);
        self::assertContains($this->responseStatus(), [400, 403, 422], 'mailbox of another workspace');
        self::assertSame(0, $this->dispatched());
    }

    public function testMemberOfTwoWorkspacesCannotSendFromTheOtherOnesMailbox(): void
    {
        $a = $this->seed();
        $b = $this->seed();
        $this->makeMember($this->managed($a['member']), $this->managed($b['ws']), WorkspaceMemberRole::Member);
        $this->em->flush();
        $mailboxOfB = $this->mailbox($b['ws'], true, null);

        $this->post($a['member'], $a['ws'], $mailboxOfB);
        self::assertContains($this->responseStatus(), [400, 403, 422], 'message filed in A, sent from B\'s mailbox');
        self::assertSame(0, $this->dispatched());

        $this->post($a['member'], $b['ws'], $mailboxOfB);
        self::assertSame(201, $this->responseStatus(), 'in B itself it is fine');
    }

    public function testDraftsCreatedByServicesAreNotSent(): void
    {
        $ctx = $this->seed();
        $shared = $this->mailbox($ctx['ws'], true, null);
        // Like RecommendationApplier: a Queued draft via the entity manager waits for approval.
        $draft = (new OutboundMessage())->setChannel($this->managed($shared))->setRecipientRaw('kunde@example.test')->setBody('Entwurf')->setStatus(OutboundMessageStatus::Queued);
        $draft->setWorkspace($this->managed($ctx['ws']));
        $this->em->persist($draft);
        $this->em->flush();

        $this->client->enableProfiler();
        $this->apiGet('/v1/outbound_messages/' . $draft->getId()->toRfc4122(), $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(200, $this->responseStatus());
        self::assertSame(0, $this->dispatched());
    }

    // --- helpers ------------------------------------------------------------------

    /** @return array{ws: Workspace, admin: User, member: User, member2: User, guest: User} */
    private function seed(): array
    {
        $ws = $this->makeWorkspace('out' . bin2hex(random_bytes(3)));
        $ctx = ['ws' => $ws];
        foreach (['admin' => WorkspaceMemberRole::Admin, 'member' => WorkspaceMemberRole::Member, 'member2' => WorkspaceMemberRole::Member, 'guest' => WorkspaceMemberRole::Guest] as $key => $role) {
            $u = $this->makeUser($key . '-' . uniqid() . '@example.test');
            $this->makeMember($u, $ws, $role);
            $ctx[$key] = $u;
        }
        $this->em->flush();

        return $ctx;
    }

    /** @param list<string>|null $caps */
    private function mailbox(Workspace $ws, bool $shared, ?User $owner, ?array $caps = null): Channel
    {
        $c = (new Channel())->setName('Mail ' . uniqid())->setAdapterCode('email_imap')->setIsShared($shared)
            ->setOwnerUser($owner !== null ? $this->managed($owner) : null)
            ->setCapabilities($caps ?? [ChannelCapability::Inbound->value, ChannelCapability::Outbound->value]);
        $c->setWorkspace($this->managed($ws));
        $this->em->persist($c);
        $this->em->flush();

        return $c;
    }

    /** @param array<string, mixed> $extra */
    private function post(User $user, Workspace $ws, Channel $channel, array $extra = []): void
    {
        $this->client->enableProfiler();
        $this->apiRequest('POST', '/v1/outbound_messages', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/ld+json'], json_encode(array_merge([
            'workspace' => '/v1/workspaces/' . $ws->getId()->toRfc4122(),
            'channel' => '/v1/channels/' . $channel->getId()->toRfc4122(),
            'recipientRaw' => 'kunde@example.test',
            'subject' => 'Re: Frage',
            'body' => 'Danke für die Nachricht.',
            'attachments' => [],
            'additionalRecipients' => [],
        ], $extra)));
    }

    /** SendOutboundMessage dispatches of the last request (profiler enabled for it). */
    private function dispatched(): int
    {
        $profile = $this->client->getProfile();
        if ($profile === false) {
            return 0;
        }

        return \count(array_filter(iterator_to_array($profile->getCollector('messenger')->getMessages()), static fn ($m) => (string) $m['message']['type'] === SendOutboundMessage::class));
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
