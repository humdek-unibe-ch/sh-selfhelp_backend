<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Util;

use App\Util\FreshTestInstallCleaner;
use PHPUnit\Framework\TestCase;

final class FreshTestInstallCleanerTest extends TestCase
{
    public function testRemoveDeletesNestedFilesAndTheDirectory(): void
    {
        $root = $this->tempRoot('tree');
        try {
            mkdir($root . '/nested', 0777, true);
            file_put_contents($root . '/nested/file.txt', 'x');

            $lines = [];
            $cleaner = new FreshTestInstallCleaner(static function (string $line) use (&$lines): void {
                $lines[] = $line;
            });
            $cleaner->remove($root);

            self::assertDirectoryDoesNotExist($root);
            self::assertSame(["Removed {$root}\n"], $lines);
        } finally {
            $this->forceRemove($root);
        }
    }

    public function testRemoveIgnoresMissingPath(): void
    {
        $lines = [];
        $cleaner = new FreshTestInstallCleaner(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $cleaner->remove(sys_get_temp_dir() . '/qa-fresh-install-missing-' . uniqid('', true));

        self::assertSame([], $lines);
    }

    public function testRemoveLeavesGitMetadataInPlace(): void
    {
        $root = $this->tempRoot('git');
        try {
            mkdir($root . '/.git', 0777, true);
            file_put_contents($root . '/.git/HEAD', "ref: refs/heads/main\n");
            file_put_contents($root . '/gone.txt', 'x');

            $lines = [];
            $cleaner = new FreshTestInstallCleaner(static function (string $line) use (&$lines): void {
                $lines[] = $line;
            });
            $cleaner->remove($root);

            self::assertFileExists($root . '/.git/HEAD');
            self::assertFileDoesNotExist($root . '/gone.txt');
            self::assertStringContainsString('Skipped removing', implode('', $lines));
        } finally {
            $this->forceRemove($root);
        }
    }

    public function testRemoveDeletesWindowsJunctionWithoutDeletingItsTarget(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Windows directory junctions are the failing case.');
        }

        $root = $this->tempRoot('junction');
        $target = $root . '/target';
        $tree = $root . '/tree';
        $link = $tree . '/vendor/plugin';
        try {
            mkdir($target, 0777, true);
            mkdir($tree . '/vendor', 0777, true);
            file_put_contents($target . '/canary.txt', 'keep');

            exec('cmd /c mklink /J ' . escapeshellarg($link) . ' ' . escapeshellarg($target), $output, $code);
            self::assertSame(0, $code, implode("\n", $output));
            self::assertFileExists($link);

            $cleaner = new FreshTestInstallCleaner(static function (string $line): void {
            });
            $cleaner->remove($tree);

            self::assertFileDoesNotExist($link);
            self::assertDirectoryDoesNotExist($tree);
            self::assertFileExists($target . '/canary.txt');
        } finally {
            $this->forceRemove($root);
        }
    }

    private function tempRoot(string $name): string
    {
        $root = sys_get_temp_dir() . '/qa-fresh-install-' . $name . '-' . uniqid('', true);
        mkdir($root, 0777, true);

        return $root;
    }

    private function forceRemove(string $path): void
    {
        if (is_link($path) || (DIRECTORY_SEPARATOR === '\\' && $this->isJunction($path))) {
            @rmdir($path);

            return;
        }
        if (is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \DirectoryIterator($path);
        foreach ($iterator as $item) {
            if ($item->isDot()) {
                continue;
            }
            $this->forceRemove($item->getPathname());
        }
        @rmdir($path);
    }

    private function isJunction(string $path): bool
    {
        if (is_link($path) || is_file($path) || is_dir($path)) {
            return false;
        }

        try {
            return (new \SplFileInfo($path))->getLinkTarget() !== '';
        } catch (\Throwable) {
            return false;
        }
    }
}
