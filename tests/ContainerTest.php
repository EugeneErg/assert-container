<?php

declare(strict_types=1);

namespace EugeneErg\AssertContainer\Tests;

use ArrayObject;
use Closure;
use Countable;
use DateTimeImmutable;
use DomainException;
use EugeneErg\Assert\Assert;
use EugeneErg\Assert\Attributes as A;
use EugeneErg\Assert\ValidationException;
use EugeneErg\AssertContainer\Container;
use EugeneErg\AssertContainer\Instance;
use EugeneErg\AssertContainer\NotFoundException;
use EugeneErg\AssertContainer\Problem;
use EugeneErg\AssertContainer\WiringException;
use EugeneErg\Collections\StringList;
use IteratorAggregate;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use stdClass;
use Throwable;
use Traversable;
use App\Nope;

/**
 * @internal
 */
#[CoversNamespace('EugeneErg\AssertContainer')]
final class ContainerTest extends TestCase
{
    public function testBuildsWhatConstructorsAskFor(): void
    {
        $container = new Container([Settings::class => ['limit' => 5]]);
        $service = $container->get(Service::class);

        self::assertSame(5, $service->books->settings->limit);
        self::assertSame('books', $service->books->settings->table);
        self::assertSame($service, $container->get(Service::class));
        self::assertSame($service->books, $container->get(Books::class));
        self::assertSame($service->settings, $service->books->settings, 'one for all who need it');
        self::assertSame([], $container->inspect(Service::class)->problems);
    }

    public function testAnotherClassStandsForAnInterface(): void
    {
        $container = new Container([Shelf::class => Named::class, Named::class => Books::class, Settings::class => ['limit' => 5]]);

        self::assertSame($container->get(Books::class), $container->get(Shelf::class));
        self::assertSame($container->get(Books::class), $container->get(Reader::class)->shelf);
        self::assertSame([], $container->inspect(Reader::class)->problems);
    }

    public function testAnObjectIsGivenAsItIs(): void
    {
        $settings = new Settings(7);
        $clock = new DateTimeImmutable();
        $container = new Container([Settings::class => $settings, DateTimeImmutable::class => $clock]);

        self::assertSame($settings, $container->get(Books::class)->settings);
        self::assertSame($clock, $container->get(Dated::class)->since);
        self::assertSame([], $container->inspect(Books::class, Dated::class)->problems);
    }

    public function testAClosureMakesWhatAConstructorCannot(): void
    {
        $times = new ArrayObject();
        $container = new Container([
            Settings::class => ['limit' => 5],
            ArrayObject::class => static function (Settings $settings, ?Shelf $shelf = null, int $more = 1) use ($times): ArrayObject {
                $times->append(1);

                return new ArrayObject([$settings->limit, $shelf, $more]);
            },
            Shelf::class => static fn(Books $books): Books => $books,
            Closure::class => static fn(): int => 5,
        ]);

        self::assertSame([], $container->inspect()->problems);
        self::assertCount(0, $times);
        self::assertSame([5, $container->get(Books::class), 1], $container->get(ArrayObject::class)->getArrayCopy());
        self::assertSame($container->get(ArrayObject::class), $container->get(ArrayObject::class));
        self::assertCount(1, $times);
        self::assertSame(5, ($container->get(Closure::class))());
    }

    public function testAClosureTakesOnlyWhatIsGivenForWhatItMayDoWithout(): void
    {
        $container = new Container([stdClass::class => static fn(?Shelf $shelf = null): stdClass => (object) ['shelf' => $shelf]]);

        self::assertSame([], $container->inspect()->problems);
        self::assertNull($container->get(stdClass::class)->shelf);
    }

