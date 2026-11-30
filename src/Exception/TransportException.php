<?php

declare(strict_types=1);

namespace Componenta\Mail\Exception;

/** A failure known to have occurred before any possible handoff. */
class TransportException extends \RuntimeException implements MailExceptionInterface
{
}
