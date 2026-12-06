<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Linting;

use PHPStan\Reflection\ConstructorsHelper;
use PHPStan\Rules\Properties\MissingReadOnlyPropertyAssignRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * PHPStan reaches EntityPropertyExtension through the container that
 * extension.neon configures, as a consumer's analysis does. That second
 * container is built in a process of its own, so it does not add to the
 * memory of the suite's process.
 *
 * @extends RuleTestCase<MissingReadOnlyPropertyAssignRule>
 */
#[RunTestsInSeparateProcesses]
final class EntityReadonlyPropertyTest extends RuleTestCase
{
    /** @return list<string> */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../extension.neon'];
    }

    protected function getRule(): Rule
    {
        return new MissingReadOnlyPropertyAssignRule(self::getContainer()->getByType(ConstructorsHelper::class));
    }

    public function test_hydration_initializes_every_readonly_property_of_an_entity(): void
    {
        $this->analyse([__DIR__ . '/Fixtures/ReadonlyEntity.php', __DIR__ . '/Fixtures/ReadonlyRecord.php'], []);
    }

    public function test_hydration_initializes_every_readonly_property_of_an_embeddable(): void
    {
        $this->analyse([__DIR__ . '/Fixtures/ReadonlyEmbeddable.php'], []);
    }

    public function test_an_ordinary_class_keeps_its_report(): void
    {
        $this->analyse([__DIR__ . '/Fixtures/UnmappedReadonly.php'], [
            [
                'Class Kinetis\Orm\Tests\Linting\Fixtures\UnmappedReadonly has an uninitialized readonly property $number. '
                . 'Assign it in the constructor.',
                12,
            ],
        ]);
    }
}