    public function testDataInsideDataMakeAnObjectOfItsOwn(): void
    {
        $container = new Container([Settings::class => ['limit' => 5], Service::class => ['books' => ['settings' => ['limit' => 6]]]]);
        $service = $container->get(Service::class);

        self::assertSame([5, 6], [$service->settings->limit, $service->books->settings->limit]);
        self::assertNotSame($service->books, $container->get(Books::class));
        self::assertSame([], $container->inspect()->problems);
        self::assertSame($container->get(Settings::class), (new Container([Settings::class => $container->get(Settings::class), Service::class => ['books' => []]]))->get(Service::class)->books->settings, 'what is not said there is still a common service');
    }

    public function testInstancesInTheData(): void
    {
        $container = new Container([
            Settings::class => ['limit' => 5],
            Pipeline::class => ['shelves' => [new Instance(Books::class), 'other' => ['deep' => new Instance(Rare::class)]], 'either' => new Instance(Rare::class)],
        ]);
        $pipeline = $container->get(Pipeline::class);

        self::assertSame([$container->get(Books::class), 'other' => ['deep' => $container->get(Rare::class)]], $pipeline->shelves);
        self::assertSame($container->get(Rare::class), $pipeline->either);
        self::assertSame([], $container->inspect()->problems);
    }

    public function testWhatIsNotRequiredIsTakenOnlyWhenItIsGiven(): void
    {
        $service = (new Container())->get(Optional::class);
        self::assertNull($service->shelf);
        self::assertNull($service->settings);
        self::assertSame(1, $service->rare->number);
        self::assertSame([], (new Container())->inspect(Optional::class)->problems);

        $container = new Container([Shelf::class => Rare::class, Rare::class => ['number' => 2], Settings::class => ['limit' => 5]]);
        $service = $container->get(Optional::class);
        self::assertSame($container->get(Rare::class), $service->shelf);
        self::assertSame($container->get(Rare::class), $service->rare);
        self::assertSame($container->get(Settings::class), $service->settings);
    }

    public function testNamesOfTheData(): void
    {
        $container = new Container([Settings::class => ['limit' => 5], Mapped::class => ['LIMIT' => 3]]);
        $mapped = $container->get(Mapped::class);

        self::assertSame(3, $mapped->limit);
        self::assertSame($container->get(Books::class), $mapped->books);
        self::assertSame([], $container->inspect()->problems);
    }

    public function testAServiceWithNamesOfItsOwnIsTakenByAnother(): void
    {
        $container = new Container([Settings::class => ['limit' => 5], Mapped::class => ['LIMIT' => 3]]);

        self::assertSame([], $container->inspect(MappedHolder::class)->problems);
        self::assertSame($container->get(Mapped::class), $container->get(MappedHolder::class)->mapped);
        self::assertSame([], (new Container([Mapped::class => $container->get(Mapped::class)]))->inspect(MappedHolder::class)->problems);
    }

    public function testAPropertyTheConstructorSetsByItselfIsNotAskedFor(): void
    {
        $container = new Container([Counter::class => ['start' => 2]]);

        self::assertSame([], $container->inspect()->problems);
        self::assertSame(3, $container->get(Counter::class)->next);
    }

    public function testAPropertyLeftWithNoValue(): void
    {
        $container = new Container();
        self::assertStringContainsString(Bare::class . '::$next gets no value', self::texts($container->inspect(Bare::class)->problems)[0] ?? '');
        self::assertSame([], $container->inspect(Forgetful::class)->problems, 'what a constructor sets is seen only when it is called');
        $failure = null;

        try {
            $container->get(Forgetful::class);
        } catch (LogicException $exception) {
            $failure = $exception;
        }

        self::assertNotNull($failure);
        self::assertSame(LogicException::class, $failure::class, 'it is of the class, not of the wiring');
        self::assertStringContainsString('$next', $failure->getMessage());
    }

    public function testACollectionTakesAnArrayAsItsElements(): void
    {
        $container = new Container([Holder::class => ['bag' => ['items' => [1]], 'names' => ['a', 'b']]]);

        self::assertSame([], $container->inspect()->problems);
        self::assertSame(['a', 'b'], $container->get(Holder::class)->names->toArray());
        self::assertCount(1, $container->get(Holder::class)->bag);
    }

