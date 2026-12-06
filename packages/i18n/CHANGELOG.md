# Changelog

Notable changes to `kinetis/i18n`, newest first.

## 1.1.0

### Added

- Installed packages ship catalogues: a package names a directory under
  `extra.kinetis.lang`, laid out like the project's `lang/{locale}/{domain}.php`.
  The project's message overrides a package's key by key, a package's
  overrides this package's, and a key two packages define in the same locale
  and domain fails the build naming both. Requires `kinetis/framework` 1.36.0.
- `Translator::translateOrNull()` and `CurrentLocale::tOrNull()` return `null`
  for a key no locale of the lookup defines, without the development warning.
- `LocaleMiddleware` translates a violation whose code an installed package's
  `validation` catalogue defines, as it does for the project's codes.

### Changed

- `MessageCatalogues::projectDefines()` is replaced by
  `installedOrProjectDefines()`, which also answers for installed packages'
  catalogues. The compiled artifact gains an `installed` source; an artifact
  from 1.0 is refused and recompiled.

## 1.0.1

### Changed

- Development requires Psalm 7.29.0. Catalogue reading and argument
  conversion are split into smaller private steps with no change in behavior.

## 1.0.0

### Added

- `Locale`, a canonical BCP 47 tag that is also the catalogue directory name.
- `APP_LOCALE` and `APP_LOCALES`, and `LocaleNegotiator`, which matches
  `Accept-Language` against them with bounded parsing.
- `Translator` and the request-scoped `CurrentLocale`, formatting ICU
  messages from the package's and the project's `lang/{locale}/{domain}.php`
  catalogues, compiled into `.kinetis-cache/compiled.php` in production.
- `LocaleMiddleware` and the optional `LocaleResolverInterface`, choosing a
  request's locale and translating the messages of the validation violations
  raised beneath it.
- The `validation` catalogue in English, Arabic, German, Spanish, French,
  Hebrew, Italian, Japanese, Korean, Dutch, Polish, Portuguese, Brazilian
  Portuguese, Russian, Turkish, Ukrainian and Simplified Chinese.
