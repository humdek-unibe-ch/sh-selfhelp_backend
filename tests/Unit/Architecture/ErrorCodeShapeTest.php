<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Architecture;

use App\Exception\ServiceException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use SplFileInfo;

/**
 * One error contract (decision "What does an error answer carry", F515): the `error` of an answer is a code
 * ({@see ServiceException::CODE_PATTERN}) that clients branch on, the text a person reads goes into `message`.
 *
 * Scans `src/` for a string literal (or the format of a `sprintf`) as the first argument of `formatError(`,
 * `new ServiceException(`, `ServiceException::keyed(` and `ServiceException::withText(`. A value that is not a literal
 * is checked at run time by the same pattern ({@see ServiceException::assertCode()}).
 */
final class ErrorCodeShapeTest extends TestCase
{
    public function testEveryLiteralErrorIsACode(): void
    {
        $offenders = [];
        foreach (self::sourcesOfSrc() as $relative => $source) {
            foreach (self::firstLiteralArguments($source) as [$line, $literal]) {
                if (preg_match(ServiceException::CODE_PATTERN, $literal) !== 1) {
                    $offenders[] = sprintf('%s:%d: "%s"', $relative, $line, $literal);
                }
            }
        }

        self::assertSame([], $offenders, sprintf(
            "%d error call(s) carry a sentence instead of a code; use ServiceException::withText('<code>', '<text>') or formatError('<code>', message: '<text>'):\n%s",
            count($offenders),
            implode("\n", $offenders),
        ));
    }

    /**
     * The literal first arguments of the error calls of one file.
     *
     * @return list<array{int, string}> line and literal value
     */
    private static function firstLiteralArguments(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn (array|string $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));

        $found = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $open = self::openParenthesisOfErrorCall($tokens, $i);
            if ($open === null || !isset($tokens[$open + 1])) {
                continue;
            }
            $argument = $tokens[$open + 1];
            if (is_array($argument) && $argument[0] === T_STRING && strtolower($argument[1]) === 'sprintf'
                && ($tokens[$open + 2] ?? null) === '(' && isset($tokens[$open + 3])) {
                $argument = $tokens[$open + 3];
            }
            $literal = self::literal($tokens, $argument, $open);
            if ($literal !== null) {
                $found[] = $literal;
            }
        }

        return $found;
    }

    /**
     * The index of the `(` when token `$i` starts an error call, else null.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function openParenthesisOfErrorCall(array $tokens, int $i): ?int
    {
        $token = $tokens[$i];
        if (!is_array($token)) {
            return null;
        }
        $previous = $tokens[$i - 1] ?? null;
        $isArrow = is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true);

        if ($token[0] === T_STRING && $token[1] === 'formatError' && $isArrow && ($tokens[$i + 1] ?? null) === '(') {
            return $i + 1;
        }
        if ($token[0] === T_NEW && self::isServiceExceptionName($tokens[$i + 1] ?? null) && ($tokens[$i + 2] ?? null) === '(') {
            return $i + 2;
        }
        if (self::isServiceExceptionName($token)
            && is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_DOUBLE_COLON
            && is_array($tokens[$i + 2] ?? null) && in_array($tokens[$i + 2][1], ['keyed', 'withText'], true)
            && ($tokens[$i + 3] ?? null) === '(') {
            return $i + 3;
        }

        return null;
    }

    /**
     * @param array{int, string, int}|string|null $token
     */
    private static function isServiceExceptionName(array|string|null $token): bool
    {
        if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            return false;
        }
        $parts = explode('\\', $token[1]);

        return end($parts) === 'ServiceException';
    }

    /**
     * The value of a string literal (single or double quoted, with interpolation kept as written).
     *
     * @param list<array{int, string, int}|string> $tokens
     * @param array{int, string, int}|string $argument
     *
     * @return array{int, string}|null
     */
    private static function literal(array $tokens, array|string $argument, int $open): ?array
    {
        if (is_array($argument) && $argument[0] === T_CONSTANT_ENCAPSED_STRING) {
            $raw = $argument[1];
            $value = $raw[0] === "'"
                ? str_replace(["\\'", '\\\\'], ["'", '\\'], substr($raw, 1, -1))
                : stripcslashes(substr($raw, 1, -1));

            return [$argument[2], $value];
        }
        if ($argument === '"') {
            $index = array_search($argument, array_slice($tokens, $open, null, true), true);
            if (!is_int($index)) {
                return null;
            }
            $value = '';
            $line = 0;
            for ($j = $index + 1; isset($tokens[$j]) && $tokens[$j] !== '"'; ++$j) {
                $part = $tokens[$j];
                $value .= is_array($part) ? $part[1] : $part;
                if ($line === 0 && is_array($part)) {
                    $line = $part[2];
                }
            }

            return [$line, $value];
        }

        return null;
    }

    /**
     * @return array<string, string> relative path (to `src/`, forward slashes) => PHP source
     */
    private static function sourcesOfSrc(): array
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src';
        self::assertDirectoryExists($root);

        $sources = [];
        $iterator = new RegexIterator(
            new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)),
            '/\.php$/i'
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
            $sources[$relative] = (string) file_get_contents($file->getPathname());
        }
        ksort($sources);

        return $sources;
    }
}
