<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

use LogicException;
use Psr\Container\ContainerExceptionInterface;
use Throwable;

/** The service cannot be built as the container is told. */
final class WiringException extends LogicException implements ContainerExceptionInterface
{
    /** @param list<Problem> $problems */
    public function __construct(public readonly array $problems, ?Throwable $previous = null)
    {
        parent::__construct(implode(PHP_EOL, array_map(static fn(Problem $problem): string => $problem->text(), $problems)), previous: $previous);
    }
}