    public function testAnInstanceIsTakenForWhatIsMade(): void
    {
        $both = [Both::class => ['both' => new Instance(Countable::class)]]; // Countable alone is not enough for it
        $bag = new Bag([]);

        self::assertSame([], (new Container([...$both, Countable::class => Bag::class, Bag::class => ['items' => []]]))->inspect()->problems);
        self::assertSame([], (new Container([...$both, Countable::class => static fn(): Bag => $bag]))->inspect()->problems);
        self::assertSame([], (new Container([...$both, Countable::class => $bag]))->inspect()->problems);
        self::assertSame($bag, (new Container([...$both, Countable::class => $bag]))->get(Both::class)->both);
    }

    public function testInstancesDeepInTheDataOfAService(): void
    {
        $container = new Container([Settings::class => ['limit' => 5], Service::class => ['books' => ['settings' => new Instance(Settings::class)]]]);

        self::assertSame([], $container->inspect()->problems);
        self::assertSame($container->get(Settings::class), $container->get(Service::class)->books->settings);
    }

    public function testAnArrayForWhatIsNotBuilt(): void
    {
        $given = [Dated::class => ['since' => ['x' => 1]], Reader::class => ['shelf' => ['x' => 1]]];

        self::assertSame([
            Dated::class . ': since must be of type string, array given',
            Reader::class . ': shelf must be of type ' . Shelf::class . ', array given',
        ], self::texts((new Container($given))->inspect()->problems));
    }

    /**
     * @param list<string>                                               $expected
     * @param array<class-string, array<array-key, mixed>|object|string> $given
     * @param class-string                                               $class
     */
    #[DataProvider('provideProblemCases')]
    public function testProblem(array $expected, array $given, string $class = Service::class): void
    {
        $container = new Container($given);
        $texts = array_map(static fn(string $text): string => str_replace(__NAMESPACE__ . '\\', '', $text), self::texts($container->inspect($class)->problems));
        self::assertSame($expected, $texts);

        try {
            $container->get($class);
        } catch (NotFoundException|WiringException $exception) {
            self::assertSame(implode(PHP_EOL, $expected), str_replace(__NAMESPACE__ . '\\', '', $exception->getMessage()));

            return;
        }

        self::fail('It was built.');
    }

