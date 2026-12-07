<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\Action;

use App\Service\Action\ActionConditionEvaluatorService;
use App\Service\Core\ConditionService;
use PHPUnit\Framework\TestCase;

/**
 * Unit test for action condition evaluation. A condition has one shape, the text the condition builder saves: an empty
 * or absent condition must pass cheaply (no evaluation), a real condition must delegate to ConditionService and honour
 * its boolean result, and any other shape is an error (never a pass).
 */
final class ActionConditionEvaluatorServiceTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string|null}>
     */
    public static function emptyConditionProvider(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'whitespace string' => ['   '];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('emptyConditionProvider')]
    public function testEmptyConditionsPassWithoutEvaluation(?string $condition): void
    {
        $conditionService = $this->createMock(ConditionService::class);
        $conditionService->expects(self::never())->method('evaluateCondition');

        $service = new ActionConditionEvaluatorService($conditionService);
        self::assertTrue($service->passes($condition, 5, 'action.root'));
    }

    public function testTheBuildersTextIsDelegatedAsItIsAndTruthyResultPasses(): void
    {
        $text = '{"and":[{">":[{"var":"age"},18]}]}';

        $conditionService = $this->createMock(ConditionService::class);
        $conditionService->expects(self::once())
            ->method('evaluateCondition')
            ->with($text, 5, 'action.job')
            ->willReturn(['result' => true]);

        $service = new ActionConditionEvaluatorService($conditionService);
        self::assertTrue($service->passes($text, 5, 'action.job'));
    }

    public function testFalsyEvaluationResultBlocks(): void
    {
        $conditionService = $this->createStub(ConditionService::class);
        $conditionService->method('evaluateCondition')->willReturn(['result' => false]);

        $service = new ActionConditionEvaluatorService($conditionService);
        $outcome = $service->evaluate('{"==":[1,2]}', 5, 'action.job');

        self::assertFalse($outcome->passed);
        self::assertFalse($outcome->isError(), 'A condition that is not met is a decision, not an error.');
    }

    public function testMissingResultKeyDefaultsToBlocked(): void
    {
        $conditionService = $this->createStub(ConditionService::class);
        $conditionService->method('evaluateCondition')->willReturn([]);

        $service = new ActionConditionEvaluatorService($conditionService);
        self::assertFalse($service->passes('{"==":[1,1]}', 5, 'action.job'));
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function otherShapes(): iterable
    {
        yield 'a bare JSON Logic array' => [['>' => [['var' => 'age'], 18]]];
        yield 'the wrapped `jsonLogic` object of the old JSON editor' => [['jsonLogic' => ['>' => [['var' => 'age'], 18]], 'builder' => []]];
        yield 'an empty array' => [[]];
        yield 'a number' => [1];
        yield 'a boolean' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('otherShapes')]
    public function testAnyOtherShapeIsAnErrorAndNeverEvaluated(mixed $condition): void
    {
        $conditionService = $this->createMock(ConditionService::class);
        $conditionService->expects(self::never())->method('evaluateCondition');

        $service = new ActionConditionEvaluatorService($conditionService);
        $outcome = $service->evaluate($condition, 5, 'action.block');

        self::assertFalse($outcome->passed, 'A condition that cannot be read must not let the level through.');
        self::assertTrue($outcome->isError());
        self::assertStringContainsString('condition builder', (string) $outcome->error);
        self::assertFalse($service->passes($condition, 5, 'action.block'));
    }
}
