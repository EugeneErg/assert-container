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
    /** @param array<class-string, array<array-key, mixed>|object|string> $given */
    public function __construct(private array $given) {}

    public function isGiven(string $class): bool
    {
        return isset($this->given[$class]);
    }

    /**
     * @param class-string $class
     */
    public function of(string $class): Recipe
    {
        $given = $this->given[$class] ?? null;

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
            !class_exists($other) && !interface_exists($other) => new Recipe($class, problems: ["{$other} is given for it, but there is no such class."]),
            $other === $class => new Recipe($class, problems: ['It is given for itself: leave it out, a class is built without that.']),
            !is_a($other, $class, true) => new Recipe($class, problems: ["{$other} is given for it, which is no {$class}."]),
            default => new Recipe($class, other: $other),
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

        return (class_exists($name) || interface_exists($name)) && (!$parameter->isOptional() || $this->isGiven($name)) ? $name : null;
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
                if ($service !== null && ($this->isGiven($service) || ($parameter->required && !$parameter->nullable))) {
                    $data[$key] = new Instance($service);
                } elseif ($parameter->required && $parameter->nullable) {
                    $data[$key] = null;
                } elseif ($parameter->required && ($parameter->classes !== [] || $parameter->intersections !== [])) {
                    $problems[] = "{$path}{$key} may be of several types: say which service it is by new Instance(...).";
                }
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

        return $reflection->isInstantiable() && $reflection->isUserDefined() && !(class_exists(CollectionShape::class) && CollectionShape::isCollection($class));
    }
}
