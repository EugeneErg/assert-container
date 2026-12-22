<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

/**
 * "Here is the service of this class": stands in the data given for a class where its type does not tell which one,
 * or where another one is meant.
 *
 *     Reports::class => ['connection' => new Instance(ReportsConnection::class)]
 *     Pipeline::class => ['steps' => [new Instance(First::class), new Instance(Second::class)]]
 */
final readonly class Instance
{
    /** @param class-string $class */
    public function __construct(public string $class) {}
}
