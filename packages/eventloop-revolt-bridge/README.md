<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/eventloop-revolt-bridge</strong>
  <br>
  <strong>Runs revolt/event-loop and amphp code on the kinetis_eventloop extension</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/eventloop-revolt-bridge"><img src="https://img.shields.io/packagist/v/kinetis/eventloop-revolt-bridge?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/eventloop-revolt-bridge"><img src="https://img.shields.io/packagist/dt/kinetis/eventloop-revolt-bridge" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/eventloop-revolt-bridge"><img src="https://img.shields.io/packagist/php-v/kinetis/eventloop-revolt-bridge" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/eventloop-revolt-bridge"><img src="https://img.shields.io/packagist/l/kinetis/eventloop-revolt-bridge" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.
It does not depend on Kinetis: any application or library built on
revolt/event-loop or amphp can use it.

The [kinetis_eventloop](https://github.com/kinetis-dev/ext-eventloop)
extension implements the event loop of
[revolt/event-loop](https://github.com/revoltphp/event-loop) 1.1.0 in C,
under the `Kinetis\` namespace. This package makes it available under the
`Revolt\` names, so code written against Revolt, including
[amphp](https://amphp.org) v3, runs on the extension unchanged.

## What it does

- **Aliases every `Revolt\` class to the extension's `Kinetis\` class.**
  `Revolt\EventLoop` is `Kinetis\EventLoop`, `Revolt\EventLoop\Driver` is
  `Kinetis\EventLoop\Driver`, and so on. An alias is the same class, so
  `instanceof`, `catch`, type declarations, final classes and enum cases
  all see one class.
- **Creates the aliases when Composer's autoloader loads**, not when a
  `Revolt\` class is first used. PHP does not autoload for type checks,
  so a parameter typed `Revolt\EventLoop\Driver` would otherwise reject
  the driver `Kinetis\EventLoop::getDriver()` returns.
- **Replaces revolt/event-loop.** The package declares
  `replace: revolt/event-loop ~1.1.0`, so Composer does not install the
  userland package, and every package whose revolt/event-loop requirement
  accepts 1.1.x (such as `^1.0`) gets the extension instead.

## Installation

Install the extension first:

```sh
pie install kinetis/ext-eventloop
```

Then require the bridge:

```sh
composer require kinetis/eventloop-revolt-bridge
```

If revolt/event-loop is already installed, Composer removes it.

## Usage

Nothing to call. Once `vendor/autoload.php` is loaded, the `Revolt\`
names resolve to the extension:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

$results = await([
    async(function () { delay(0.05); return 'a'; }),
    async(function () { delay(0.05); return 'b'; }),
]);

echo get_class(Revolt\EventLoop::getDriver()), "\n";   // Kinetis\EventLoop\Driver\NativeDriver
```

## Differences from revolt/event-loop

Aliases cannot change what the extension does. The extension's error
messages and stack traces name the `Kinetis\` classes, also when the code
uses the `Revolt\` names, and a few other details differ;
[Differences from revolt/event-loop](https://github.com/kinetis-dev/ext-eventloop/blob/main/docs/technical.md#differences-from-revoltevent-loop)
lists them. Revolt's internal classes that the extension does not provide
(`DriverCallback`, `TimerQueue`, `ClosureHelper`) are not defined.

## Testing

The tests need PHP 8.5 or later with the extension loaded:

```sh
composer install
vendor/bin/phpunit
```

## License

MIT. See [LICENSE](LICENSE).
