<?php

declare(strict_types=1);

namespace Kinetis\Workflow;

use InvalidArgumentException;
use Kinetis\Cache\CacheableDiscoveryInterface;
use Kinetis\Cache\DiscoveryContext;
use Kinetis\Cache\Exception\ArtifactValidation;
use Kinetis\Cache\Exception\InvalidCacheArtifactException;
use Kinetis\Reflection\AttributeScope;
use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Exception\InvalidWorkflowException;
use Kinetis\Workflow\Internal\Wire;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

/**
 * Every #[Workflow] class in the application and in installed packages'
 * scan roots, by name, validated once when discovery compiles it.
 *
 * Declared as this package's `extra.kinetis` `discovery` class, so the
 * framework compiles it into `.kinetis-cache/compiled.php` with
 * `kinetis build` and binds the reconstructed instance on the
 * application scope. A declaration the build refuses throws
 * {@see InvalidWorkflowException} from compile().
 */
final readonly class WorkflowRegistry implements CacheableDiscoveryInterface
{
    /**
     * @param array<string, class-string> $classes keyed by workflow name
     */
    private function __construct(
        private array $classes,
    ) {}

    /**
     * @return ?class-string
     */
    public function classFor(string $name): ?string
    {
        return $this->classes[$name] ?? null;
    }

    public function nameOf(string $class): ?string
    {
        $name = array_search($class, $this->classes, true);

        return $name === false ? null : $name;
    }

    #[\Override]
    public static function compile(DiscoveryContext $context): array
    {
        /** @var array<string, class-string> $classes */
        $classes = [];

        foreach (array_unique([...$context->projectClasses(), ...$context->packageClasses()]) as $class) {
            $attributes = AttributeScope::reflect($class)->getAttributes(Workflow::class);

            if ($attributes === []) {
                continue;
            }

            try {
                $name = $attributes[0]->newInstance()->name;
                Wire::assertWorkflowName($name);
            } catch (Throwable $e) {
                throw InvalidWorkflowException::forClass($class, $e->getMessage(), $e);
            }

            self::assertRunnable($class);

            if (isset($classes[$name])) {
                throw InvalidWorkflowException::forClass($class, "the name \"{$name}\" is already declared by {$classes[$name]}.");
            }

            $classes[$name] = $class;
        }

        ksort($classes);

        return ['workflows' => $classes];
    }

    #[\Override]
    public static function fromArray(array $data): static
    {
        ArtifactValidation::exactKeys($data, 'WorkflowRegistry', ['workflows']);
        $classes = ArtifactValidation::mapOfStrings($data, 'WorkflowRegistry', 'workflows');

        foreach ($classes as $name => $class) {
            try {
                Wire::assertWorkflowName($name);
            } catch (InvalidArgumentException $e) {
                throw InvalidCacheArtifactException::malformedEntry('WorkflowRegistry', $e->getMessage());
            }
        }

        /** @var array<string, class-string> $classes */
        return new self($classes);
    }

    /**
     * A public, non-static run() whose first parameter is a
     * WorkflowContext.
     *
     * @param class-string $class
     */
    private static function assertRunnable(string $class): void
    {
        if (!method_exists($class, 'run')) {
            throw InvalidWorkflowException::forClass($class, 'the class declares no run() method.');
        }

        $method = new ReflectionMethod($class, 'run');
        $first = $method->getParameters()[0] ?? null;
        $type = $first?->getType();

        if (!$method->isPublic() || $method->isStatic()
            || !$type instanceof ReflectionNamedType || $type->getName() !== WorkflowContext::class) {
            throw InvalidWorkflowException::forClass(
                $class,
                'run() must be a public instance method whose first parameter is typed ' . WorkflowContext::class . '.',
            );
        }
    }
}