    /** @return iterable<string, array{0: list<string>, 1: array<string, array<array-key, mixed>|object|string>, 2?: class-string}> */
    public static function provideProblemCases(): iterable
    {
        $needed = ' (needed by Service → Books, as settings)';
        $limit = ['limit' => 5];

        yield 'nothing said' => [["Settings: limit must exist{$needed}"], []];

        yield 'wrong value' => [["Settings: limit must be greater than or equal to 1 and less than or equal to 100{$needed}"], [Settings::class => ['limit' => 500]]];

        yield 'several' => [['Service: extra is given, but it takes nothing of this name.', "Settings: limit must exist{$needed}"], [Service::class => ['extra' => 1]]];

        yield 'name inside' => [['Service: books.settings.x is given, but it takes nothing of this name.', 'Service: books.titel is given, but it takes nothing of this name.'], [Settings::class => $limit, Service::class => ['books' => ['titel' => 1, 'settings' => ['x' => 1, 'limit' => 1]]]]];

        yield 'wrong value inside' => [['Service: books.settings.limit must be of type int, string given'], [Settings::class => $limit, Service::class => ['books' => ['settings' => ['limit' => 'a']]]]];

        yield 'interface' => [['Shelf: It cannot be built: say which class stands for it. (needed by Reader, as shelf)'], [], Reader::class];

        yield 'abstract class' => [['Half: It cannot be built: say which class stands for it.'], [], Half::class];

        yield 'class of PHP' => [['DateTimeImmutable: It is not built by the container: give an object of it, or a closure which makes one. (needed by Dated, as since)'], [], Dated::class];

        yield 'enum' => [['Color: It is not built by the container: give an object of it, or a closure which makes one.'], [], Color::class];

        yield 'private constructor' => [['Closed: It is not built by the container: give an object of it, or a closure which makes one.'], [], Closed::class];

        yield 'the container' => [['Psr\Container\ContainerInterface: A service does not take the container: name what it needs in its constructor. (needed by Greedy, as container)'], [], Greedy::class];

        yield 'any number' => [['Many: Many::__construct() takes ...$shelves: no key of the data stands for the rest of the arguments.'], [], Many::class];

        yield 'several types' => [['Pipeline: either may be of several types: say which service it is by new Instance(...).'], [Pipeline::class => ['shelves' => []]], Pipeline::class];

        yield 'types together' => [['Both: both may be of several types: say which service it is by new Instance(...).'], [], Both::class];

        yield 'types together, wrong' => [['Both: both must be of type Countable, Rare given', 'Both: both must be of type Traversable, Rare given'], [Both::class => ['both' => new Instance(Rare::class)]], Both::class];

        yield 'object of another class' => [["Settings: Rare is given for it, which is no Settings.{$needed}"], [Settings::class => new Rare()]];

        yield 'another class which is not it' => [['Shelf: Settings is given for it, which is no Shelf. (needed by Reader, as shelf)'], [Shelf::class => Settings::class, Settings::class => $limit], Reader::class];

        yield 'no such class' => [['Shelf: App\Nothing is given for it, but there is no such class. (needed by Reader, as shelf)'], [Shelf::class => 'App\Nothing'], Reader::class];

        yield 'names of the data' => [
            ['Token: value must exist (needed by Mail, as MAIL_TOKEN, MAIL_KEY)'],
            [Mail::class => ['MAIL_HOST' => 'localhost']],
            Mail::class,
        ];

        yield 'parameter of a closure' => [
            ['Token: value must exist (needed by stdClass, as secret)'],
            [stdClass::class => static fn(Token $secret): stdClass => (object) [$secret]],
            stdClass::class,
        ];

        yield 'every instance' => [
            [
                'Half: It cannot be built: say which class stands for it. (needed by Pipeline, as shelves.0)',
                'Named: It cannot be built: say which class stands for it. (needed by Pipeline, as shelves.1.0)',
                'Settings: limit must exist (needed by Pipeline, as either)',
            ],
            [Pipeline::class => ['shelves' => [new Instance(Half::class), [new Instance(Named::class)]], 'either' => new Instance(Settings::class)]],
            Pipeline::class,
        ];

        yield 'names inside two' => [
            ['Twice: first.x is given, but it takes nothing of this name.', 'Twice: second.y is given, but it takes nothing of this name.'],
            [Twice::class => ['first' => ['x' => 1], 'second' => ['y' => 1]]],
            Twice::class,
        ];

        yield 'instance of no class' => [['App\Nope: There is no such class. (needed by Pipeline, as shelves.0)'], [Pipeline::class => ['shelves' => [new Instance('App\Nope')], 'either' => 'x']], Pipeline::class]; // @phpstan-ignore argument.type

        yield 'type of no class' => [['App\Nope: There is no such class. (needed by Misses, as nope)'], [], Misses::class];

        yield 'array for a type of no class' => [['Misses: nope is of App\Nope, but there is no such class.'], [Misses::class => ['nope' => []]], Misses::class];

        yield 'nullable values left out' => [['Connection: dsn must exist', 'Connection: options must exist', 'Connection: color must exist', 'Connection: names must exist'], [], Connection::class];

        yield 'values left out' => [['Painted: color must exist', 'Painted: names must exist'], [], Painted::class];

        yield 'itself' => [['Rare: It is given for itself: leave it out, a class is built without that.'], [Rare::class => Rare::class], Rare::class];

        yield 'circle' => [['First: It needs itself: First → Second → First. (needed by Outer)'], [], Outer::class];

        yield 'circle of names' => [['Shelf: It needs itself: Shelf → Named → Shelf. (needed by Reader)'], [Shelf::class => Named::class, Named::class => static fn(Shelf $shelf): Named => throw new DomainException()], Reader::class];

        yield 'closure without a type' => [['stdClass: The closure given for it must declare that it returns stdClass.'], [stdClass::class => static fn() => new stdClass()], stdClass::class];

        yield 'closure of another type' => [['Rare: The closure given for it must declare that it returns Rare.'], [Rare::class => static fn(): stdClass => new stdClass()], Rare::class];

        yield 'closure which may give nothing' => [['Rare: The closure given for it must declare that it returns Rare.'], [Rare::class => static fn(): ?Rare => null], Rare::class];

        yield 'closure which takes a number' => [['Rare: The closure given for it takes $number: it may take only services, each by its class.'], [Rare::class => static fn(int $number): Rare => new Rare($number)], Rare::class];

        yield 'closure which takes one of two' => [['Rare: The closure given for it takes $any: it may take only services, each by its class.'], [Rare::class => static fn(Books|Settings $any): Rare => new Rare()], Rare::class];
    }

