<?php

declare(strict_types=1);

namespace Componenta\Mail\Exception;

final class InvalidMessageException extends \InvalidArgumentException implements MailExceptionInterface
{
}
