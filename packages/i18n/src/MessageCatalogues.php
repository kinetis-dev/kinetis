<?php

declare(strict_types=1);

namespace Kinetis\I18n;

use IntlException;
use Kinetis\Cache\CacheableDiscoveryInterface;
use Kinetis\Cache\DiscoveryContext;
use Kinetis\Cache\Exception\InvalidCacheArtifactException;
use Kinetis\I18n\Exception\InvalidCatalogueException;
use Kinetis\I18n\Exception\InvalidLocaleException;
use MessageFormatter;

/**
 * Every message this package ships, every message an installed package
 * ships in the directory its `extra.kinetis.lang` names, and every
 * message the application defines, read from `lang/{locale}/{domain}.php`
 * files that each return a flat map of key to ICU message pattern.
 *
 * Declared as this package's `extra.kinetis` `discovery` class: a
 * development boot reads the files live, `kinetis build` compiles them
 * into `.kinetis-cache/compiled.php`, and the framework binds the result
 * on the application scope before any bootstrap runs. Nothing is read
 * while a request is served.
 *
 * Three sources stay apart so a lookup prefers the project's message,
 * then an installed package's, then this package's, key by key, and so
 * validation translation can tell whether a key comes from anywhere but
 * this package. Installed packages share one source: two of them
 * defining the same key in the same locale and domain fail the compile,
 * so no install order decides between them.
 */
