# Changelog

Notable changes to `kinetis/i18n`, newest first.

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
