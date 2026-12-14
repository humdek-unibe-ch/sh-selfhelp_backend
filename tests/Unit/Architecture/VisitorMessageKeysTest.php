<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Every message a visitor reads is a key of the system text catalogue (P3-A8): in the Auth and Frontend
 * controllers, each `formatError(` call names a `messageKey:` and no `new ServiceException(` is left
 * (`ServiceException::keyed(` instead).
 */
final class VisitorMessageKeysTest extends TestCase
{
    private const DIRECTORIES = ['src/Controller/Api/V1/Auth', 'src/Controller/Api/V1/Frontend'];

    public function testEveryVisitorMessageIsKeyed(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];
        foreach (self::DIRECTORIES as $directory) {
            foreach (glob($root . '/' . $directory . '/*.php') ?: [] as $file) {
                $code = (string) file_get_contents($file);
                $relative = $directory . '/' . basename($file);
                foreach ($this->calls($code, 'formatError(') as [$line, $call]) {
                    if (!str_contains($call, 'messageKey:')) {
                        $offenders[] = $relative . ':' . $line . ' formatError without messageKey';
                    }
                }
                foreach ($this->calls($code, 'new ServiceException(') as [$line]) {
                    $offenders[] = $relative . ':' . $line . ' new ServiceException instead of ServiceException::keyed';
                }
            }
        }

        self::assertSame([], $offenders, "Visitor messages without a key:\n" . implode("\n", $offenders));
    }

    /**
     * Every call of `$needle` with its argument list (up to the matching parenthesis).
     *
     * @return list<array{0: int, 1: string}>
     */
    private function calls(string $code, string $needle): array
    {
        $calls = [];
        $offset = 0;
        while (($start = strpos($code, $needle, $offset)) !== false) {
            $depth = 0;
            $end = $start + strlen($needle) - 1;
            for ($i = $end, $length = strlen($code); $i < $length; $i++) {
                $depth += match ($code[$i]) {
                    '(' => 1,
                    ')' => -1,
                    default => 0,
                };
                if ($depth === 0) {
                    $end = $i;
                    break;
                }
            }
            $calls[] = [substr_count($code, "\n", 0, $start) + 1, substr($code, $start, $end - $start + 1)];
            $offset = $end + 1;
        }

        return $calls;
    }
}
