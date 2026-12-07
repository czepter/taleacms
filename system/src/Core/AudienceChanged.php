<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The number of people a newsletter goes to is not the number the person confirmed: somebody signed up, unsubscribed or was kept off the
 * list between the question and the click. Nothing was sent; the answer is to look at the new number and confirm again.
 */
final class AudienceChanged extends \DomainException
{
    public function __construct(public readonly int $confirmed, public readonly int $now)
    {
        parent::__construct(sprintf('The number of subscribers changed from %d to %d – nothing was sent. Check the new number and confirm again.', $confirmed, $now));
    }
}
