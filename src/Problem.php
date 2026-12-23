<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

/** What is wrong with the wiring of a class. */
final readonly class Problem
{
    /**
     * @param string       $class   whose wiring it is
     * @param string       $message what is wrong and, where it is known, what to do
     * @param list<string> $chain   who needs the class, from the one asked for; empty when it is asked for itself
     * @param string       $key     what the last of them takes it for: a key of its data, or a parameter of its closure, or several; empty when it is
     *                              not known, or the class stands for another
     */
    public function __construct(public string $class, public string $message, public array $chain = [], public string $key = '') {}

    public function text(): string
    {
        return "{$this->class}: {$this->message}" . ($this->chain === [] ? '' : ' (needed by ' . implode(' → ', $this->chain) . ($this->key === '' ? '' : ", as {$this->key}") . ')');
    }

    /**
     * Each on a line of its own.
     *
     * @param list<self> $problems
     */
    public static function texts(array $problems): string
    {
        return implode(PHP_EOL, array_map(static fn(self $problem): string => $problem->text(), $problems));
    }
}
