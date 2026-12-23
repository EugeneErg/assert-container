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

    /** @var array<string, object> */
    private array $services = [];

    /** @var array<string, string> what is being built now, the innermost last */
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
     * @throws NotFoundException when has() tells there is none
     * @throws WiringException   with everything that is wrong with it
     */
    #[Override]
    public function get(string $id): object
    {
        // @infection-ignore-all the same service either way, only sooner
        return $this->services[$id] ?? $this->find($id);
    }

    /** Whether something is given for the class, or it may be built without that. */
    #[Override]
    public function has(string $id): bool
    {
        return Name::isClass($id) && ($this->recipes->isGiven($id) || $this->recipes->of($id)->problems === []);
    }

    /**
     * Checks the wiring of the classes, and of everything given, without building any of it.
     *
     * @param class-string ...$classes the services asked for by get()
     */
    public function inspect(string ...$classes): Inspection
    {
        $inspector = new Inspector($this->recipes);

        foreach ([...$classes, ...array_keys($this->given)] as $class) {
            $inspector->visit(Name::of($class));
        }

        $inspection = $inspector->result();

        return new Inspection([...$inspection->problems, ...$this->recipes->misnamed()], $inspection->unchecked, $inspection->needs);
    }

    /**
     * @throws NotFoundException
     * @throws WiringException
     */
    private function find(string $id): object
    {
        $class = Name::of($id);

        if (!$this->has($class)) {
            $inspector = new Inspector($this->recipes);
            $inspector->visit($class, array_values($this->building));

            throw new NotFoundException($inspector->result()->problems);
        }

        return $this->service($class);
    }

    /** @throws WiringException */
    private function service(string $class): object
    {
        return $this->services[$class] ?? $this->build($class);
    }

    /** @throws WiringException */
    private function build(string $class): object
    {
        $recipe = $this->recipes->of($class);

        if ($recipe->problems !== [] || isset($this->building[$class])) {
            throw $this->failure($class);
        }

        $this->building[$class] = $class;

        try {
            return $this->services[$class] = $recipe->ready ?? ($recipe->other !== null ? $this->service($recipe->other) : $this->make($recipe));
        } finally {
            unset($this->building[$class]);
        }
    }

    /** @throws WiringException */
    private function make(Recipe $recipe): object
    {
        $data = $this->served($recipe->data);

        if ($recipe->factory !== null) {
            return ($recipe->factory)(...$data);
        }

        /** @var class-string $class a constructor is of a class there is */
        $class = $recipe->class;

        try {
            return Assert::hydrate($class, $data);
        } catch (ValidationException $exception) {
            // when the data are right, it is the constructor that has thrown it, about something of its own
            throw Assert::attributes($class)->validate($data) ? $exception : $this->failure($class, $exception); // @phpstan-ignore missingType.checkedException (it belongs to the service)
        }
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
                $value instanceof Instance => $this->service(Name::of($value->class)),
                \is_array($value) => $this->served($value),
                default => $value,
            };
        }

        return $data;
    }

    /** Everything that is wrong with what was asked for, not only what was met first. */
    private function failure(string $class, ?ValidationException $exception = null): WiringException
    {
        $chain = array_values($this->building);
        $inspector = new Inspector($this->recipes);
        $inspector->visit($chain[0] ?? $class);
        $problems = $inspector->result()->problems;

        if ($problems === [] && $exception === null) { // a closure has asked the container for it by itself
            $inspector->visit($class, $chain);
            $problems = $inspector->result()->problems;
        }

        foreach ($problems === [] && $exception !== null ? $exception->violations : [] as $violation) { // only the objects could tell it
            $problems[] = new Problem($class, $violation->message, \array_slice($chain, 0, -1));
        }

        return new WiringException($problems, $exception);
    }
}
