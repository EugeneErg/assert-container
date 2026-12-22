<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

use EugeneErg\Assert\Assert;
use EugeneErg\Assert\ValidationException;
use Override;
use Psr\Container\ContainerInterface;

/**
 * Builds services. A class needs nothing said about it when its constructor names other classes; the rest is given:
 *
 *     new Container([
 *         Books::class => BooksInDatabase::class,                              // which class stands for an interface
 *         Settings::class => ['limit' => 50],                                  // what no type can tell
 *         PDO::class => static fn(Settings $settings): PDO => new PDO(...),    // what is not made by a constructor alone
 *         Clock::class => $clock,                                              // an object as it is
 *     ]);
 *
 * Every service is one for all who need it. Data given inside the data of a service make an object of its own.
 */
final class Container implements ContainerInterface
{
    private readonly Recipes $recipes;

    /** @var array<class-string, object> */
    private array $services = [];

    /** @var array<class-string, class-string> what is being built now, the innermost last */
    private array $building = [];

    /** @param array<class-string, array<array-key, mixed>|object|string> $given */
    public function __construct(private readonly array $given = [])
    {
        $this->recipes = new Recipes($given);
    }

    /**
     * @template T of object
     *
     * @param class-string<T>|string $id
     *
     * @return ($id is class-string<T> ? T : object)
     *
     * @throws NotFoundException when there is no such class
     * @throws WiringException   with everything that is wrong with it
     */
    #[Override]
    public function get(string $id): object
    {
        return $this->services[$id] ?? $this->build(self::isClass($id) ? $id : throw new NotFoundException($id));
    }

    /** Whether something is given for the class, or it may be built without that. */
    #[Override]
    public function has(string $id): bool
    {
        return self::isClass($id) && ($this->recipes->isGiven($id) || $this->recipes->of($id)->problems === []);
    }

    /**
     * Checks the wiring of the classes, and of everything given, without building any of it.
     *
     * @param class-string ...$classes the services asked for by get()
     */
    public function inspect(string ...$classes): Inspection
    {
        $inspector = new Inspector($this->recipes);
        $wrong = [];

        foreach ([...$classes, ...array_keys($this->given)] as $class) {
            if (self::isClass($class)) {
                $inspector->visit($class);
            } else {
                $wrong[] = new Problem($class, 'There is no such class.');
            }
        }

        $inspection = $inspector->result();

        return new Inspection([...$wrong, ...$inspection->problems], $inspection->unchecked);
    }

    /**
     * @param class-string $class
     *
     * @throws WiringException
     */
    private function build(string $class): object
    {
        $recipe = $this->recipes->of($class);

        if ($recipe->problems !== [] || isset($this->building[$class])) {
            throw $this->failure($class);
        }

        $this->building[$class] = $class;

        try {
            return $this->services[$class] = $recipe->ready ?? ($recipe->other !== null ? $this->get($recipe->other) : $this->make($recipe));
        } catch (ValidationException $exception) {
            throw $this->failure($class, $exception);
        } finally {
            unset($this->building[$class]);
        }
    }

    /**
     * @throws ValidationException
     * @throws WiringException
     */
    private function make(Recipe $recipe): object
    {
        $data = $this->served($recipe->data);

        return $recipe->factory === null ? Assert::hydrate($recipe->class, $data) : ($recipe->factory)(...$data);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     *
     * @throws WiringException
     */
    private function served(array $data): array
    {
        foreach ($data as $key => $value) {
            $data[$key] = match (true) {
                $value instanceof Instance => $this->get($value->class),
                \is_array($value) => $this->served($value),
                default => $value,
            };
        }

        return $data;
    }

    /**
     * Everything that is wrong with what was asked for, not only what was met first.
     *
     * @param class-string $class
     */
    private function failure(string $class, ?ValidationException $exception = null): WiringException
    {
        $inspector = new Inspector($this->recipes);
        $inspector->visit(array_values($this->building)[0] ?? $class);
        $problems = $inspector->result()->problems;
        $chain = array_values(array_diff($this->building, [$class]));

        foreach ($problems === [] && $exception !== null ? $exception->violations : [] as $violation) { // only the objects could tell it
            $problems[] = new Problem($class, $violation->message, $chain);
        }

        return new WiringException($problems, $exception);
    }

    /** @phpstan-assert-if-true class-string $id */
    private static function isClass(string $id): bool
    {
        return class_exists($id) || interface_exists($id);
    }
}
