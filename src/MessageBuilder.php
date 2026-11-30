<?php

declare(strict_types=1);

namespace Componenta\Mail;

/** Mutable construction helper. Built messages do not share mutable state with the builder. */
final class MessageBuilder
{
    /** @var list<Address> */
    private array $to = [];
    /** @var list<Address> */
    private array $cc = [];
    /** @var list<Address> */
    private array $bcc = [];
    /** @var list<Address> */
    private array $replyTo = [];
    /** @var list<Attachment> */
    private array $attachments = [];
    private ?Address $sender = null;
    private Headers $headers;

    public function __construct(private Address $from, private string $subject, private Body $body)
    {
        $this->headers = new Headers();
    }

    public function addTo(Address ...$addresses): self
    {
        foreach ($addresses as $address) {
            $this->to[] = $address;
        }
        return $this;
    }

    public function addCc(Address ...$addresses): self
    {
        foreach ($addresses as $address) {
            $this->cc[] = $address;
        }
        return $this;
    }

    public function addBcc(Address ...$addresses): self
    {
        foreach ($addresses as $address) {
            $this->bcc[] = $address;
        }
        return $this;
    }

    public function addReplyTo(Address ...$addresses): self
    {
        foreach ($addresses as $address) {
            $this->replyTo[] = $address;
        }
        return $this;
    }

    public function addAttachment(Attachment ...$attachments): self
    {
        foreach ($attachments as $attachment) {
            $this->attachments[] = $attachment;
        }
        return $this;
    }

    public function sender(?Address $sender): self
    {
        $this->sender = $sender;
        return $this;
    }

    public function headers(Headers $headers): self
    {
        $this->headers = $headers;
        return $this;
    }

    public function build(): Message
    {
        return new Message(
            $this->from, $this->subject, $this->body,
            $this->to, $this->cc, $this->bcc, $this->replyTo,
            $this->sender, $this->attachments, $this->headers,
        );
    }
}