    public function testInspectsEverythingGiven(): void
    {
        $container = new Container([Rare::class => ['number' => 'a'], 'App\Nothing' => [], Settings::class => []]); // @phpstan-ignore argument.type (it is what is checked)
        $problems = $container->inspect(Rare::class, 'App\Missing')->problems; // @phpstan-ignore argument.type

        self::assertSame([Rare::class, 'App\Missing', 'App\Nothing', Settings::class], array_column($problems, 'class'));
        self::assertSame('App\Missing: There is no such class.', self::texts($problems)[1] ?? null);
    }

    public function testWhatOnlyObjectsTell(): void
    {
        $given = [Counted::class => ['bag' => new Instance(Bag::class)], Bag::class => static fn(): Bag => new Bag([])];
        $inspection = (new Container($given))->inspect();
        self::assertSame([], $inspection->problems);
        self::assertSame([Counted::class . ': bag: greaterThanOrEqual is checked when it is built.'], self::texts($inspection->unchecked));

        try {
            (new Container([...$given, Around::class => []]))->get(Around::class);
            self::fail('It was built.');
        } catch (WiringException $exception) {
            self::assertSame([Counted::class . ': count of bag must be greater than or equal to 1 (needed by ' . Around::class . ')'], self::texts($exception->problems));
            self::assertSame([Around::class], $exception->problems[0]->chain ?? null);
            self::assertNotNull($exception->getPrevious());
        }
    }

    public function testWhoTakesWhat(): void
    {
        $container = new Container([
            Settings::class => ['limit' => 5],
            Shelf::class => Books::class,
            stdClass::class => static fn(Reader $reader, Reader $again, Settings $settings): stdClass => (object) [$reader, $settings, $again],
        ]);

        self::assertSame([
            Service::class => [Books::class, Settings::class],
            Books::class => [Settings::class],
            Settings::class => [],
            Shelf::class => [Books::class],
            stdClass::class => [Reader::class, Settings::class],
            Reader::class => [Shelf::class],
        ], $container->inspect(Service::class)->needs);
    }

    public function testTheRulesOfAServiceAreNotLeftUnchecked(): void
    {
        self::assertSame([], (new Container([Settings::class => ['limit' => 5]]))->inspect(Service::class)->unchecked);
    }

