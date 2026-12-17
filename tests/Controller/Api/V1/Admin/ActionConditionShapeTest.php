<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Entity\Action;
use App\Entity\DataTable;
use App\Entity\Lookup;
use App\Exception\ServiceException;
use App\Service\Core\LookupService;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group as TestGroup;

/**
 * The one shape of a condition in an action config (P2-A8). The action editor saves every condition as text: an empty
 * string for none, otherwise the JSON of the rule the condition builder made (that text may be wrapped in a JSON string
 * once more). The planner and the job runner read only that text, so saving an action with a condition in any other
 * shape answers 400 and stores nothing, naming where the condition sits.
 */
#[TestGroup('admin')]
final class ActionConditionShapeTest extends QaWebTestCase
{
    private const ACTIONS_URI = '/cms-api/v1/admin/actions';

    /** The rule the builder makes for "language is 3". */
    private const RULE = '{"and":[{"==":[{"var":"language"},3]}]}';

    private int $dataTableId;
    private int $triggerTypeId;

    protected function setUp(): void
    {
        parent::setUp();

        $em = $this->entityManager();
        $table = new DataTable(new \DateTimeImmutable('now'));
        $table->setName('qa_cond_table');
        $table->setDisplayName('QA condition table');
        $table->setTimestamp(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $em->persist($table);
        $em->flush();
        $this->dataTableId = (int) $table->getId();

        $trigger = $em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::ACTION_TRIGGER_TYPES,
            'lookupCode' => LookupService::ACTION_TRIGGER_TYPES_FINISHED,
        ]);
        self::assertInstanceOf(Lookup::class, $trigger);
        $this->triggerTypeId = (int) $trigger->getId();
    }

    public function testTheTextTheEditorSavesIsAcceptedAtEveryPosition(): void
    {
        $encodedTwice = json_encode(self::RULE, JSON_THROW_ON_ERROR);
        $config = $this->config(
            root: '',
            block: $encodedTwice,
            job: self::RULE,
            jobOnExecute: self::RULE,
            reminder: $encodedTwice,
            reminderOnExecute: '',
        );

        $created = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', self::ACTIONS_URI, $this->payload('qa_cond_ok', $config), $this->loginAsQaAdmin()),
            201
        );

        $saved = $this->asArray($created['config'] ?? null);
        $block = $this->asArray($this->asList($saved['blocks'] ?? null)[0] ?? null);
        self::assertSame($encodedTwice, $block['condition'] ?? null, 'The text is stored as the editor sent it.');
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string}> label => [path in the message, the arguments of config(), the part of the message]
     */
    public static function conditionsInAnotherShape(): iterable
    {
        yield 'the wrapped object of the old JSON editor on the action' => ['condition', ['root' => ['jsonLogic' => ['==' => [1, 1]]]], 'not array'];
        yield 'a bare rule on a block' => ['blocks.0.condition', ['block' => ['==' => [1, 1]]], 'not array'];
        yield 'null on a job' => ['blocks.0.jobs.0.condition', ['job' => null], 'not null'];
        yield 'a number on a job execution condition' => ['blocks.0.jobs.0.on_job_execute.condition', ['jobOnExecute' => 5], 'not int'];
        yield 'an object on a reminder' => ['blocks.0.jobs.0.reminders.0.condition', ['reminder' => ['builder' => []]], 'not array'];
        yield 'an object on a reminder execution condition' => ['blocks.0.jobs.0.reminders.0.on_job_execute.condition', ['reminderOnExecute' => ['jsonLogic' => []]], 'not array'];
        yield 'text that is not JSON' => ['condition', ['root' => 'age > 18'], 'not valid JSON text'];
        yield 'text that is JSON but no rule' => ['blocks.0.condition', ['block' => 'true'], 'must be the JSON of a rule'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('conditionsInAnotherShape')]
    public function testAConditionInAnotherShapeIsRefusedNamingWhereItSits(string $path, array $arguments, string $message): void
    {
        $name = 'qa_cond_' . md5($path . $message);
        $token = $this->loginAsQaAdmin();

        $envelope = $this->jsonRequest('POST', self::ACTIONS_URI, $this->payload($name, $this->config(...$arguments)), $token);

        $this->assertEnvelope400($envelope);
        self::assertMatchesRegularExpression(ServiceException::CODE_PATTERN, $this->asString($envelope['error'] ?? null));
        $error = $this->asString($envelope['message'] ?? '');
        self::assertStringContainsString('"' . $path . '"', $error);
        self::assertStringContainsString($message, $error);
        self::assertNull($this->findAction($name), 'A refused save stores nothing.');
    }

    public function testASavedActionIsNotChangedByARefusedUpdate(): void
    {
        $token = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', self::ACTIONS_URI, $this->payload('qa_cond_keep', $this->config(block: self::RULE)), $token),
            201
        );
        $uri = self::ACTIONS_URI . '/' . $this->asInt($created['id']);

        $this->assertEnvelope400($this->jsonRequest('PUT', $uri, ['config' => $this->config(block: ['jsonLogic' => ['==' => [1, 1]]])], $token));

        $stored = $this->assertEnvelopeSuccess($this->jsonRequest('GET', $uri, null, $token));
        $blocks = $this->asList($this->asArray($stored['config'] ?? null)['blocks'] ?? null);
        self::assertSame(self::RULE, $this->asArray($blocks[0] ?? null)['condition'] ?? null);
    }

    // -- helpers -------------------------------------------------------------

    private function entityManager(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    /**
     * An action config with one block, one job and one reminder; a condition left out is not in the config.
     *
     * @return array<string, mixed>
     */
    private function config(
        mixed $root = false,
        mixed $block = false,
        mixed $job = false,
        mixed $jobOnExecute = false,
        mixed $reminder = false,
        mixed $reminderOnExecute = false,
    ): array {
        $reminderConfig = ['notification' => ['notification_types' => 'email']];
        $this->put($reminderConfig, 'condition', $reminder);
        $this->putOnExecute($reminderConfig, $reminderOnExecute);

        $jobConfig = [
            'job_name' => 'qa job',
            'job_type' => 'notification_with_reminder',
            'notification' => ['notification_types' => 'email'],
            'reminders' => [$reminderConfig],
        ];
        $this->put($jobConfig, 'condition', $job);
        $this->putOnExecute($jobConfig, $jobOnExecute);

        $blockConfig = ['block_name' => 'qa block', 'jobs' => [$jobConfig]];
        $this->put($blockConfig, 'condition', $block);

        $config = ['blocks' => [$blockConfig]];
        $this->put($config, 'condition', $root);

        return $config;
    }

    /**
     * @param array<string, mixed> $holder
     */
    private function put(array &$holder, string $key, mixed $value): void
    {
        if ($value !== false) {
            $holder[$key] = $value;
        }
    }

    /**
     * @param array<string, mixed> $holder
     */
    private function putOnExecute(array &$holder, mixed $condition): void
    {
        if ($condition !== false) {
            $holder['on_job_execute'] = ['condition' => $condition];
        }
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function payload(string $name, array $config): array
    {
        return [
            'name' => $name,
            'id_action_trigger_types' => $this->triggerTypeId,
            'id_data_tables' => $this->dataTableId,
            'config' => $config,
        ];
    }

    private function findAction(string $name): ?Action
    {
        $em = $this->entityManager();
        $em->clear();
        $action = $em->getRepository(Action::class)->findOneBy(['name' => $name]);

        return $action instanceof Action ? $action : null;
    }
}
