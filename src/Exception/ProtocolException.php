<?php

declare(strict_types=1);

namespace MailTd\Exception;

use UnexpectedValueException;

/** The server returned an unexpected response shape or invalid event data. */
final class ProtocolException extends UnexpectedValueException
{
}
