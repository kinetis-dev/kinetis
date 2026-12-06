<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/i18n</strong>
  <br>
  <strong>Locales, ICU messages and translated validation for Kinetis</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/i18n"><img src="https://img.shields.io/packagist/v/kinetis/i18n?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/i18n"><img src="https://img.shields.io/packagist/dt/kinetis/i18n" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/i18n"><img src="https://img.shields.io/packagist/php-v/kinetis/i18n" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/i18n"><img src="https://img.shields.io/packagist/l/kinetis/i18n" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

Internationalisation for [Kinetis](https://kinetis.dev/). `LocaleMiddleware`
chooses each request's locale from an application resolver, then
`Accept-Language` among `APP_LOCALES`, then `APP_LOCALE`. `CurrentLocale` and
`Translator` format ICU messages from `lang/{locale}/{domain}.php` catalogues
in the project and in installed packages that declare `extra.kinetis.lang`,
through ext-intl, and the framework's validation messages are translated into
the request's locale in seventeen shipped languages.

```php
#[Get('/inbox')]
#[Middleware(LocaleMiddleware::class)]
public function inbox(CurrentLocale $locale): array
{
    return ['title' => $locale->t('inbox', ['count' => 3])];
}
```

Requires ext-intl. Nothing holds a locale process-wide, so persistent workers
serve interleaved requests in different languages safely. See the
[internationalisation documentation](https://kinetis.dev/docs/i18n.html) for
installation, catalogues, package catalogues, negotiation and validation
messages.

## License

MIT. See [LICENSE](LICENSE).