    public function testAFailureOfAServiceIsItsOwn(): void
    {
        $times = new ArrayObject();
        $container = new Container([Rare::class => static function () use ($times): Rare {
            $times->append(1);

            return \count($times) === 1 ? throw new DomainException('no connection') : new Rare();
        }]);

        $failure = null;

        try {
            $container->get(Rare::class);
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        self::assertInstanceOf(DomainException::class, $failure);

        self::assertSame(1, $container->get(Rare::class)->number, 'it is not left half built');
    }

    public function testHas(): void
    {
        $container = new Container([Shelf::class => Rare::class, Half::class => 'App\Nothing']);

        self::assertTrue($container->has(Shelf::class));
        self::assertTrue($container->has(Half::class));
        self::assertTrue($container->has(Rare::class));
        self::assertFalse($container->has(Named::class));
        self::assertFalse($container->has('App\Nothing'));
    }

    /** @param class-string $class */
    #[DataProvider('provideWhatItHasNotIsNotFoundCases')]
    public function testWhatItHasNotIsNotFound(string $class): void
    {
        $container = new Container();
        self::assertFalse($container->has($class));

        $this->expectException(NotFoundExceptionInterface::class);
        $container->get($class);
    }

    /** @return iterable<array{class-string}> */
    public static function provideWhatItHasNotIsNotFoundCases(): iterable
    {
        yield [Shelf::class];

        yield [Half::class];

        yield [Color::class];

        yield [DateTimeImmutable::class];

        yield [Closed::class];
    }

    public function testWhatAServiceNeedsAndIsNotThereIsNoNotFound(): void
    {
        self::assertTrue((new Container())->has(Reader::class));
        $this->expectException(WiringException::class);
        (new Container())->get(Reader::class);
    }

    /** @param array<class-string, array<array-key, mixed>|object|string> $given */
    #[DataProvider('provideAnExceptionOfAssertInAServiceIsItsOwnCases')]
    public function testAnExceptionOfAssertInAServiceIsItsOwn(array $given): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('1 must be greater than 5');
        (new Container($given))->get(Service::class);
    }

    /** @return iterable<string, array{array<class-string, array<array-key, mixed>|object|string>}> */
    public static function provideAnExceptionOfAssertInAServiceIsItsOwnCases(): iterable
    {
        yield 'closure' => [[Service::class => static function (): Service {
            self::refuse();

            return new Service(new Books(new Settings(1)), new Settings(1));
        }]];

        yield 'closure of what it needs' => [[Settings::class => static function (): Settings {
            self::refuse();

            return new Settings(1);
        }]];

        yield 'constructor' => [[Settings::class => ['limit' => 1], Service::class => static fn(Strict $strict): Service => new Service($strict->books, $strict->books->settings), Strict::class => ['number' => 1]]];

        yield 'constructor of an object inside' => [[Settings::class => ['limit' => 1], Service::class => static fn(Outside $around): Service => new Service($around->strict->books, $around->strict->books->settings), Outside::class => ['strict' => ['number' => 1]]]];
    }

    public function testACircleOfClosuresWhichAskTheContainer(): void
    {
        /** @var ArrayObject<int, Container> $box */
        $box = new ArrayObject();
        $box[] = $container = new Container([
            Rare::class => static fn(): Rare => new Rare($box[0]?->get(Books::class)->settings->limit ?? 1),
            Books::class => static fn(): Books => new Books(new Settings($box[0]?->get(Rare::class)->number ?? 1)),
        ]);

        $this->expectException(WiringException::class);
        $this->expectExceptionMessage(Rare::class . ': It needs itself: ' . Rare::class . ' → ' . Books::class . ' → ' . Rare::class . '.');
        $container->get(Rare::class);
    }

    public function testACircleBehindAClosureIsToldOnce(): void
    {
        /** @var ArrayObject<int, Container> $box */
        $box = new ArrayObject();
        $box[] = $container = new Container([
            stdClass::class => static fn(): stdClass => (object) [$box[0]?->get(Reader::class)],
            Shelf::class => static fn(): Shelf => $box[0]?->get(Reader::class)->shelf ?? new Rare(),
        ]);

        try {
            $container->get(stdClass::class);
            self::fail('It was built.');
        } catch (WiringException $exception) {
            self::assertSame([Reader::class . ': It needs itself: ' . Reader::class . ' → ' . Shelf::class . ' → ' . Reader::class . '. (needed by stdClass)'], self::texts($exception->problems));
        }
    }

