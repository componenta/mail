<?php

declare(strict_types=1);

namespace Componenta\Mail\Testing;

use Componenta\Mail\{Envelope, Message};

final readonly class RecordedMail
{
    public function __construct(public Message $message, public Envelope $envelope)
    {
    }
}
