<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Internal;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;

/**
 * The value and name rules every recorded value and identifier follows.
 *
 * A JSON value is one that json_decode() gives back identical: null,
 * bools, ints, finite floats, valid UTF-8 strings and arrays of those.
 * Encoding a value and decoding it again is the whole test, so a step's
 * first run and every replay hand workflow code the same value.
 *
 * @internal
 */
final class Wire
{
    private const int FLAGS = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;

    private const string ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D';

    private const string WORKFLOW_NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9._:-]{0,127}$/D';

    private const int MAX_NAME_LENGTH = 191;

    public const int MAX_FAILURE_MESSAGE_BYTES = 2048;

    private function __construct() {}

    /**
     * A failure message as it is recorded: invalid UTF-8 substituted, then
     * cut to MAX_FAILURE_MESSAGE_BYTES on a character boundary, so an
     * arbitrary exception message never makes a checkpoint unwritable.
     * Applying it again changes nothing.
     */
    public static function failureMessage(string $message): string
    {
        $valid = json_decode(
            json_encode($message, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            flags: JSON_THROW_ON_ERROR,
        );
        \assert(\is_string($valid));

        if (\strlen($valid) <= self::MAX_FAILURE_MESSAGE_BYTES) {
            return $valid;
        }

        // A byte cut of valid UTF-8 can split at most one trailing
        // character, whose remaining one to three bytes are dropped here.
        $cut = substr($valid, 0, self::MAX_FAILURE_MESSAGE_BYTES);

        while (preg_match('//u', $cut) !== 1) {
            $cut = substr($cut, 0, -1);
        }

        return $cut;
    }

    /**
     * @throws InvalidArgumentException naming $what, never the value
     */
    public static function encode(mixed $value, string $what): string
    {
        try {
            $json = json_encode($value, self::FLAGS);

            if (json_decode($json, true, 512, self::FLAGS) === $value) {
                return $json;
            }
        } catch (JsonException) {
            // Reported below, without the value.
        }

        throw new InvalidArgumentException(
            "{$what} must be a JSON value: null, a bool, an int, a finite float, a UTF-8 string, or an array of those.",
        );
    }

    public static function decode(string $json): mixed
    {
        return json_decode($json, true, 512, self::FLAGS);
    }

    /**
     * A run id: 1 to 128 letters, digits, `.`, `_`, `:` and `-`, starting
     * with a letter or a digit.
     */
    public static function assertRunId(string $id): void
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException(
                "A workflow run id must be 1 to 128 letters, digits, '.', '_', ':' or '-', starting with a letter or a digit; got \"{$id}\".",
            );
        }
    }

    /**
     * A workflow name: the run id grammar, starting with a letter.
     */
    public static function assertWorkflowName(string $name): void
    {
        if (preg_match(self::WORKFLOW_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(
                "A workflow name must be 1 to 128 letters, digits, '.', '_', ':' or '-', starting with a letter; got \"{$name}\".",
            );
        }
    }

    /**
     * A step or signal name: non-empty UTF-8 of at most 191 characters.
     */
    public static function assertName(string $name, string $what): void
    {
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException("{$what} must be non-empty UTF-8 of at most " . self::MAX_NAME_LENGTH . ' characters.');
        }
    }

    /**
     * The first whole second at or after $at.
     */
    public static function ceilSeconds(DateTimeImmutable $at): int
    {
        return $at->getTimestamp() + ((int) $at->format('u') > 0 ? 1 : 0);
    }

    public static function after(DateTimeImmutable $now, DateInterval $interval): int
    {
        return self::ceilSeconds($now->add($interval));
    }
}