final readonly class MessageCatalogues implements CacheableDiscoveryInterface
{
    private const string TYPE = 'MessageCatalogues';

    private const string DOMAIN_PATTERN = '/^[A-Za-z0-9_-]+$/';

    private const array SOURCES = ['package', 'installed', 'project'];

    /**
     * @param array<string, array<string, array<string, string>>> $package locale tag, domain, key, pattern
     * @param array<string, array<string, array<string, string>>> $installed locale tag, domain, key, pattern
     * @param array<string, array<string, array<string, string>>> $project locale tag, domain, key, pattern
     */
    private function __construct(
        private array $package,
        private array $installed,
        private array $project,
    ) {}

    /**
     * The pattern for a key in one locale: the project's when it defines
     * one, else an installed package's, else this package's.
     */
    public function pattern(Locale $locale, string $domain, string $key): ?string
    {
        return $this->project[$locale->tag][$domain][$key]
            ?? $this->installed[$locale->tag][$domain][$key]
            ?? $this->package[$locale->tag][$domain][$key]
            ?? null;
    }

    /**
     * Whether the project's or an installed package's catalogue defines
     * the key in this locale, leaving this package's own aside.
     */
    public function installedOrProjectDefines(Locale $locale, string $domain, string $key): bool
    {
        return isset($this->project[$locale->tag][$domain][$key]) || isset($this->installed[$locale->tag][$domain][$key]);
    }

    /** This package's own pattern for a key, ignoring the application. */
    public function packagePattern(Locale $locale, string $domain, string $key): ?string
    {
        return $this->package[$locale->tag][$domain][$key] ?? null;
    }

    #[\Override]
    public static function compile(DiscoveryContext $context): array
    {
        return [
            'package' => self::read(dirname(__DIR__) . '/lang'),
            'installed' => self::installed($context->packageDirectories('lang')),
            'project' => self::read($context->projectRoot . '/lang'),
        ];
    }

    #[\Override]
    public static function fromArray(array $data): static
    {
        if (array_keys($data) !== self::SOURCES) {
            throw InvalidCacheArtifactException::malformedEntry(self::TYPE, 'expected exactly the keys package, installed and project');
        }

        /** @var array{package: mixed, installed: mixed, project: mixed} $data the key check above */
        return new self(
            self::catalogue($data['package'], 'package'),
            self::catalogue($data['installed'], 'installed'),
            self::catalogue($data['project'], 'project'),
        );
    }

    /**
     * The catalogues of every installed package as one map, sorted at
     * every level so the artifact is the same for any install order.
     *
     * @param array<string, string> $directories package name => lang directory, sorted by name
     * @return array<string, array<string, array<string, string>>>
     * @throws InvalidCatalogueException when two packages define the same
     *     key in the same locale and domain
     */
    private static function installed(array $directories): array
    {
        $merged = [];
        $owners = [];

        foreach ($directories as $package => $directory) {
            foreach (self::read($directory) as $tag => $domains) {
                foreach ($domains as $domain => $messages) {
                    foreach ($messages as $key => $pattern) {
                        if (isset($owners[$tag][$domain][$key])) {
                            throw InvalidCatalogueException::duplicateKey($owners[$tag][$domain][$key], $package, $tag, $domain, $key);
                        }

                        $owners[$tag][$domain][$key] = $package;
                        $merged[$tag][$domain][$key] = $pattern;
                    }
                }
            }
        }

        return self::sorted($merged);
    }

    /**
     * A catalogue with its locales, domains and keys each sorted.
     *
     * @param array<string, array<string, array<string, string>>> $merged
     * @return array<string, array<string, array<string, string>>>
     */
    private static function sorted(array $merged): array
    {
        foreach ($merged as $tag => $domains) {
            foreach ($domains as $domain => $messages) {
                ksort($messages);
                $domains[$domain] = $messages;
            }

            ksort($domains);
            $merged[$tag] = $domains;
        }

        ksort($merged);

        return $merged;
    }

    /**
     * @return array<string, array<string, array<string, string>>>
     */
    private static function catalogue(mixed $data, string $field): array
    {
        if (!is_array($data)) {
            throw InvalidCacheArtifactException::wrongFieldType(self::TYPE, $field, 'array');
        }

        $catalogue = [];

        foreach ($data as $tag => $domains) {
            if (!is_string($tag) || !is_array($domains)) {
                throw InvalidCacheArtifactException::malformedEntry(self::TYPE, "{$field} holds a malformed locale");
            }

            $locale = self::cachedDomains($domains, "{$field}.{$tag}");

            if ($locale !== []) {
                $catalogue[$tag] = $locale;
            }
        }

        return $catalogue;
    }

    /**
     * One locale's domains from a compiled artifact, leaving out a domain
     * without messages.
     *
     * @param array<mixed> $domains
     * @return array<string, array<string, string>>
     */
    private static function cachedDomains(array $domains, string $where): array
    {
        $locale = [];

        foreach ($domains as $domain => $messages) {
            if (!is_string($domain) || !is_array($messages)) {
                throw InvalidCacheArtifactException::malformedEntry(self::TYPE, "{$where} holds a malformed domain");
            }

            foreach ($messages as $key => $pattern) {
                if (!is_string($key) || !is_string($pattern)) {
                    throw InvalidCacheArtifactException::malformedEntry(self::TYPE, "{$where}.{$domain} holds a malformed message");
                }

                $locale[$domain][$key] = $pattern;
            }
        }

        return $locale;
    }

    /**
     * Every catalogue file under one `lang/` directory, or nothing when
     * the directory does not exist (a project without `lang/`).
     *
     * @return array<string, array<string, array<string, string>>>
     */
    private static function read(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $catalogue = [];
        $entries = scandir($directory);

        foreach ($entries === false ? [] : $entries as $name) {
            $path = "{$directory}/{$name}";

            if ($name === '.' || $name === '..' || !is_dir($path)) {
                continue;
            }

            $domains = self::localeDirectory($path, $name);

            if ($domains !== []) {
                $catalogue[$name] = $domains;
            }
        }

        ksort($catalogue);

        return $catalogue;
    }

    /**
     * Every catalogue file in one locale directory, which must be named
     * with the locale's canonical tag.
     *
     * @return array<string, array<string, string>>
     */
    private static function localeDirectory(string $path, string $name): array
    {
        try {
            $locale = new Locale($name);
        } catch (InvalidLocaleException $e) {
            throw InvalidCatalogueException::file($path, $e->getMessage(), $e);
        }

        if ($locale->tag !== $name) {
            throw InvalidCatalogueException::file($path, "name the directory {$locale->tag}, the locale's canonical spelling.");
        }

        $domains = [];
        $files = glob("{$path}/*.php");

        foreach ($files === false ? [] : $files as $file) {
            $domain = basename($file, '.php');

            if (preg_match(self::DOMAIN_PATTERN, $domain) !== 1) {
                throw InvalidCatalogueException::file($file, 'a domain name holds only letters, digits, "_" and "-".');
            }

            $domains[$domain] = self::messages($locale, $file);
        }

        return $domains;
    }

    /**
     * @return array<string, string>
     */
    private static function messages(Locale $locale, string $file): array
    {
        $messages = (static fn (string $file): mixed => require $file)($file); // NOSONAR

        if (!is_array($messages)) {
            throw InvalidCatalogueException::file($file, 'must return an array of key => message.');
        }

        foreach ($messages as $key => $pattern) {
            if (!is_string($key) || !is_string($pattern)) {
                throw InvalidCatalogueException::file($file, 'must return a flat array of string keys to string messages.');
            }

            try {
                new MessageFormatter($locale->tag, $pattern);
            } catch (IntlException $e) {
                throw InvalidCatalogueException::file($file, "message \"{$key}\" is not a valid ICU pattern: {$e->getMessage()}", $e);
            }
        }

        /** @var array<string, string> $messages */
        ksort($messages);

        return $messages;
    }
}
