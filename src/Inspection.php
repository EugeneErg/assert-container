<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

/** What {@see Container::inspect()} tells of the wiring. */
final readonly class Inspection
{
    /**
     * @param list<Problem> $problems  what is wrong
     * @param list<Problem> $unchecked what only the objects themselves could tell: it is checked when they are built
     */
    public function __construct(public array $problems, public array $unchecked) {}
}
