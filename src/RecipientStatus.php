<?php

declare(strict_types=1);

namespace Componenta\Mail;

enum RecipientStatus: string
{
    /** The submission transport accepted responsibility, not proof of final delivery. */
    case Accepted = 'accepted';
    /** Definitely not accepted; a later retry may be appropriate. */
    case TemporaryFailure = 'temporary_failure';
    /** Definitely not accepted; retrying the same unchanged request is inappropriate. */
    case PermanentFailure = 'permanent_failure';
    /** Acceptance cannot be determined; automatic retry risks duplicate mail. */
    case Unknown = 'unknown';
}
