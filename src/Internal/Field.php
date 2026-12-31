<?php

declare(strict_types=1);

namespace Componenta\Mail\Internal;

use Componenta\Mail\Exception\InvalidMessageException;

use function preg_match;

/** @internal */
final class Field
{
    public static function singleLine(string $value, string $field): void
    {
        if (preg_match('//u', $value) !== 1 || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value) !== 0) {
            throw new InvalidMessageException($field . ' must be valid UTF-8 without control characters or line breaks.');
        }
    }
}
