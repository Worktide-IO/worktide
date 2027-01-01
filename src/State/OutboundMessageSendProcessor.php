<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Enum\ChannelCapability;
use App\Entity\Enum\OutboundMessageKind;
use App\Entity\Enum\OutboundMessageStatus;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\OutboundMessage;
use App\Entity\User;
use App\Message\SendOutboundMessage;
use App\Repository\WorkspaceMemberRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A message a person writes in the inbox (POST /v1/outbound_messages) is meant
 * to go out — so it is handed to the async sender right after it is stored.
 * Before this, the row was created Queued and nothing ever delivered it.
 *
 * Only the API POST is affected: drafts that services create through the
 * entity manager (AI outreach, absence notifications) keep waiting for
 * approval, as {@see \App\Service\Outbound\OutboundMessageSender} requires.
 *
 * Because the message really leaves the building now, the sender mailbox is
 * checked: a shared mailbox for internal members, a personal one only for its
 * owner — not for admins either, a mail from a colleague's address would be
 * sent in their name. Delivery state is the server's, never the client's.
 */
#[AsDecorator('api_platform.doctrine.orm.state.persist_processor', priority: 15)]
final class OutboundMessageSendProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ProcessorInterface $inner,
        private readonly Security $security,
        private readonly WorkspaceMemberRepository $members,
        private readonly MessageBusInterface $bus,
        private readonly TranslatorInterface $translator,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$data instanceof OutboundMessage || !$operation instanceof Post) {
            return $this->inner->process($data, $operation, $uriVariables, $context);
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }
        $channel = $data->getChannel();
        if ($channel->getWorkspace() !== $data->getWorkspace() || !$this->maySendFrom($user, $channel)) {
            throw new AccessDeniedHttpException($this->translator->trans('error.outbound.mailbox_not_allowed'));
        }
        if (!$channel->supports(ChannelCapability::Outbound) || !$channel->isEnabled()) {
            throw new UnprocessableEntityHttpException($this->translator->trans('error.outbound.mailbox_cannot_send'));
        }
        if ($data->getKind() === OutboundMessageKind::AutoReply) {
            throw new UnprocessableEntityHttpException($this->translator->trans('error.outbound.auto_reply_system_only'));
        }

        $data->setStatus(OutboundMessageStatus::Queued)
            ->setStatusReason(null)
            ->setAttemptCount(0)
            ->setSentAt(null)
            ->setExternalId(null)
            ->setOpenedAt(null)
            ->setClickedAt(null)
            ->setCreatedByRecommendationId(null);
        // createdByUser: AuditableSubscriber stamps the caller on persist.

        $result = $this->inner->process($data, $operation, $uriVariables, $context);
        // The persist processor has flushed: the async consumer finds the row.
        $this->bus->dispatch(new SendOutboundMessage($data->getId()));

        return $result;
    }

    private function maySendFrom(User $user, \App\Entity\Channel $channel): bool
    {
        if (!$channel->isShared()) {
            return $channel->getOwnerUser() === $user;
        }
        $member = $this->members->findOneBy(['workspace' => $channel->getWorkspace(), 'user' => $user, 'isActive' => true]);

        return $member !== null && $member->getRole() !== WorkspaceMemberRole::Guest;
    }
}