    /** @param class-string $asked */
    #[DataProvider('provideWhatAClosureAsksTheContainerForIsToldCases')]
    public function testWhatAClosureAsksTheContainerForIsTold(string $asked, string $expected): void
    {
        /** @var ArrayObject<int, Container> $box */
        $box = new ArrayObject();
        $box[] = $container = new Container([stdClass::class => static fn(): stdClass => (object) [$box[0]?->get($asked)]]);

        try {
            $container->get(stdClass::class);
        } catch (NotFoundException|WiringException $exception) {
            self::assertSame(stdClass::class, $exception->problems[0]->chain[0] ?? null);
            self::assertSame($expected, str_replace(__NAMESPACE__ . '\\', '', $exception->getMessage()));

            return;
        }

        self::fail('It was built.');
    }

    /** @return iterable<array{class-string, string}> */
    public static function provideWhatAClosureAsksTheContainerForIsToldCases(): iterable
    {
        yield [Books::class, 'Settings: limit must exist (needed by stdClass → Books)'];

        yield [Reader::class, 'Shelf: It cannot be built: say which class stands for it. (needed by stdClass → Reader)'];

        yield [Shelf::class, 'Shelf: It cannot be built: say which class stands for it. (needed by stdClass)'];
    }

    public function testWhatAClosureMakesIsNotChecked(): void
    {
        $container = new Container([Settings::class => static fn(): Settings => new Settings(500)]);
        $inspection = $container->inspect(Service::class);

        self::assertSame([], $inspection->problems);
        self::assertSame([
            Books::class . ': settings: a closure makes it, so its attributes are checked when it is built. (needed by ' . Service::class . ', as books)',
            Service::class . ': settings: a closure makes it, so its attributes are checked when it is built.',
        ], self::texts($inspection->unchecked));

        $this->expectException(WiringException::class);
        $this->expectExceptionMessage('settings.limit must be');
        $container->get(Service::class);
    }

    public function testANameInAnyCase(): void
    {
        $lower = strtolower(Settings::class);
        $container = new Container([$lower => ['limit' => 5], Shelf::class => '\\' . strtoupper(Books::class), Pipeline::class => ['shelves' => [new Instance('\\' . $lower)], 'either' => 'x']]);
        $settings = $container->get(Settings::class);

        self::assertSame($settings, $container->get($lower));
        self::assertSame($settings, $container->get('\\' . Settings::class));
        self::assertSame([$settings], $container->get(Pipeline::class)->shelves);
        self::assertSame($container->get(Books::class), $container->get(Shelf::class));
        self::assertTrue($container->has('\\' . $lower));
        self::assertSame([], $container->inspect()->problems);
        self::assertSame([], $container->inspect('\\' . $lower)->problems);
    }

    public function testANameGivenTwiceOrByAnAlias(): void
    {
        class_alias(Rare::class, 'EugeneErg\AssertContainer\Tests\Seldom');
        $container = new Container([Settings::class => ['limit' => 5], '\\' . Settings::class => ['limit' => 6], 'EugeneErg\AssertContainer\Tests\Seldom' => ['number' => 2]]); // @phpstan-ignore argument.type

        self::assertSame([
            Settings::class . ': It is given twice, the second time as \\' . Settings::class . '.',
            Rare::class . ': It is given as EugeneErg\AssertContainer\Tests\Seldom, which is an alias: give it by its own name.',
        ], self::texts($container->inspect()->problems));
    }

    public function testNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('App\Nothing: There is no such class.');
        (new Container())->get('App\Nothing');
    }

    private static function refuse(int $number = 1): void
    {
        Assert::greaterThan($number, 5)->assert(); // @phpstan-ignore missingType.checkedException
    }

    /**
     * @param list<Problem> $problems
     *
     * @return list<string>
     */
    private static function texts(array $problems): array
    {
        return array_map(static fn(Problem $problem): string => $problem->text(), $problems);
    }
}

