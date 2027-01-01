<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Channels\AdapterRegistry;
use App\Entity\BusinessDocument;
use App\Entity\Channel;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\ChannelCapability;
use App\Entity\Enum\OutboundMessageStatus;
use App\Entity\OutboundMessage;
use App\Entity\User;
use App\Message\SendOutboundMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends a posted document to the customer by e-mail, with its archived PDF,
 * through one of the workspace's mailboxes — the same outbound layer the inbox
 * replies with, so the mail leaves from the company's own address and the
 * egress gate applies.
 *
 * Only posted documents are sent: the attachment must be the archived,
 * checksummed PDF, never a preview that can still change.
 */
final class BusinessDocumentMailer
{
    private const int MAX_RECIPIENTS = 10;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BusinessDocumentPdf $pdf,
        private readonly AdapterRegistry $adapters,
        private readonly MessageBusInterface $bus,
        private readonly TranslatorInterface $translator,
        private readonly LocaleSwitcher $locale,
        private readonly ValidatorInterface $validator,
    ) {}

    /**
     * Pre-filled mail for the send dialog. Text in the document language
     * (German for now, like the PDF), addressed as "Sie" — it goes to customers.
     *
     * @return array{to: string, subject: string, body: string, channels: list<array{id: string, name: string, address: ?string}>}
     */
    public function draft(BusinessDocument $document, User $user): array
    {
        $customer = $document->getCustomerSnapshot() ?? BusinessDocumentSnapshots::customer($document);
        $seller = $document->getSellerSnapshot() ?? [];

        [$subject, $body] = $this->locale->runWithLocale(BusinessDocumentPdf::DOCUMENT_LOCALE, function () use ($document, $seller, $user): array {
            $type = $this->translator->trans('type.' . $document->getType()->value, [], 'documents');
            $money = new \NumberFormatter(BusinessDocumentPdf::DOCUMENT_LOCALE . '_DE', \NumberFormatter::CURRENCY);
            $params = [
                '%type%' => $type,
                '%number%' => (string) $document->getNumber(),
                '%amount%' => (string) $money->formatCurrency($document->getGrossMinor() / 100, $document->getCurrency()),
                '%due%' => $document->getDueDate()?->format('d.m.Y') ?? '',
                '%company%' => (string) ($seller['legalName'] ?? ''),
                '%sender%' => $user->getFullName(),
            ];
            $intro = $document->getDueDate() !== null ? 'mail.body_due' : 'mail.body';
            $body = implode("\n\n", array_filter([
                $this->translator->trans('mail.greeting', [], 'documents'),
                $this->translator->trans($intro, $params, 'documents'),
                trim($this->translator->trans('mail.closing', $params, 'documents')),
            ]));

            $subject = $this->translator->trans('mail.subject', $params, 'documents');
            // No company name (profile incomplete): drop the dangling separator.
            return [trim($params['%company%'] === '' ? rtrim($subject, ' –') : $subject), $body];
        });

        return [
            'to' => (string) ($customer['email'] ?? ''),
            'subject' => $subject,
            'body' => $body,
            'channels' => array_map(static fn (Channel $c) => [
                'id' => $c->getId()->toRfc4122(),
                'name' => $c->getName(),
                'address' => $c->getAddress(),
            ], $this->senderChannels($document, $user)),
        ];
    }

    /**
     * Mailboxes the user may send a document from: the workspace's shared
     * mailboxes and the user's own personal one — never a colleague's personal
     * mailbox, not even for admins. Only channels that can actually send mail.
     *
     * @return list<Channel>
     */
    public function senderChannels(BusinessDocument $document, User $user): array
    {
        $channels = $this->em->getRepository(Channel::class)->findBy(['workspace' => $document->getWorkspace(), 'isEnabled' => true], ['name' => 'ASC']);

        return array_values(array_filter($channels, fn (Channel $c): bool => ($c->isShared() || $c->getOwnerUser() === $user)
            && str_starts_with($c->getAdapterCode(), 'email_')
            && $c->supports(ChannelCapability::Outbound)
            && $this->adapters->tryOutbound($c->getAdapterCode()) !== null));
    }

    /**
     * Queues the mail and hands it to the async sender. Archives the PDF first
     * if that did not happen at posting (PDF service was down) — throws
     * {@see \App\Erp\Pdf\PdfUnavailableException} when it still cannot.
     *
     * @param list<string> $cc
     */
    public function send(BusinessDocument $document, User $user, ?Channel $channel, string $to, array $cc, string $subject, string $body): OutboundMessage
    {
        if ($document->getStatus() === BusinessDocumentStatus::Draft) {
            throw new DocumentRuleException('Post the document before sending it — only the archived PDF is sent.');
        }
        if ($channel === null || !\in_array($channel, $this->senderChannels($document, $user), true)) {
            throw new DocumentRuleException('Choose a mailbox you may send from.');
        }
        $to = trim($to);
        $cc = array_values(array_unique(array_filter(array_map('trim', $cc), static fn (string $a) => $a !== '' && $a !== $to)));
        if (\count($cc) + 1 > self::MAX_RECIPIENTS) {
            throw new DocumentRuleException('Send to at most {{ max }} recipients.', ['{{ max }}' => (string) self::MAX_RECIPIENTS]);
        }
        foreach ([$to, ...$cc] as $address) {
            // mb_strlen guard: the recipient column holds 200 characters.
            if ($address === '' || mb_strlen($address) > 200 || \count($this->validator->validate($address, new Email(mode: Email::VALIDATION_MODE_STRICT))) > 0) {
                throw new DocumentRuleException('"{{ address }}" is not a valid e-mail address.', ['{{ address }}' => $address]);
            }
        }
        $subject = trim($subject);
        if ($subject === '' || mb_strlen($subject) > 250 || preg_match('/[\r\n]/', $subject) === 1 || trim($body) === '') {
            throw new DocumentRuleException('Subject (up to 250 characters) and text are required.');
        }

        $bytes = $this->pdf->pdf($document);
        $path = $document->getPdfPath();
        if ($path === null) {
            // pdf() archives every posted document; a null path means it could not.
            throw new \LogicException('Posted document without archived PDF.');
        }

        $attachments = [[
            'storedAt' => $path,
            'filename' => $document->getNumber() . '.pdf',
            'mimeType' => 'application/pdf',
            'sizeBytes' => \strlen($bytes),
        ]];
        // Public authorities process the bare XRechnung, not the PDF around it.
        $xml = ($document->getCustomerSnapshot()['leitwegId'] ?? null) !== null ? $this->pdf->einvoiceXml($document) : null;
        if ($xml !== null) {
            $attachments[] = [
                'storedAt' => $document->getEinvoicePath(),
                'filename' => $document->getNumber() . '.xml',
                'mimeType' => 'application/xml',
                'sizeBytes' => \strlen($xml),
            ];
        }

        $message = (new OutboundMessage())
            ->setChannel($channel)
            ->setRecipientRaw($to)
            ->setAdditionalRecipients(array_map(static fn (string $a) => ['address' => $a, 'kind' => 'cc'], $cc))
            ->setSubject($subject)
            ->setBody($body)
            ->setAttachments($attachments)
            ->setCreatedByUser($user)
            ->setStatus(OutboundMessageStatus::Queued);
        $message->setWorkspace($document->getWorkspace());
        $document->markSent(new \DateTimeImmutable());

        $this->em->persist($message);
        $this->em->flush();
        // After the flush, so the async consumer finds the committed row.
        $this->bus->dispatch(new SendOutboundMessage($message->getId()));

        return $message;
    }
}
