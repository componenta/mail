<?php

declare(strict_types=1);

namespace Componenta\Mail;

use Componenta\Mail\Exception\MailExceptionInterface;

interface MailerInterface
{
    /**
     * Submit the message using the provided envelope or Message::envelope().
     * An explicit envelope completely replaces the default transport addresses,
     * but does not alter message headers. Never disclose Bcc recipients in wire headers.
     * Reject unsupported capabilities before handoff; never silently drop recipients,
     * attachments, body representations or requested envelope semantics.
     *
     * Return final submission outcomes (including Unknown when acceptance is ambiguous).
     * Acceptance means handoff to the configured submission transport, not delivery.
     * The result must refer to the effective envelope. No per-message state may leak
     * between calls. The interface does not imply automatic retries or idempotency.
     *
     * @throws MailExceptionInterface Failure known to have happened before any possible handoff.
     */
    public function send(Message $message, ?Envelope $envelope = null): SendResult;
}