final readonly class Twice
{
    public function __construct(public Rare $first, public Rare $second) {}
}
final readonly class Misses
{
    public function __construct(
        public Nope $nope, // @phpstan-ignore class.notFound, class.notFound
    ) {}
}
final readonly class Connection
{
    public function __construct(public ?string $dsn, public mixed $options, public ?Color $color, public ?StringList $names, public ?Shelf $shelf) {}
}
final readonly class Painted
{
    public function __construct(public Color $color, public StringList $names) {}
}
final readonly class Strict
{
    public function __construct(public Books $books, int $number)
    {
        Assert::greaterThan($number, 5)->assert(); // @phpstan-ignore missingType.checkedException
    }
}
final readonly class Outside
{
    public function __construct(public Strict $strict) {}
}
final readonly class Token
{
    public function __construct(private string $value) {}

    public function reveal(): string
    {
        return $this->value;
    }
}
final readonly class Mail
{
    public function __construct(#[A\From('MAIL_HOST')] public string $host, #[A\From('MAIL_TOKEN')] public Token $token, #[A\From('MAIL_KEY')] public Token $key) {}
}
interface Shelf {}
interface Named extends Shelf {}
final readonly class Settings
{
    public function __construct(#[A\Between(1, 100)] public int $limit, public string $table = 'books') {}
}
final readonly class Books implements Named
{
    public function __construct(public Settings $settings) {}
}
final readonly class Service
{
    public function __construct(public Books $books, public Settings $settings) {}
}
final readonly class Reader
{
    public function __construct(public Shelf $shelf) {}
}
final readonly class Rare implements Shelf
{
    public function __construct(public int $number = 1) {}
}
final readonly class Optional
{
    public function __construct(public ?Settings $settings, public ?Shelf $shelf = null, public Rare $rare = new Rare()) {}
}
final class Counter
{
    public int $next;

    public function __construct(int $start)
    {
        $this->next = $start + 1;
    }
}
final class Bare
{
    public int $next; // @phpstan-ignore property.uninitialized
}
final class Forgetful
{
    public int $next; // @phpstan-ignore property.uninitialized

    public function __construct(public readonly int $start = 1) {}
}
final readonly class MappedHolder
{
    public function __construct(public Mapped $mapped) {}
}
final readonly class Mapped
{
    public function __construct(#[A\From('LIMIT')] public int $limit, public Books $books) {}
}
final readonly class Pipeline
{
    /** @param array<array-key, mixed> $shelves */
    public function __construct(public array $shelves, public Rare|Settings|string $either) {}
}
final readonly class Both
{
    /** @param Countable&Traversable<mixed, mixed> $both */
    public function __construct(public Countable&Traversable $both) {}
}

/** @implements IteratorAggregate<int, int> */
final readonly class Bag implements Countable, IteratorAggregate
{
    /** @param list<int> $items */
    public function __construct(private array $items) {}

    #[Override]
    public function count(): int
    {
        return \count($this->items);
    }

    #[Override]
    public function getIterator(): Traversable
    {
        yield from $this->items;
    }
}
final readonly class Holder
{
    public function __construct(public Bag $bag, public StringList $names) {}
}
final readonly class Counted
{
    public function __construct(#[A\Count(min: 1)] public Bag $bag) {}
}
final readonly class Around
{
    public function __construct(public Counted $counted) {}
}
final readonly class Dated
{
    public function __construct(public DateTimeImmutable $since) {}
}
final readonly class Greedy
{
    public function __construct(public ContainerInterface $container) {}
}
final readonly class Many
{
    /** @var array<array-key, Shelf> */
    public array $shelves;

    public function __construct(Shelf ...$shelves)
    {
        $this->shelves = $shelves;
    }
}
final readonly class Outer
{
    public function __construct(public First $first) {}
}
final readonly class First
{
    public function __construct(public Second $second) {}
}
final readonly class Second
{
    public function __construct(public First $first) {}
}
abstract class Half {}
enum Color
{
    case Red;
}
final class Closed
{
    private function __construct() {}

    public static function open(): self
    {
        return new self();
    }
}
