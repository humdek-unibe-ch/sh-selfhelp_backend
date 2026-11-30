<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\JSON\JsonSchemaValidationService;

/**
 * Checks the last response of a web test against the response schema a route publishes (rule 4.13: every route has
 * its schema, and a contract test proves the answer follows it). Use it on a test class that extends
 * {@see QaWebTestCase}.
 */
trait AssertsResponseSchema
{
    /**
     * @param string $schema the schema name below `config/schemas/api/v1/`, e.g. `responses/admin/revision_history`
     */
    protected function assertLastResponseMatchesSchema(string $schema): void
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), false);
        self::assertIsObject($decoded, 'The response body must be a JSON object.');

        $validator = self::getContainer()->get(JsonSchemaValidationService::class);
        self::assertInstanceOf(JsonSchemaValidationService::class, $validator);
        $errors = $validator->validate($decoded, $schema);

        self::assertSame([], $errors, "The response must match the schema '{$schema}':\n" . implode("\n", $errors));
    }
}
