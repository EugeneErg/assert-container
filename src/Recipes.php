<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer;

use Closure;
use EugeneErg\Assert\Assert;
use EugeneErg\Assert\Parameter;
use EugeneErg\Collections\CollectionShape;
use LogicException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use Psr\Container\ContainerInterface;

/**
 * Tells how to build a class from what is given for it and what its constructor asks for. Builds nothing.
 *
 * @internal
 */
final readonly class Recipes
{
    /** @var array<string, array<array-key, mixed>|object|string> by the key of the name: no class is loaded for it */
    private array $given;

    /** @var array<string, string> the names as they were given, by the same keys */
    private array $names;

    /** @var list<string> the names given again, written another way */
    private array $again;

    /** @param array<string, array<array-key, mixed>|object|string> $given */
    public function __construct(array $given)
    {
        $values = $names = $again = [];

        foreach ($given as $name => $value) {
            $key = Name::key($name);

            if (isset($names[$key])) {
                $again[] = $name;
            }

            $values[$key] = $value;
            $names[$key] = $name;
        }

        $this->given = $values;
        $this->names = $names;
        $this->again = $again;
    }

    public function isGiven(string $class): bool
    {
        return isset($this->given[Name::key($class)]);
    }

    /**
     * What was given by a name it is not looked for by.
     *
     * @return list<Problem>
     */
    public function misnamed(): array
    {
        $problems = array_map(static fn(string $name): Problem => new Problem(Name::of($name), "It is given twice, the second time as {$name}."), $this->again);

        foreach ($this->names as $key => $name) {
            $class = Name::of($name);

            if (Name::key($class) !== $key) {
                $problems[] = new Problem($class, "It is given as {$name}, which is an alias: give it by its own name.");
            }
        }

        return $problems;
    }

    /** @param string $class as {@see Name::of()} tells it */
    public function of(string $class): Recipe
    {
        if (!Name::isClass($class)) {
            return new Recipe($class, problems: ['There is no such class.']);
        }

        $given = $this->given[Name::key($class)] ?? null;

        return match (true) {
            $given instanceof Closure && $class !== Closure::class => $this->factory($class, $given),
            \is_object($given) => new Recipe($class, ready: $given, problems: $given instanceof $class ? [] : [get_debug_type($given) . ' is given for it, which is no ' . $class . '.']),
            \is_string($given) => $this->other($class, $given),
            default => $this->constructor($class, $given),
        };
    }

    /** @param class-string $class */
    private function other(string $class, string $other): Recipe
    {
        return match (true) {
            !Name::isClass($other) => new Recipe($class, problems: ["{$other} is given for it, but there is no such class."]),
            Name::of($other) === $class => new Recipe($class, problems: ['It is given for itself: leave it out, a class is built without that.']),
            !is_a($other, $class, true) => new Recipe($class, problems: ["{$other} is given for it, which is no {$class}."]),
            default => new Recipe($class, other: Name::of($other)),
        };
    }

    /**
     * @param class-string              $class
     * @param Closure(mixed...): object $factory
     */
    private function factory(string $class, Closure $factory): Recipe
    {
        $function = new ReflectionFunction($factory);
        $type = $function->getReturnType();
        $made = $type instanceof ReflectionNamedType && !$type->allowsNull() ? $type->getName() : '';
        $problems = is_a($made, $class, true) ? [] : ["The closure given for it must declare that it returns {$class}."];
        $data = [];

        foreach ($function->getParameters() as $parameter) {
            $needed = $this->needed($parameter);

            if ($needed !== null) {
                $data[$parameter->getName()] = new Instance($needed);
            } elseif (!$parameter->isOptional()) {
                $problems[] = "The closure given for it takes \${$parameter->getName()}: it may take only services, each by its class.";
            }
        }

        /** @var class-string $made checked above; the class asked for stands in its place when it is wrong */
        $made = $problems === [] ? $made : $class;

        return new Recipe($made, factory: $factory, data: $data, problems: $problems);
    }

    /** @return null|class-string the service for a parameter of a closure */
    private function needed(ReflectionParameter $parameter): ?string
    {
        $type = $parameter->getType();
        $name = $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : '';

        return Name::isClass($name) && (!$parameter->isOptional() || $this->isGiven($name)) ? $name : null;
    }

    /**
     * @param class-string                 $class
     * @param null|array<array-key, mixed> $given
     */
    private function constructor(string $class, ?array $given): Recipe
    {
        $reflection = new ReflectionClass($class);

        if (!$reflection->isInstantiable() || $reflection->isInternal() || $reflection->isEnum()) {
            return new Recipe($class, problems: [match (true) {
                $class === ContainerInterface::class => 'A service does not take the container: name what it needs in its constructor.',
                $reflection->isInterface(), $reflection->isAbstract() && !$reflection->isEnum() => 'It cannot be built: say which class stands for it.',
                default => 'It is not built by the container: give an object of it, or a closure which makes one.',
            }]);
        }

        try {
            [$data, $problems] = $this->fill($class, $given ?? [], '');
        } catch (LogicException $exception) {
            return new Recipe($class, problems: [$exception->getMessage()]);
        }

        return new Recipe($class, data: $data, problems: $problems);
    }

    /**
     * Adds the services to the data where the data say nothing.
     *
     * @param class-string            $class
     * @param array<array-key, mixed> $data
     * @param string                  $path  of the data inside those given for the service: "connection."
     *
     * @return array{array<array-key, mixed>, list<string>}
     */
    private function fill(string $class, array $data, string $path): array
    {
        $problems = [];
        $unknown = $data;

        foreach (Assert::parameters($class) as $parameter) {
            $key = $parameter->key;
            $service = self::service($parameter);
            unset($unknown[$key]);

            if (!\array_key_exists($key, $data)) {
                if ($service !== null && ($this->isGiven($service) || ($parameter->required && !$parameter->nullable && !self::isValue($service)))) {
                    $data[$key] = new Instance($service);
                } elseif ($parameter->required && $parameter->nullable && $parameter->classes !== [] && !self::isValue($service)) { // a service it can do without; a value has to be said
                    $data[$key] = null;
                } elseif ($parameter->required && $service === null && ($parameter->classes !== [] || $parameter->intersections !== [])) {
                    $problems[] = "{$path}{$key} may be of several types: say which service it is by new Instance(...).";
                }
            } elseif (\is_array($data[$key]) && $service !== null && !Name::isClass($service)) {
                $problems[] = "{$path}{$key} is of {$service}, but there is no such class.";
            } elseif (\is_array($data[$key]) && $service !== null && self::isBuilt($service)) {
                [$data[$key], $inside] = $this->fill($service, $data[$key], "{$path}{$key}.");
                $problems = [...$problems, ...$inside];
            }
        }

        foreach (array_keys($unknown) as $key) {
            $problems[] = "{$path}{$key} is given, but it takes nothing of this name.";
        }

        return [$data, $problems];
    }

    /** @return null|class-string the class of the parameter, when its type leaves no choice */
    private static function service(Parameter $parameter): ?string
    {
        return $parameter->union || $parameter->intersections !== [] ? null : $parameter->classes[0] ?? null;
    }

    /**
     * Whether an array given for the class is the data of its constructor: a collection takes it as its elements.
     *
     * @param class-string $class
     */
    private static function isBuilt(string $class): bool
    {
        $reflection = new ReflectionClass($class);

        return $reflection->isInstantiable() && $reflection->isUserDefined() && !self::isValue($class);
    }

    /** Whether the class is of values, not of services: nobody but the programmer can say which one is meant. */
    private static function isValue(?string $class): bool
    {
        return $class !== null && (enum_exists($class) || (class_exists(CollectionShape::class) && CollectionShape::isCollection($class)));
    }
}
