<?php

declare(strict_types=1);

namespace Talea\Core;

/** The key of the suppression list is stored but cannot be opened with the key in use (Core\Suppression::key). */
final class SuppressionKeyUnreadable extends \RuntimeException
{
}
