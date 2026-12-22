<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

/** What is wrong with the wiring of a class. */
final readonly class Problem
{
    /**
     * @param class-string       $class   whose wiring it is
     * @param string             $message what is wrong and, where it is known, what to do
     * @param list<class-string> $chain   who needs the class, from the one asked for; empty when it is asked for itself
     */
    public function __construct(public string $class, public string $message, public array $chain = []) {}

    public function text(): string
    {
        return "{$this->class}: {$this->message}" . ($this->chain === [] ? '' : ' (needed by ' . implode(' → ', $this->chain) . ')');
    }
}
