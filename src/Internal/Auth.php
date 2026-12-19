<?php

declare(strict_types=1);

namespace MailTd\Internal;

/** @internal Keep guest access distinct from every caller-supplied token. */
enum Auth
{
    case Guest;
}
