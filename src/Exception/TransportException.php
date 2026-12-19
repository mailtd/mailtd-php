<?php

declare(strict_types=1);

namespace MailTd\Exception;

use RuntimeException;

/** A connection failed, timed out or ended before the caller stopped the stream. */
final class TransportException extends RuntimeException
{
}
