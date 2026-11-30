<?php

declare(strict_types=1);

namespace Componenta\Mail;

final readonly class RecipientResult
{
    public function __construct(public Address $recipient, public RecipientStatus $status)
    {
    }
}
