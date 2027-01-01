<?php

declare(strict_types=1);

namespace App\Service\Inbound;

use App\Channels\AdapterRegistry;
use App\Entity\Enum\InboundEventState;
use App\Entity\InboundEvent;
use App\Erp\EInvoice\IncomingInvoiceImporter;
use App\Message\DispatchAutomationEventMessage;
use App\Message\SuggestConversationTicketMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Turns a Pending {@see InboundEvent} into work and marks it settled.
 *
 * This is the single processing strecke both ingest paths funnel into
 * (webhook push via {@see \App\Controller\Api\WebhookIngestController} and
 * cron pull via {@see \App\Command\ChannelPullCommand}). Threading
 * (event → Conversation) already happened in the adapter; this stage acts on
 * the threaded result.
 *
 * Skeleton: today it just settles the event to Processed. The real pipeline
 * slots into the numbered seams below, each as a separate, independently
 * testable collaborator added to the constructor when it lands:
 *
 *   1. Import-filter   — only events addressed to a workspace person (direct
 *                        assignee or watcher/Mitleser). Irrelevant → Dismissed.
 *                        Shared with the adapter-side pre-filter so backfill and
 *                        webhook filter identically via {@see InboundImportFilter}.
 *                        (ROADMAP: Phase C Schicht 5; the discovered-import
 *                        consumer is C.7.6, still open.)
 *   2. Sender resolve  — from-address → Contact → Customer / project context.
 *   3. Rule engine     — the workspace's inbound automations ("inbound.received"
 *                        trigger): create Task, assign Conversation, tag, etc.
 *   4. AI classify     — Phase D: dispatch a further Messenger step behind
 *                        LlmProviderInterface (same retry/DLQ guarantees).
 *
 * The handler flushes; this service must not flush so it stays composable.
 */
final class InboundEventProcessor
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ContactResolver $contactResolver,
        private readonly MailRelevanceClassifier $relevance,
        private readonly MessageBusInterface $bus,
        private readonly AdapterRegistry $registry,
        private readonly RateLimiterFactory $aiAutoSuggestLimiter,
        private readonly AutoReplyResponder $autoReplyResponder,
        private readonly InboundMuteMatcher $muteMatcher,
        // Externalized rule engine (seam 3): when an automation webhook is
        // configured, notify it about each processed event. Empty = feature off,
        // so we don't even enqueue a message.
        private readonly string $automationWebhookUrl = '',
        // Incoming e-invoices (module `einvoice`); optional so unit tests can leave it out.
        private readonly ?IncomingInvoiceImporter $einvoices = null,
    ) {}

    public function process(InboundEvent $event, bool $live = true): void
    {
        // Conversation threading — create or join the thread. Done here, off the
        // pull thread, so the Conversation has a single writer (this worker):
        // the pull only inserts InboundEvents, so it never contends with us on
        // the Conversation's optimistic lock. Non-threading channels (webhook,
        // social) have no threader → the event stays conversation-less.
        $channel = $event->getChannel();
        $this->registry->getThreader($channel->getAdapterCode())?->attach($channel, $event);

        // Sender resolution — match the from-email onto a known Contact and
        // propagate its Customer onto the conversation (auto-resolve).
        $this->contactResolver->resolveForEvent($event);

        $event->setState(InboundEventState::Processed);

        // E-invoices attached to mail in a SHARED mailbox become incoming
        // invoices (module `einvoice`) — before the mute check, since an
        // invoice is never noise. Personal mailboxes stay private: there the
        // user imports on demand. A broken attachment must not stall the inbox.
        if ($this->einvoices !== null && $channel->isShared() && $event->getAttachments() !== [] && $this->einvoices->isEnabled($event->getWorkspace())) {
            try {
                $this->einvoices->importFromEvent($event);
            } catch (\Throwable $e) {
                $this->logger->error('E-invoice import of inbound event {event} failed: {reason}', ['event' => $event->getId()?->toRfc4122(), 'reason' => $e->getMessage(), 'exception' => $e]);
            }
        }

        // Mute rules: suppress a KIND of message (e.g. 2FA/verification noise).
        // A match flags the Conversation with `mutedAt` (kept + searchable, out
        // of the default inbox) and short-circuits ALL downstream side effects —
        // no auto-reply to a robot sender, no AI spend, no automation dispatch.
        $muted = $this->muteMatcher->matchAndFlag($event, new \DateTimeImmutable());

        if (!$muted) {
            // Auto-reply (receipt acknowledgement) for any mailbox — personal or
            // shared — that has one configured. LIVE-only so a backfill doesn't
            // blast old senders. Loop-safety + throttle live in the responder.
            if ($live) {
                $this->autoReplyResponder->maybeReply($event);
            }

            $this->maybeSuggestTicket($event, $live);

            // Rule engine (seam 3), externalized to n8n: hand the processed event
            // to the automation engine so a workflow can route/tag/escalate it.
            // LIVE only (a backfill must not replay old events into automations),
            // and only when wired — the POST + egress gate live in the async handler.
            $eventId = $event->getId();
            if ($live && $this->automationWebhookUrl !== '' && $eventId !== null) {
                $this->bus->dispatch(new DispatchAutomationEventMessage($eventId));
            }
        }

        $this->logger->info('Inbound event processed.', [
            'inboundEventId' => $event->getId()?->toRfc4122(),
            'channel' => $event->getChannel()->getAdapterCode(),
            'muted' => $muted,
        ]);
    }

    /**
     * Auto-suggest a ticket only for LIVE mail in a SHARED mailbox that the
     * relevance heuristic deems actionable (no newsletters/automated mail).
     * Backfill and personal mailboxes never auto-trigger the LLM — those use the
     * on-demand endpoint. The actual LLM call happens in the ai_agents handler.
     *
     * A per-workspace rate limit caps the spend: a busy mailbox or a pull spike
     * can't burn thousands of paid LLM calls (which is what filled the ai_agents
     * queue). Once the hourly budget is used up, further mail simply gets no
     * auto-suggestion — staff can still trigger it on demand.
     */
    private function maybeSuggestTicket(InboundEvent $event, bool $live): void
    {
        if (!$live || !$event->getChannel()->isShared()) {
            return;
        }
        $conversation = $event->getConversation();
        if ($conversation === null || $conversation->getId() === null) {
            return;
        }
        if (!$this->relevance->isActionable($event)) {
            return;
        }

        // Per-workspace budget: keyed on the workspace so one tenant's flood
        // can't starve/charge another, and the cap is per-tenant.
        $workspaceId = $event->getChannel()->getWorkspace()->getId()?->toRfc4122() ?? 'unknown';
        if (!$this->aiAutoSuggestLimiter->create($workspaceId)->consume(1)->isAccepted()) {
            $this->logger->info('Auto ticket-suggestion skipped: per-workspace AI budget reached.', [
                'workspaceId' => $workspaceId,
                'conversationId' => $conversation->getId()->toRfc4122(),
            ]);

            return;
        }

        $this->bus->dispatch(new SuggestConversationTicketMessage($conversation->getId()));
    }
}
