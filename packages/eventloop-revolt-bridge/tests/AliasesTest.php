<?php

declare(strict_types=1);

namespace Kinetis\EventLoopRevoltBridge\Tests;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class AliasesTest extends TestCase
{
    public function testEveryExtensionClassHasTheSameClassUnderItsRevoltName(): void
    {
        // Once the aliases exist, getClassNames() also lists them, under
        // their lowercased alias names (revolt\eventloop\...).
        $classes = \array_filter(
            (new \ReflectionExtension('kinetis_eventloop'))->getClassNames(),
            static fn (string $class): bool => \str_starts_with($class, 'Kinetis\\'),
        );
        self::assertNotEmpty($classes);

        foreach ($classes as $class) {
            $alias = 'Revolt\\' . \substr($class, \strlen('Kinetis\\'));

            self::assertTrue(
                \class_exists($alias, false) || \interface_exists($alias, false) || \enum_exists($alias, false),
                "$alias is declared",
            );
            self::assertSame($class, (new \ReflectionClass($alias))->getName(), "$alias is an alias of $class");
        }
    }

    public function testTheRevoltApiIsAliased(): void
    {
        foreach ([
            \Revolt\EventLoop::class,
            \Revolt\EventLoop\CallbackType::class,
            \Revolt\EventLoop\Driver::class,
            \Revolt\EventLoop\DriverFactory::class,
            \Revolt\EventLoop\FiberLocal::class,
            \Revolt\EventLoop\InvalidCallbackError::class,
            \Revolt\EventLoop\Suspension::class,
            \Revolt\EventLoop\UncaughtThrowable::class,
            \Revolt\EventLoop\UnsupportedFeatureException::class,
            \Revolt\EventLoop\Driver\StreamSelectDriver::class,
            \Revolt\EventLoop\Driver\TracingDriver::class,
        ] as $alias) {
            $class = 'Kinetis\\' . \substr($alias, \strlen('Revolt\\'));

            self::assertSame($class, (new \ReflectionClass($alias))->getName());
            self::assertTrue((new \ReflectionClass($alias))->isInternal(), "$alias comes from the extension");
        }
    }

    /**
     * PHP does not autoload for type checks, so this only passes if the
     * aliases exist before any Revolt\ name has been requested.
     */
    #[RunInSeparateProcess]
    public function testARevoltTypeDeclarationAcceptsTheKinetisDriverBeforeAnyRevoltNameIsUsed(): void
    {
        $accept = static fn (\Revolt\EventLoop\Driver $driver): \Revolt\EventLoop\Driver => $driver;

        $driver = \Kinetis\EventLoop::getDriver();

        self::assertSame($driver, $accept($driver));
    }

    public function testInstanceofSeesOneClass(): void
    {
        $driver = \Revolt\EventLoop::getDriver();

        self::assertInstanceOf(\Revolt\EventLoop\Driver::class, $driver);
        self::assertInstanceOf(\Kinetis\EventLoop\Driver::class, $driver);
        self::assertSame(\Kinetis\EventLoop::getDriver(), $driver);
    }

    public function testCatchingARevoltExceptionCatchesTheKinetisOne(): void
    {
        try {
            \Kinetis\EventLoop::enable('no-such-callback');
            self::fail('enable() accepted an invalid callback identifier');
        } catch (\Revolt\EventLoop\InvalidCallbackError $error) {
            self::assertInstanceOf(\Kinetis\EventLoop\InvalidCallbackError::class, $error);
        }
    }

    public function testEnumCasesAreIdentical(): void
    {
        self::assertSame(\Kinetis\EventLoop\CallbackType::Defer, \Revolt\EventLoop\CallbackType::Defer);
        self::assertSame(
            \array_map(static fn (\UnitEnum $case): string => $case->name, \Kinetis\EventLoop\CallbackType::cases()),
            \array_map(static fn (\UnitEnum $case): string => $case->name, \Revolt\EventLoop\CallbackType::cases()),
        );
    }

    public function testTheLoopRunsThroughTheRevoltNames(): void
    {
        $order = [];
        $suspension = \Revolt\EventLoop::getSuspension();

        \Revolt\EventLoop::defer(static function () use (&$order): void {
            $order[] = 'defer';
        });
        \Revolt\EventLoop::delay(0.001, static function () use (&$order, $suspension): void {
            $order[] = 'delay';
            $suspension->resume('resumed');
        });

        self::assertInstanceOf(\Kinetis\EventLoop\Suspension::class, $suspension);
        self::assertSame('resumed', $suspension->suspend());
        self::assertSame(['defer', 'delay'], $order);
    }
}
