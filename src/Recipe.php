<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

use Closure;

/**
 * How a service comes to be: it is ready, or it is another service, or a closure or a constructor makes it of the data.
 *
 * @internal
 */
final readonly class Recipe
{
    /**
     * @param string                         $class    of the object to come, as far as it is known
     * @param null|string                    $other    the service which stands for this one
     * @param array<array-key, mixed>        $data     for the constructor or the closure, with an {@see Instance} for every service
     * @param null|Closure(mixed...): object $factory
     * @param list<string>                   $problems
     */
    public function __construct(
        public string $class,
        public ?object $ready = null,
        public ?string $other = null,
        public ?Closure $factory = null,
        public array $data = [],
        public array $problems = [],
    ) {}

    /** @return list<string> the services it takes */
    public function needs(): array
    {
        return $this->other === null ? self::instances($this->data) : [$this->other];
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     */
    private static function instances(array $data): array
    {
        $classes = [];

        foreach ($data as $value) {
            if ($value instanceof Instance) {
                $classes[] = Name::of($value->class);
            } elseif (\is_array($value)) {
                $classes = [...$classes, ...self::instances($value)];
            }
        }

        return $classes;
    }
}
