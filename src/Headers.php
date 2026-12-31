<?php

declare(strict_types=1);

namespace Componenta\Mail;

use Componenta\Mail\Exception\InvalidMessageException;
use Componenta\Mail\Internal\Field;

use function in_array;
use function preg_match;
use function str_starts_with;
use function strtolower;

/** Supplemental single-value headers. Structured and transport-owned fields are not writable here. */
final readonly class Headers
{
    /** @var array<string, string> Lowercase, unique header names. */
    public array $values;

    /** @param array<string, string> $values */
    public function __construct(array $values = [])
    {
        $this->values = self::normalize($values);
    }

    /**
     * Validate the actual PHP array at the boundary; PHPDoc types are not runtime checks.
     * @param array<array-key, mixed> $values
     * @return array<string, string>
     */
    private static function normalize(array $values): array
    {
        $normalized = [];
        foreach ($values as $name => $value) {
            if (!is_string($name) || !is_string($value)
                || preg_match('/\A[A-Za-z][A-Za-z0-9-]*\z/D', $name) !== 1
            ) {
                throw new InvalidMessageException('Invalid supplemental header.');
            }
            $key = strtolower($name);
            if (!str_starts_with($key, 'x-') && !str_starts_with($key, 'list-')
                && !in_array($key, ['in-reply-to', 'references', 'auto-submitted', 'precedence', 'feedback-id', 'comments', 'keywords'], true)
            ) {
                throw new InvalidMessageException('Unsupported or transport-owned header.');
            }
            if (isset($normalized[$key])) {
                throw new InvalidMessageException('Duplicate supplemental header.');
            }
            Field::singleLine($value, 'Header value');
            $normalized[$key] = $value;
        }
        return $normalized;
    }

    public function get(string $name): ?string
    {
        return $this->values[strtolower($name)] ?? null;
    }
}
