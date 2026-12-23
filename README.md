# eugene-erg/assert-container

A container on [eugene-erg/assert](https://github.com/EugeneErg/Assert). Services are built from what you give and what their constructors ask for, and the wiring of the whole application is checked without building any of it: every problem at once, each with who needs the service.

```bash
composer require eugene-erg/assert-container
```

It is a PSR-11 container for PHP 8.3+, and knows no framework.

## Services

```php
use EugeneErg\Assert\Attributes as A;
use EugeneErg\AssertContainer\Container;

final readonly class Settings
{
    public function __construct(#[A\Between(1, 100)] public int $limit, public string $table = 'books') {}
}

interface Books {}

final readonly class BooksInDatabase implements Books
{
    public function __construct(private PDO $pdo, private Settings $settings) {}
}

final readonly class ShowBooks
{
    public function __construct(private Books $books) {}
}

$container = new Container([
    Settings::class => ['limit' => 50],                          // the data of the constructor
    Books::class => BooksInDatabase::class,                      // the class that stands for an interface
    PDO::class => static fn(): PDO => new PDO('sqlite::memory:'),// what a constructor alone does not make
]);

$container->get(ShowBooks::class);
```

Nothing is said about `ShowBooks`: its constructor names all it needs. What may be given for a class:

| Given | What it is |
| --- | --- |
| an array | data of the constructor, by the names Assert takes them (`#[From]`, `#[Keys]`); the services it does not name are filled in |
| the name of a class | the class that stands for this one |
| a closure | makes the object; its parameters are services, each by its class, and its return type has to be declared |
| an object | the service itself |

Every service is one for all who need it. An array inside the data makes an object of its own, for this service only:

```php
Report::class => ['settings' => ['limit' => 10]],   // Settings of the report, not the common one
```

`new Instance(...)` names a common service inside the data, where a type cannot: in a list, or for one of several types.

```php
use EugeneErg\AssertContainer\Instance;

Pipeline::class => ['steps' => [new Instance(Resize::class), new Instance(Sign::class)]],
```

A parameter that may do without a service (`?Clock $clock`, `Clock $clock = new SystemClock()`) gets one only when it is given to the container.

## The check

```php
$inspection = (new Container([Settings::class => ['limit' => 50, 'tabel' => 'b']]))->inspect(ShowBooks::class);

foreach ($inspection->problems as $problem) {
    echo $problem->text(), PHP_EOL;
}
```

```
Books: It cannot be built: say which class stands for it. (needed by ShowBooks, as books)
Settings: tabel is given, but it takes nothing of this name.
```

In brackets is who needs the class, and the key of its data the class is for.

`inspect()` goes over the classes you name and everything given. It makes no object and calls no closure, so it needs no database and may run in CI. It finds:

- an interface no class stands for, a class that does not implement it, a class that does not exist;
- data that do not pass the types and the attributes of the class: `limit must be greater than or equal to 1 and less than or equal to 100`;
- a name in the data the constructor does not take;
- services that need each other in a circle: `It needs itself: First → Second → First.`;
- a closure that does not say what it returns, or takes what is not a service.

The values of a class are checked once the names in its data are right and the classes it needs are there.

A value has to be given even when it may be null: a forgotten `?string $dsn` is a problem, `dsn must exist`. Only a service that may be null, `?Clock $clock`, is null when it is not given.

`$inspection->unchecked` tells what only the objects can: `#[A\Count(min: 1)]` about a collection a closure makes, or the attributes of a class a closure makes. They are checked when the service that takes it is built.

`$inspection->needs` tells who takes what: every class that was met, with the services it takes itself. With it an application checks rules of its own, such as which part may take what from another.

A public property a constructor leaves with no value is seen only when the constructor is called: `get()` throws a `LogicException` that names it.

`get()` throws `WiringException` with the same list, not only with the problem met first, and `NotFoundException` for what `has()` tells there is none. An exception of a constructor or a closure passes through as it is, one of Assert too.

## What it does not do

- It is not passed to services. A class that asks for `ContainerInterface` is a problem: let it name what it needs.
- It has no new object for each `get()`: give a service that makes them.
- It does not guess which of two classes stands for an interface, nor find classes by scanning folders.

## Speed

The classes are read by reflection once in a process. 300 services in ten layers, three dependencies each, are built in about 30 ms, and in about 15 ms by another container in the same process.

Keep the dependencies of a service private, as they usually are. Assert checks the public properties of an object it is given, with all that is behind them, so with public dependencies the same 300 services take about 800 ms.

## Development

```bash
composer check   # code style, PHPStan at the highest level, tests, mutation tests
```
