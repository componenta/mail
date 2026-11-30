<?php

declare(strict_types=1);

namespace Componenta\Mail;

use Componenta\Mail\Internal\AddressList;

/** Transport addresses; a null sender explicitly represents the empty SMTP reverse path. */
final readonly class Envelope
{
    /** @var non-empty-list<Address> */
    public array $recipients;

    /** @param non-empty-list<Address> $recipients */
    public function __construct(public ?Address $sender, array $recipients)
    {
        $list = AddressList::copy($recipients, true);
        if ($list === []) {
            throw new \LogicException('Unreachable empty recipient list.');
        }
        $this->recipients = $list;
    }

    public function requiresSmtpUtf8(): bool
    {
        if ($this->sender?->requiresSmtpUtf8 === true) {
            return true;
        }
        foreach ($this->recipients as $recipient) {
            if ($recipient->requiresSmtpUtf8) {
                return true;
            }
        }
        return false;
    }
}
