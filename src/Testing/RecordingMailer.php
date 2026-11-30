<?php

declare(strict_types=1);

namespace Componenta\Mail\Testing;

use Componenta\Mail\{Envelope, MailerInterface, Message, RecipientStatus, SendResult};

/** A test double; no external delivery. Retains messages until explicitly cleared. */
final class RecordingMailer implements MailerInterface
{
    /** @var list<RecordedMail> */
    private array $records = [];

    public function __construct(private readonly RecipientStatus $status = RecipientStatus::Accepted)
    {
    }

    public function send(Message $message, ?Envelope $envelope = null): SendResult
    {
        $effective = $envelope ?? $message->envelope();
        $result = SendResult::uniform($effective, $this->status);
        $this->records[] = new RecordedMail($message, $effective);
        return $result;
    }

    /** @return list<RecordedMail> */
    public function records(): array
    {
        return $this->records;
    }

    public function clear(): void
    {
        $this->records = [];
    }
}
