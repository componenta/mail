<?php

declare(strict_types=1);

namespace Componenta\Mail\Internal;

use Componenta\Mail\Address;
use Componenta\Mail\Exception\InvalidMessageException;

/** @internal */
final class AddressList
{
    /**
     * @param array<array-key, mixed> $addresses
     * @return list<Address>
     */
    public static function copy(array $addresses, bool $required = false): array
    {
        if (!array_is_list($addresses) || ($required && $addresses === [])) {
            throw new InvalidMessageException('Expected a list of mailboxes' . ($required ? ' with at least one entry.' : '.'));
        }
        $seen = [];
        $result = [];
        foreach ($addresses as $address) {
            if (!$address instanceof Address || isset($seen[$address->email])) {
                throw new InvalidMessageException('Address lists must contain unique Address objects.');
            }
            $seen[$address->email] = true;
            $result[] = $address;
        }
        return $result;
    }
}
