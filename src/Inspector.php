<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

use EugeneErg\Assert\Assert;
use EugeneErg\Assert\Promise;
use EugeneErg\Assert\Unchecked;

/**
 * Goes over the services and what they need, with promises in the place of objects.
 *
 * @internal
 */
final class Inspector
{
    /** @var array<class-string, class-string> */
    private array $seen = [];

    /** @var list<Problem> */
    private array $problems = [];

    /** @var list<Problem> */
    private array $unchecked = [];

    public function __construct(private readonly Recipes $recipes) {}

    /**
     * @param class-string       $class
     * @param list<class-string> $chain who needs it
     */
    public function visit(string $class, array $chain = []): void
    {
        $since = array_search($class, $chain, true);

        if ($since !== false) {
            $this->problems[] = new Problem($class, 'It needs itself: ' . implode(' → ', [...\array_slice($chain, $since), $class]) . '.', \array_slice($chain, 0, $since));
        }

        if (isset($this->seen[$class])) {
            return;
        }

        $this->seen[$class] = $class;
        $recipe = $this->recipes->of($class);

        foreach ($recipe->problems as $problem) {
            $this->problems[] = new Problem($class, $problem, $chain);
        }

        foreach ($recipe->needs() as $needed) {
            $this->visit($needed, [...$chain, $class]);
        }

        if ($recipe->ready === null && $recipe->other === null && $recipe->factory === null && $recipe->problems === []) {
            $this->check($class, $this->promised($recipe->data), $chain);
        }
    }

    public function result(): Inspection
    {
        return new Inspection($this->problems, $this->unchecked);
    }

    /**
     * @param class-string            $class
     * @param array<array-key, mixed> $data
     * @param list<class-string>      $chain
     */
    private function check(string $class, array $data, array $chain): void
    {
        $inspection = Assert::inspect($class, $data);

        foreach ($inspection->violations as $violation) {
            $this->problems[] = new Problem($class, $violation->message, $chain);
        }

        foreach ($inspection->unchecked as $unchecked) {
            if ($unchecked->code !== 'attributes') { // the data of a promised service are checked by themselves
                $this->unchecked[] = new Problem($class, self::describe($unchecked), $chain);
            }
        }
    }

    private static function describe(Unchecked $unchecked): string
    {
        return "{$unchecked->label()}: {$unchecked->code} is checked when it is built.";
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function promised(array $data): array
    {
        foreach ($data as $key => $value) {
            $data[$key] = match (true) {
                $value instanceof Instance => $this->promise($value->class),
                \is_array($value) => $this->promised($value),
                default => $value,
            };
        }

        return $data;
    }

    /**
     * What will stand for the service: its problems are told already, and here it is taken as it was asked for.
     *
     * @param class-string $class
     */
    private function promise(string $class): object
    {
        $recipe = $this->recipes->of($class);
        $seen = [];

        while ($recipe->other !== null && !isset($seen[$recipe->other])) { // two which stand for each other are told already
            $seen[$recipe->other] = $recipe->other;
            $recipe = $this->recipes->of($recipe->other);
        }

        return $recipe->problems === [] && $recipe->ready !== null ? $recipe->ready : new Promise($recipe->class);
    }
}
