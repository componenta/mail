<?php

declare(strict_types=1);

namespace Componenta\Mail;

use Componenta\Mail\Exception\InvalidMessageException;
use Componenta\Mail\Internal\Field;

use function preg_match;
use function strtolower;

/** A single mailbox, not a formatted address list or a header fragment. */
final readonly class Address implements \Stringable
{
    public string $email;
    public string $localPart;
    public string $domain;
    public bool $requiresSmtpUtf8;

    public function __construct(string $email, public string $name = '')
    {
        Field::singleLine($email, 'Mailbox');
        Field::singleLine($name, 'Display name');

        if (substr_count($email, '@') !== 1) {
            throw new InvalidMessageException('Expected a single mailbox.');
        }
        [$local, $domain] = explode('@', $email, 2);
        if ($local === '' || strlen($local) > 64 || $domain === '') {
            throw new InvalidMessageException('Invalid mailbox length.');
        }

        foreach (explode('.', $local) as $atom) {
            if ($atom === ''
                || preg_match('~[^A-Za-z0-9!#$%&\x27*+/=?^_\x60{|}\x7e\x2d\x80-\x{10FFFF}]~u', $atom) !== 0
                || preg_match('/[\p{C}\p{Z}]/u', $atom) !== 0
            ) {
                throw new InvalidMessageException('Invalid or unsupported mailbox local part.');
            }
        }

        if (preg_match('/[^\x00-\x7f]/', $domain) === 1) {
            if (!function_exists('idn_to_ascii')) {
                throw new InvalidMessageException('Unicode domains require ext-intl; supply an ASCII IDNA domain instead.');
            }
            $info = [];
            $ascii = idn_to_ascii(
                $domain,
                IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ,
                INTL_IDNA_VARIANT_UTS46,
                $info,
            );
            if ($ascii === false || !is_array($info) || ($info['errors'] ?? null) !== 0) {
                throw new InvalidMessageException('Invalid internationalized domain.');
            }
            $domain = $ascii;
        }

        $domain = strtolower($domain);
        if (strlen($domain) > 253 || strlen($local . '@' . $domain) > 254) {
            throw new InvalidMessageException('Mailbox exceeds SMTP length limits.');
        }
        foreach (explode('.', $domain) as $label) {
            if (preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $label) !== 1) {
                throw new InvalidMessageException('Invalid or unsupported DNS domain.');
            }
        }

        $this->email = $local . '@' . $domain;
        $this->localPart = $local;
        $this->domain = $domain;
        $this->requiresSmtpUtf8 = preg_match('/[^\x00-\x7f]/', $local) === 1;
    }

    public function __toString(): string
    {
        return $this->email;
    }
}
