<?php

declare(strict_types=1);

namespace Componenta\Mail;

use Componenta\Mail\Exception\InvalidMessageException;
use Componenta\Mail\Internal\Field;

/** Exactly one final submission outcome for each effective envelope recipient. */
final readonly class SendResult
{
    /** @var non-empty-list<RecipientResult> */
    public array $recipients;

    /** @param non-empty-list<RecipientResult> $recipients */
    public function __construct(
        public Envelope $envelope,
        array $recipients,
        public ?string $transportId = null,
    ) {
        if ($transportId !== null) {
            Field::singleLine($transportId, 'Transport identifier');
            if ($transportId === '') {
                throw new InvalidMessageException('Transport identifier cannot be empty.');
            }
        }
        $byAddress = self::mapOutcomes($recipients);

        if (count($byAddress) !== count($envelope->recipients)) {
            throw new InvalidMessageException('Every envelope recipient needs exactly one outcome.');
        }
        $ordered = [];
        foreach ($envelope->recipients as $address) {
            if (!isset($byAddress[$address->email])) {
                throw new InvalidMessageException('Outcome does not match the envelope.');
            }
            $ordered[] = new RecipientResult($address, $byAddress[$address->email]);
        }
        $this->recipients = $ordered;
    }

    /**
     * @param array<array-key, mixed> $recipients
     * @return array<string, RecipientStatus>
     */
    private static function mapOutcomes(array $recipients): array
    {
        if (!array_is_list($recipients)) {
            throw new InvalidMessageException('Expected a list of recipient results.');
        }
        $byAddress = [];
        foreach ($recipients as $result) {
            if (!$result instanceof RecipientResult || isset($byAddress[$result->recipient->email])) {
                throw new InvalidMessageException('Invalid or duplicate recipient outcome.');
            }
            $byAddress[$result->recipient->email] = $result->status;
        }
        return $byAddress;
    }

    public static function uniform(Envelope $envelope, RecipientStatus $status, ?string $transportId = null): self
    {
        return new self(
            $envelope,
            array_map(static fn(Address $address): RecipientResult => new RecipientResult($address, $status), $envelope->recipients),
            $transportId,
        );
    }

    public function allAccepted(): bool
    {
        foreach ($this->recipients as $result) {
            if ($result->status !== RecipientStatus::Accepted) {
                return false;
            }
        }
        return true;
    }

    /** @return list<Address> */
    public function recipientsWithStatus(RecipientStatus $status): array
    {
        $addresses = [];
        foreach ($this->recipients as $result) {
            if ($result->status === $status) {
                $addresses[] = $result->recipient;
            }
        }
        return $addresses;
    }
}
