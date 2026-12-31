<?php

declare(strict_types=1);

namespace Componenta\Mail;

use Componenta\Mail\Exception\InvalidMessageException;

use function preg_match;
use function str_contains;

/** Explicit UTF-8 representations. No content sniffing or implicit HTML conversion. */
final readonly class Body
{
    public function __construct(public ?string $text = null, public ?string $html = null)
    {
        if ($text === null && $html === null) {
            throw new InvalidMessageException('At least one body representation is required.');
        }
        foreach ([$text, $html] as $part) {
            if ($part !== null && (preg_match('//u', $part) !== 1 || str_contains($part, "\0"))) {
                throw new InvalidMessageException('Body must be valid UTF-8 without NUL bytes.');
            }
        }
    }

    public static function plain(string $text): self
    {
        return new self(text: $text);
    }

    public static function html(string $html, ?string $text = null): self
    {
        return new self(text: $text, html: $html);
    }
}
