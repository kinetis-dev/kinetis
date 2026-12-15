<?php

declare(strict_types=1);

/*
 * Makes the classes of the kinetis_eventloop extension available under the
 * Revolt\ names of revolt/event-loop, so code written against Revolt
 * (including amphp) runs on the extension unchanged.
 *
 * Composer loads this file with its autoloader ("autoload": {"files"}), and
 * every class, interface and enum of the extension is aliased at once,
 * Kinetis\X to Revolt\X. An alias is the same class, not a subclass:
 * instanceof, catch, type declarations, final classes and enum cases all see
 * one class.
 *
 * The aliases are created up front rather than by an autoloader on the
 * first Revolt\ request, because PHP does not autoload for type checks: a
 * parameter or property typed Revolt\EventLoop\Driver would reject the
 * driver Kinetis\EventLoop::getDriver() returns until something had asked
 * for Revolt\EventLoop\Driver by name.
 */

\class_alias('Kinetis\EventLoop', 'Revolt\EventLoop', false);
\class_alias('Kinetis\EventLoop\CallbackType', 'Revolt\EventLoop\CallbackType', false);
\class_alias('Kinetis\EventLoop\Driver', 'Revolt\EventLoop\Driver', false);
\class_alias('Kinetis\EventLoop\DriverFactory', 'Revolt\EventLoop\DriverFactory', false);
\class_alias('Kinetis\EventLoop\FiberLocal', 'Revolt\EventLoop\FiberLocal', false);
\class_alias('Kinetis\EventLoop\InvalidCallbackError', 'Revolt\EventLoop\InvalidCallbackError', false);
\class_alias('Kinetis\EventLoop\Suspension', 'Revolt\EventLoop\Suspension', false);
\class_alias('Kinetis\EventLoop\UncaughtThrowable', 'Revolt\EventLoop\UncaughtThrowable', false);
\class_alias('Kinetis\EventLoop\UnsupportedFeatureException', 'Revolt\EventLoop\UnsupportedFeatureException', false);
\class_alias('Kinetis\EventLoop\Driver\EvDriver', 'Revolt\EventLoop\Driver\EvDriver', false);
\class_alias('Kinetis\EventLoop\Driver\EventDriver', 'Revolt\EventLoop\Driver\EventDriver', false);
\class_alias('Kinetis\EventLoop\Driver\IoPollDriver', 'Revolt\EventLoop\Driver\IoPollDriver', false);
\class_alias('Kinetis\EventLoop\Driver\NativeDriver', 'Revolt\EventLoop\Driver\NativeDriver', false);
\class_alias('Kinetis\EventLoop\Driver\StreamSelectDriver', 'Revolt\EventLoop\Driver\StreamSelectDriver', false);
\class_alias('Kinetis\EventLoop\Driver\TracingDriver', 'Revolt\EventLoop\Driver\TracingDriver', false);
\class_alias('Kinetis\EventLoop\Driver\UvDriver', 'Revolt\EventLoop\Driver\UvDriver', false);
\class_alias('Kinetis\EventLoop\Internal\AbstractDriver', 'Revolt\EventLoop\Internal\AbstractDriver', false);
\class_alias('Kinetis\EventLoop\Internal\CallbackFiber', 'Revolt\EventLoop\Internal\CallbackFiber', false);
\class_alias('Kinetis\EventLoop\Internal\DriverSuspension', 'Revolt\EventLoop\Internal\DriverSuspension', false);
