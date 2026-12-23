<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

use LogicException;
use Psr\Container\NotFoundExceptionInterface;

/** What was asked for is not in the container: there is no such class, or it is not said how to build it. */
final class NotFoundException extends LogicException implements NotFoundExceptionInterface
{
    /** @param list<Problem> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(Problem::texts($problems));
    }
}
