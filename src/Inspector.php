<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

use EugeneErg\Assert\Assert;
use EugeneErg\Assert\Promise;

/**
 * Goes over the services and what they need, with promises in the place of objects.
 *
 * @internal
 */
final class Inspector
{
    /** @var array<string, string> */
    private array $seen = [];

    /** @var list<Problem> */
    private array $problems = [];

    /** @var list<Problem> */
    private array $unchecked = [];

    /** @var array<string, list<string>> */
    private array $needs = [];

    public function __construct(private readonly Recipes $recipes) {}

    /**
     * @param list<string> $chain who needs it
     * @param string       $key   what the last of them needs it for
     */
    public function visit(string $class, array $chain = [], string $key = ''): void
    {
        $since = array_search($class, $chain, true);

        if ($since !== false) {
            $this->problems[] = new Problem($class, 'It needs itself: ' . implode(' → ', [...\array_slice($chain, $since), $class]) . '.', \array_slice($chain, 0, $since));

            return;
        }

        if (isset($this->seen[$class])) {
            return;
        }

        $this->seen[$class] = $class;
        $recipe = $this->recipes->of($class);

        foreach ($recipe->problems as $problem) {
            $this->problems[] = new Problem($class, $problem, $chain, $key);
        }

        $needs = $recipe->needs();
        $classes = $this->needs[$class] = array_keys($needs);

        foreach ($needs as $needed => $for) {
            $this->visit($needed, [...$chain, $class], $for);
        }

        $missing = array_filter($classes, static fn(string $needed): bool => !Name::isClass($needed));

        if ($recipe->ready === null && $recipe->other === null && $recipe->factory === null && $recipe->problems === [] && $missing === []) {
            $this->check($recipe, $chain, $key);
        }
    }

    public function result(): Inspection
    {
        return new Inspection($this->problems, $this->unchecked, $this->needs);
    }

    /** @param list<string> $chain */
    private function check(Recipe $recipe, array $chain, string $key): void
    {
        /** @var class-string $class a constructor is of a class there is */
        $class = $recipe->class;
        $inspection = Assert::inspect($class, $this->promised($recipe->data));

        foreach ($inspection->violations as $violation) {
            $this->problems[] = new Problem($class, $violation->message, $chain, $key);
        }

        foreach ($inspection->unchecked as $unchecked) {
            if ($unchecked->code !== 'attributes') {
                $this->unchecked[] = new Problem($class, "{$unchecked->label()}: {$unchecked->code} is checked when it is built.", $chain, $key);
            } elseif ($this->isMadeByClosure($recipe->data, $unchecked->path)) { // the data of any other service are checked by themselves
                $this->unchecked[] = new Problem($class, "{$unchecked->label()}: a closure makes it, so its attributes are checked when it is built.", $chain, $key);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<int|string>        $path of an instance in the data
     */
    private function isMadeByClosure(array $data, array $path): bool
    {
        $value = array_reduce($path, static fn(mixed $value, int|string $key): mixed => \is_array($value) ? $value[$key] ?? null : null, $data);

        return $value instanceof Instance && $this->last(Name::of($value->class))->factory !== null;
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
                $value instanceof Instance => $this->promise(Name::of($value->class)),
                \is_array($value) => $this->promised($value),
                default => $value,
            };
        }

        return $data;
    }

    /** What will stand for the service: its problems are told already, and here it is taken as it was asked for. */
    private function promise(string $class): object
    {
        $recipe = $this->last($class);

        return $recipe->problems === [] && $recipe->ready !== null ? $recipe->ready : new Promise($recipe->class); // @phpstan-ignore argument.type (it is there: data with a class that is not are not checked)
    }

    /** The recipe at the end, when one class stands for another. */
    private function last(string $class): Recipe
    {
        $recipe = $this->recipes->of($class);
        $seen = [];

        while ($recipe->other !== null && !isset($seen[$recipe->other])) { // two which stand for each other are told already
            $seen[$recipe->other] = $recipe->other;
            $recipe = $this->recipes->of($recipe->other);
        }

        return $recipe;
    }
}
