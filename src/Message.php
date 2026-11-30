<?php

declare(strict_types=1);

namespace Componenta\Mail;

use Componenta\Mail\Exception\InvalidMessageException;
use Componenta\Mail\Internal\AddressList;
use Componenta\Mail\Internal\Field;

final readonly class Message
{
    /** @var list<Address> */
    public array $to;
    /** @var list<Address> */
    public array $cc;
    /** @var list<Address> */
    public array $bcc;
    /** @var list<Address> */
    public array $replyTo;
    /** @var list<Attachment> */
    public array $attachments;

    private Envelope $defaultEnvelope;

    /**
     * @param list<Address> $to
     * @param list<Address> $cc
     * @param list<Address> $bcc
     * @param list<Address> $replyTo
     * @param list<Attachment> $attachments
     */
    public function __construct(
        public Address $from,
        public string $subject,
        public Body $body,
        array $to = [],
        array $cc = [],
        array $bcc = [],
        array $replyTo = [],
        public ?Address $sender = null,
        array $attachments = [],
        public Headers $headers = new Headers(),
    ) {
        Field::singleLine($subject, 'Subject');
        $this->to = AddressList::copy($to);
        $this->cc = AddressList::copy($cc);
        $this->bcc = AddressList::copy($bcc);
        $this->replyTo = AddressList::copy($replyTo);
        $recipients = [...$this->to, ...$this->cc, ...$this->bcc];
        if ($recipients === []) {
            throw new InvalidMessageException('A message requires at least one recipient.');
        }
        // Also rejects duplicate mailboxes across To/Cc/Bcc, avoiding ambiguous visibility.
        $this->defaultEnvelope = new Envelope($sender ?? $from, $recipients);

        $this->attachments = self::validateAttachments($attachments, $body);
    }

    /**
     * @param array<array-key, mixed> $attachments
     * @return list<Attachment>
     */
    private static function validateAttachments(array $attachments, Body $body): array
    {
        if (!array_is_list($attachments)) {
            throw new InvalidMessageException('Expected an attachment list.');
        }
        $seen = [];
        $parts = [];
        foreach ($attachments as $attachment) {
            if (!$attachment instanceof Attachment) {
                throw new InvalidMessageException('Expected Attachment objects.');
            }
            if ($attachment->contentId !== null) {
                if ($body->html === null || isset($seen[$attachment->contentId])) {
                    throw new InvalidMessageException('Inline attachments require an HTML body and unique Content-IDs.');
                }
                $seen[$attachment->contentId] = true;
            }
            $parts[] = $attachment;
        }
        return $parts;
    }

    public function envelope(): Envelope
    {
        return $this->defaultEnvelope;
    }

    /**
     * Whether the visible message headers or effective transport envelope require SMTPUTF8.
     * A blind recipient excluded by an explicit envelope does not appear on the wire.
     */
    public function requiresSmtpUtf8(?Envelope $envelope = null): bool
    {
        if (($envelope ?? $this->defaultEnvelope)->requiresSmtpUtf8()) {
            return true;
        }
        foreach ([$this->from, $this->sender, ...$this->to, ...$this->cc, ...$this->replyTo] as $address) {
            if ($address?->requiresSmtpUtf8 === true) {
                return true;
            }
        }
        return false;
    }
}
