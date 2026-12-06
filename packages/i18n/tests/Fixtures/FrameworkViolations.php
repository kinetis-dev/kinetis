<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests\Fixtures;

use Kinetis\Validation\Constraint;
use Kinetis\Validation\Constraints\Date;
use Kinetis\Validation\Constraints\DateTime;
use Kinetis\Validation\Constraints\Email;
use Kinetis\Validation\Constraints\FileExtension;
use Kinetis\Validation\Constraints\FileMediaType;
use Kinetis\Validation\Constraints\FileSize;
use Kinetis\Validation\Constraints\GreaterThan;
use Kinetis\Validation\Constraints\GreaterThanOrEqual;
use Kinetis\Validation\Constraints\In;
use Kinetis\Validation\Constraints\Ip;
use Kinetis\Validation\Constraints\LessThan;
use Kinetis\Validation\Constraints\LessThanOrEqual;
use Kinetis\Validation\Constraints\MaxItems;
use Kinetis\Validation\Constraints\MaxLength;
use Kinetis\Validation\Constraints\MinItems;
use Kinetis\Validation\Constraints\MinLength;
use Kinetis\Validation\Constraints\MultipleOf;
use Kinetis\Validation\Constraints\NotBlank;
use Kinetis\Validation\Constraints\NotIn;
use Kinetis\Validation\Constraints\Regex;
use Kinetis\Validation\Constraints\Url;
use Kinetis\Validation\Constraints\Uuid;
use Kinetis\Validation\Exception\ValidationException;
use Kinetis\Validation\Hydrator;
use Kinetis\Validation\InputSource;
use Kinetis\Validation\Violation;
use LogicException;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;

/**
 * Violations the framework itself builds, through its constraints and its
 * Hydrator, for every built-in code: plural codes at several counts, and
 * numbers that would print differently if formatted rather than spelled
 * the way PHP spells them.
 */
final class FrameworkViolations
{
    /**
     * @return list<Violation>
     */
    public static function all(): array
    {
        $violations = [];

        foreach (self::constraintCases() as [$constraint, $value]) {
            $violations[] = $constraint->validate($value) ?? throw new LogicException(
                $constraint::class . ' accepted the value meant to break it.',
            );
        }

        foreach (self::hydratorCases() as $violation) {
            $violations[] = $violation;
        }

        return $violations;
    }

    /**
     * @return iterable<array{Constraint, mixed}>
     */
    private static function constraintCases(): iterable
    {
        yield [new Date(), '2023-02-29'];
        yield [new DateTime(), 'yesterday'];
        yield [new Email(), 'nope'];
        yield [new Ip(), '10.0.0.256'];
        yield [new Url(), 'not a url'];
        yield [new Uuid(), 'nope'];
        yield [new NotBlank(), '  '];
        yield [new Regex('/^[A-Z]{2,}$/'), 'ab'];
        yield [new In(['admin', 'member', 7, 1.5]), 'guest'];
        yield [new NotIn(['root', 'admin']), 'root'];
        yield [new MultipleOf(6), 13];
        yield [new MultipleOf(6), 12.0];

        foreach ([0, 1.5, 1.0E+25, -3] as $threshold) {
            yield [new GreaterThan($threshold), -1.0E+30];
            yield [new GreaterThanOrEqual($threshold), -1.0E+30];
            yield [new LessThan($threshold), 1.0E+30];
            yield [new LessThanOrEqual($threshold), 1.0E+30];
        }

        yield [new GreaterThan(0), 'nope'];
        yield [new MinItems(1), 'nope'];

        foreach ([1, 2, 5, 21, 1048576] as $count) {
            yield [new MinLength($count), ''];
            yield [new MinItems($count), []];
        }

        foreach ([0, 1, 2, 5, 21] as $count) {
            yield [new MaxLength($count), str_repeat('a', $count + 1)];
            yield [new MaxItems($count), range(0, $count)];
        }

        foreach ([0, 1, 2, 5, 21, 1048576] as $bytes) {
            yield [new FileSize($bytes), self::file(str_repeat('a', $bytes + 1))];
        }

        foreach ([1, 2, 5, 21, 1048576] as $bytes) {
            yield [new FileSize(2097152, $bytes), self::file('')];
        }

        yield [new FileSize(10), new UnsizedUploadedFile()];
        yield [new FileSize(10), 'nope'];
        yield [new FileExtension(['png', 'jpg']), self::file('x', 'notes.txt')];
        yield [new FileMediaType(['image/png', 'image/jpeg']), self::file('plain text')];
    }

    /**
     * @return iterable<Violation>
     */
    private static function hydratorCases(): iterable
    {
        yield Hydrator::requiredViolation(['name']);
        yield Hydrator::unexpectedFieldViolation(['extra']);
        yield Hydrator::nullNotAllowedViolation(['name']);
        yield Hydrator::notAnInstanceViolation(['when'], \DateTimeImmutable::class);
        yield Hydrator::objectExpectedViolation(['address'], 'nope');
        yield Hydrator::objectExpectedViolation(['address'], [1, 2]);
        yield from self::scalar(InputSource::Json, 'x', 'int');
        yield from self::scalar(InputSource::Json, 1, 'bool');
        yield from self::scalar(InputSource::Json, true, 'string');
        yield from self::scalar(InputSource::Json, null, 'string', allowsNull: false);
        yield from self::scalar(InputSource::Json, 1.5, 'int');
        yield from self::scalar(InputSource::Json, [], 'float');
        yield from self::scalar(InputSource::Text, '42.0', 'int');
        yield from self::scalar(InputSource::Text, '1e999', 'float');
        yield Hydrator::resolveObjectMap(['meta'], ['a', 'b'], false, false)[1][0];
        yield Hydrator::resolveEnumValue(InputSource::Json, ['priority'], 9, Priority::class, 'int', false, [])[1][0];
        yield Hydrator::resolveUploadedFile(['avatar'], new UploadedFile(Stream::create(''), 0, UPLOAD_ERR_PARTIAL))[1][0];

        foreach ([[], ['tags' => ['a' => 'b']], ['email' => 'a@example.test', 'confirmation' => 'b@example.test']] as $data) {
            try {
                Hydrator::hydrate(ProfileUpdate::class, $data, null, InputSource::Json);
            } catch (ValidationException $e) {
                yield from $e->violations;

                continue;
            }

            throw new LogicException('ProfileUpdate accepted ' . json_encode($data) . '.');
        }
    }

    /**
     * @return list<Violation>
     */
    private static function scalar(InputSource $source, mixed $value, string $type, bool $allowsNull = false): array
    {
        $violations = Hydrator::resolveScalar($source, ['field'], $value, $type, $allowsNull)[1];

        if ($violations === []) {
            throw new LogicException("The Hydrator accepted the {$type} value it was meant to refuse.");
        }

        return $violations;
    }

    private static function file(string $contents, ?string $name = 'upload.bin'): UploadedFile
    {
        return new UploadedFile(Stream::create($contents), strlen($contents), UPLOAD_ERR_OK, $name);
    }
}
