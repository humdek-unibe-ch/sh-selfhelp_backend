<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Exception\ServiceException;
use PHPUnit\Framework\Assert;

/**
 * A refused service call: the `error` code and the text apart (one error contract, F515). `getMessage()` of a
 * {@see ServiceException} is the code, so `expectExceptionMessage()` cannot see the text.
 */
trait AssertsServiceRefusal
{
    /**
     * @param callable(): mixed $call
     * @param string $text a part of the English text ({@see ServiceException::displayText()}), like `expectExceptionMessage()`
     */
    protected static function assertRefused(callable $call, string $error, string $text, ?int $status = null): ServiceException
    {
        try {
            $call();
        } catch (ServiceException $e) {
            Assert::assertSame($error, $e->getMessage());
            Assert::assertStringContainsString($text, $e->displayText());
            if ($status !== null) {
                Assert::assertSame($status, $e->getCode());
            }

            return $e;
        }

        Assert::fail(sprintf('Expected the refusal "%s".', $error));
    }
}
