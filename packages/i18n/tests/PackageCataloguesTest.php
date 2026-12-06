<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests;

use Kinetis\Cache\DiscoveryContext;
use Kinetis\Cache\Exception\InvalidPackageDirectoryException;
use Kinetis\I18n\Exception\InvalidCatalogueException;
use Kinetis\I18n\Locale;
use Kinetis\I18n\MessageCatalogues;
use Kinetis\I18n\Tests\Fixtures\InstalledProject;
use Kinetis\I18n\Tests\Fixtures\RecordingLogger;
use Kinetis\I18n\Translator;
use Kinetis\Validation\Violation;
use PHPUnit\Framework\TestCase;

final class PackageCataloguesTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            InstalledProject::remove($root);
        }
    }

    /**
     * @param array<string, array{string, mixed}> $packages
     */
    private function project(array $packages, bool $withProjectLang = false): string
    {
        return $this->roots[] = InstalledProject::create($packages, $withProjectLang);
    }

    private static function translator(string $root, ?RecordingLogger $logger = null): Translator
    {
        $catalogues = MessageCatalogues::fromArray(MessageCatalogues::compile(new DiscoveryContext($root)));

        return new Translator($catalogues, new Locale('en'), $logger ?? new RecordingLogger(), true);
    }

    public function test_an_installed_packages_keys_resolve_through_the_fallback_chain(): void
    {
        $translator = self::translator(InstalledProject::PACKAGES);

        self::assertSame('3 widgets', $translator->translate('count', ['count' => 3], new Locale('en'), 'widgets'));
        self::assertSame('3 Bauteile', $translator->translate('count', ['count' => 3], new Locale('de-AT'), 'widgets'));
        self::assertSame('Peças', $translator->translate('title', [], new Locale('pt-BR'), 'widgets'));
        self::assertSame('Pick a widget.', $translator->translate('help', [], new Locale('pt-BR'), 'widgets'));
        self::assertSame('Gadgets', $translator->translate('title', [], new Locale('de'), 'gadgets'));
    }

    public function test_the_project_overrides_a_package_key_and_leaves_its_other_keys(): void
    {
        $translator = self::translator(InstalledProject::PACKAGES);
        $de = new Locale('de');

        self::assertSame('Bauteile im Lager', $translator->translate('title', [], $de, 'widgets'));
        self::assertSame('1 Bauteil', $translator->translate('count', ['count' => 1], $de, 'widgets'));
        self::assertSame('Widgets', $translator->translate('title', [], new Locale('en'), 'widgets'));
    }

    public function test_two_packages_defining_one_key_fail_naming_both_in_either_install_order(): void
    {
        $messages = [];

        foreach ([['acme/widgets', 'acme/clashing'], ['acme/clashing', 'acme/widgets']] as $order) {
            $directories = ['acme/widgets' => [InstalledProject::WIDGETS, 'lang'], 'acme/clashing' => [InstalledProject::CLASHING, 'lang']];
            $root = $this->project([$order[0] => $directories[$order[0]], $order[1] => $directories[$order[1]]]);

            try {
                MessageCatalogues::compile(new DiscoveryContext($root));
                self::fail('A key two packages define must fail the compile.');
            } catch (InvalidCatalogueException $e) {
                $messages[] = $e->getMessage();
            }
        }

        self::assertStringStartsWith(
            'Packages "acme/clashing" and "acme/widgets" both define "title" in domain "widgets" for locale en.',
            $messages[0],
        );
        self::assertSame($messages[0], $messages[1]);
    }

    public function test_an_invalid_lang_declaration_fails_the_compile(): void
    {
        $root = $this->project(['acme/widgets' => [InstalledProject::WIDGETS, '../gadgets']]);

        $this->expectException(InvalidPackageDirectoryException::class);
        $this->expectExceptionMessage('Package "acme/widgets" declares extra.kinetis.lang as "../gadgets"');

        MessageCatalogues::compile(new DiscoveryContext($root));
    }

    public function test_a_package_violation_code_is_translated_with_its_parameters(): void
    {
        $logger = new RecordingLogger();
        $translator = self::translator(InstalledProject::PACKAGES, $logger);
        $taken = new Violation(['sku'], 'widget_sku_taken', 'is already taken.', ['sku' => 'W-1']);
        $limit = new Violation(['gadgets'], 'gadget_limit', 'is too long.', ['max' => 1000]);
        $unknown = new Violation(['sku'], 'sku_reserved', 'is reserved.');

        self::assertSame('Die Artikelnummer W-1 ist bereits vergeben.', $translator->translateViolation($taken, new Locale('de'))->message);
        self::assertSame('SKU W-1 is already taken.', $translator->translateViolation($taken, new Locale('pt-BR'))->message);
        self::assertSame('at most 1,000 gadgets.', $translator->translateViolation($limit, new Locale('en'))->message);
        self::assertSame('höchstens 1.000 Geräte.', $translator->translateViolation($limit, new Locale('de'))->message);
        self::assertSame($unknown, $translator->translateViolation($unknown, new Locale('de')));
        self::assertSame([], $logger->records);
    }

    public function test_the_compiled_artifact_is_identical_across_builds_and_install_orders(): void
    {
        $widgets = [InstalledProject::WIDGETS, 'lang'];
        $gadgets = [InstalledProject::GADGETS, 'resources/lang'];
        $forward = $this->project(['acme/widgets' => $widgets, 'acme/gadgets' => $gadgets], withProjectLang: true);
        $reversed = $this->project(['acme/gadgets' => $gadgets, 'acme/widgets' => $widgets], withProjectLang: true);

        $first = var_export(MessageCatalogues::compile(new DiscoveryContext($forward)), true);

        self::assertSame($first, var_export(MessageCatalogues::compile(new DiscoveryContext($forward)), true));
        self::assertSame($first, var_export(MessageCatalogues::compile(new DiscoveryContext($reversed)), true));
        self::assertSame($first, var_export(MessageCatalogues::compile(new DiscoveryContext(InstalledProject::PACKAGES)), true));
    }
}
