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

    /** @return array<string, string> the services it takes, each with the keys it is taken for */
    public function needs(): array
    {
        return $this->other === null ? self::instances($this->data, '') : [$this->other => ''];
    }

    /**
     * @param array<array-key, mixed> $data
     * @param string                  $path of the data inside those of the service: "books."
     *
     * @return array<string, string>
     */
    private static function instances(array $data, string $path): array
    {
        $keys = [];

        foreach ($data as $key => $value) {
            $inside = match (true) {
                $value instanceof Instance => [Name::of($value->class) => "{$path}{$key}"],
                \is_array($value) => self::instances($value, "{$path}{$key}."),
                default => [],
            };

            foreach ($inside as $class => $for) {
                $keys[$class] = isset($keys[$class]) ? "{$keys[$class]}, {$for}" : $for;
            }
        }

        return $keys;
    }
}
