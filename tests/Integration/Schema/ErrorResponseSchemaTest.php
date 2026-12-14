<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Schema;

use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * The error schemas describe the error contract: a code in `error`
 * (`ServiceException::CODE_PATTERN`) and the text to show in `message`, which is the
 * HTTP reason phrase only when the refusal has no text of its own. With
 * `VALIDATE_RESPONSE_SCHEMA` on, `ApiResponseFormatter::formatError` checks every
 * error answer against these schemas.
 */
final class ErrorResponseSchemaTest extends QaKernelTestCase
{
    private ApiResponseFormatter $formatter;

    private JsonSchemaValidationService $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->formatter = $this->service(ApiResponseFormatter::class);
        $this->validator = $this->service(JsonSchemaValidationService::class);
    }

    #[DataProvider('statusSchemas')]
    public function testCodedRefusalWithOwnTextMatchesItsStatusSchema(int $status, string $schema): void
    {
        $body = $this->decode($this->formatter->formatError('page_not_found', $status, message: 'Seite nicht gefunden'));

        self::assertSame([], $this->validator->validate($body, 'responses/errors/' . $schema));
    }

    public function testRefusalWithoutTextKeepsTheReasonPhrase(): void
    {
        $body = $this->decode($this->formatter->formatError('not_found', 404));

        self::assertSame([], $this->validator->validate($body, 'responses/errors/not_found_error'));
        self::assertSame('Not Found', $body->message);
    }

    public function testSentenceAsCodeFailsTheEnvelope(): void
    {
        $body = $this->decode($this->formatter->formatError('page_not_found', 400, message: 'Seite nicht gefunden'));
        $body->error = 'Page not found';

        self::assertNotSame([], $this->validator->validate($body, 'responses/common/_error_response_envelope'));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function statusSchemas(): iterable
    {
        yield '400' => [400, 'bad_request_error'];
        yield '401' => [401, 'unauthorized_error'];
        yield '403' => [403, 'forbidden_error'];
        yield '404' => [404, 'not_found_error'];
        yield '500' => [500, 'internal_server_error'];
    }

    private function decode(JsonResponse $response): \stdClass
    {
        $body = json_decode((string) $response->getContent(), false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $body);

        return $body;
    }
}
