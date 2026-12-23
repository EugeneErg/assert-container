<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

use ReflectionClass;

/**
 * PHP takes the name of a class in any case and with a leading backslash; a service is kept by the one it is declared with.
 *
 * @internal
 */
final class Name
{
    /** @return ($name is class-string ? class-string : string) the name as it was given, when there is no such class */
    public static function of(string $name): string
    {
        return self::isClass($name) ? (new ReflectionClass($name))->getName() : $name;
    }

    /** @phpstan-assert-if-true class-string $name */
    public static function isClass(string $name): bool
    {
        return class_exists($name) || interface_exists($name);
    }

    /** What is the same for all the ways to write a name, with nothing loaded. */
    public static function key(string $name): string
    {
        return strtolower(ltrim($name, '\\'));
    }
}
