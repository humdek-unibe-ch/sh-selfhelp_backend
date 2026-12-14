<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Exception;

use App\Exception\ServiceException;
use App\Service\Core\ApiResponseFormatter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The runtime half of the one error contract (F515): `error` is a code ({@see ServiceException::CODE_PATTERN}), a
 * sentence is refused where it is made. The source half is {@see \App\Tests\Unit\Architecture\ErrorCodeShapeTest}.
 */
final class ServiceExceptionTest extends TestCase
{
    public function testSentenceIsRefused(): void
    {
        try {
            new ServiceException('Some sentence');
            self::fail('A ServiceException with a sentence must be refused.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('A ServiceException carries a code, not a sentence: "Some sentence"', $e->getMessage());
        }

        // The code check is the first statement of formatError: no collaborator is reached before it.
        $formatter = (new \ReflectionClass(ApiResponseFormatter::class))->newInstanceWithoutConstructor();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A ServiceException carries a code, not a sentence: "Some sentence"');
        $formatter->formatError('Some sentence');
    }

    public function testCodeIsAccepted(): void
    {
        $exception = new ServiceException('page_not_found', Response::HTTP_NOT_FOUND);

        self::assertSame('page_not_found', $exception->getMessage());
        self::assertSame(Response::HTTP_NOT_FOUND, $exception->getCode());
        self::assertNull($exception->getText());
    }

    public function testWithTextKeepsText(): void
    {
        $exception = ServiceException::withText('page_not_found', 'Page not found', Response::HTTP_NOT_FOUND);

        self::assertSame('page_not_found', $exception->getMessage());
        self::assertSame('Page not found', $exception->getText());
        self::assertSame('Page not found', $exception->displayText());
        self::assertSame(Response::HTTP_NOT_FOUND, $exception->getCode());
    }
}
