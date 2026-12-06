<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests\Fixtures;

use LogicException;

/**
 * The argument names an ICU message pattern references, at any depth of
 * plural, select and selectordinal sub-messages, read with ICU's own
 * apostrophe quoting rules.
 */
final class IcuArguments
{
    private const array COMPLEX = ['plural', 'select', 'selectordinal'];

    private int $at = 0;

    /** @var array<string, true> */
    private array $names = [];

    private function __construct(
        private readonly string $pattern,
    ) {}

    /**
     * @return list<string>
     */
    public static function of(string $pattern): array
    {
        $parser = new self($pattern);
        $parser->message(false);

        if ($parser->at !== strlen($pattern)) {
            throw new LogicException("Unbalanced \"}\" in {$pattern}");
        }

        $names = array_keys($parser->names);
        sort($names);

        return $names;
    }

    private function message(bool $nested): void
    {
        $length = strlen($this->pattern);

        while ($this->at < $length) {
            $char = $this->pattern[$this->at];

            if ($char === "'") {
                $this->quoted();
            } elseif ($char === '{') {
                $this->at++;
                $this->argument();
            } elseif ($char === '}') {
                if (!$nested) {
                    throw new LogicException("Unbalanced \"}\" in {$this->pattern}");
                }

                return;
            } else {
                $this->at++;
            }
        }
    }

    private function quoted(): void
    {
        $next = $this->pattern[$this->at + 1] ?? '';

        if ($next === "'") {
            $this->at += 2;

            return;
        }

        if (!in_array($next, ['{', '}', '#', '|'], true)) {
            $this->at++;

            return;
        }

        $end = strpos($this->pattern, "'", $this->at + 1);
        $this->at = $end === false ? strlen($this->pattern) : $end + 1;
    }

    private function argument(): void
    {
        $name = trim($this->until([',', '}']));
        $this->names[$name] = true;

        if ($this->pattern[$this->at] === '}') {
            $this->at++;

            return;
        }

        $this->at++;
        $type = trim($this->until([',', '}']));

        if (!in_array($type, self::COMPLEX, true)) {
            $this->skipStyle();

            return;
        }

        $this->at++;

        while (true) {
            $this->whitespace();

            if ($this->pattern[$this->at] === '}') {
                $this->at++;

                return;
            }

            $selector = $this->until(['{', ' ', "\n", "\t"]);
            $this->whitespace();

            if (str_starts_with($selector, 'offset:')) {
                continue;
            }

            if ($this->pattern[$this->at] !== '{') {
                throw new LogicException("Expected a sub-message after \"{$selector}\" in {$this->pattern}");
            }

            $this->at++;
            $this->message(true);
            $this->at++;
        }
    }

    private function skipStyle(): void
    {
        $depth = 1;

        while ($depth > 0) {
            $char = $this->pattern[$this->at++] ?? throw new LogicException("Unclosed argument in {$this->pattern}");
            $depth += match ($char) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };
        }
    }

    /**
     * @param list<string> $stops
     */
    private function until(array $stops): string
    {
        $start = $this->at;

        while ($this->at < strlen($this->pattern) && !in_array($this->pattern[$this->at], $stops, true)) {
            $this->at++;
        }

        if ($this->at >= strlen($this->pattern)) {
            throw new LogicException("Unclosed argument in {$this->pattern}");
        }

        return substr($this->pattern, $start, $this->at - $start);
    }

    private function whitespace(): void
    {
        while (in_array($this->pattern[$this->at] ?? '', [' ', "\n", "\t"], true)) {
            $this->at++;
        }
    }
}
