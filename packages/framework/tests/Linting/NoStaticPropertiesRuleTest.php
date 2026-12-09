<?php

declare(strict_types=1);

namespace Kinetis\Tests\Linting;

use Kinetis\Linting\NoStaticPropertiesRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<NoStaticPropertiesRule>
 */
final class NoStaticPropertiesRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoStaticPropertiesRule();
    }

    public function test_flags_a_static_property(): void
    {
        $this->analyse([__DIR__ . '/Fixtures/HasStaticProperty.php'], [
            [
                "Static properties hold state that every request a persistent or concurrent runtime serves in one "
                . "process shares, at the same time or one after another, until the process restarts: the "
                . "cross-request state bleed a fresh RequestScope per request exists to prevent. Use AppScope for "
                . "state that should persist for the process's lifetime, or RequestScope for state scoped to one "
                . "request.",
                9,
            ],
        ]);
    }

    public function test_does_not_flag_a_static_method_or_instance_property(): void
    {
        $this->analyse([__DIR__ . '/Fixtures/NoStaticProperty.php'], []);
    }
}
