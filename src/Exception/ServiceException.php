<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * Exception thrown by services with additional data and status code.
 *
 * The first argument is the answer's `error` code. A visitor message carries a key of the system text catalogue
 * ({@see self::keyed()}), resolved in the caller's language by the response layer; an admin message carries a fixed
 * English text ({@see self::withText()}). Without either the answer's `message` is the HTTP reason phrase.
 */
class ServiceException extends \Exception
{
    /** The shape of an `error` code: clients branch on it and never show it. */
    public const CODE_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    /** @var array<string, mixed>|null */
    private ?array $data;

    /** @var array<string, mixed> */
    private array $messageParams;

    /**
     * @param array<string, mixed>|null $data
     * @param array<string, mixed> $messageParams
     *
     * @throws \InvalidArgumentException when `$message` is not a code ({@see self::CODE_PATTERN})
     */
    public function __construct(
        string $message,
        int $code = Response::HTTP_BAD_REQUEST,
        ?array $data = null,
        private readonly ?string $messageKey = null,
        array $messageParams = [],
        private readonly ?string $text = null,
    ) {
        self::assertCode($message);
        parent::__construct($message, $code);
        $this->data = $data;
        $this->messageParams = $messageParams;
    }

    /**
     * A visitor message: `$messageKey` names a system text (`server.<area>.<name>`).
     *
     * @param array<string, mixed>|null $data
     * @param array<string, mixed> $messageParams
     */
    public static function keyed(string $error, string $messageKey, int $code = Response::HTTP_BAD_REQUEST, ?array $data = null, array $messageParams = []): self
    {
        return new self($error, $code, $data, $messageKey, $messageParams);
    }

    /**
     * An admin message: a fixed English text.
     *
     * @param array<string, mixed>|null $data
     */
    public static function withText(string $error, string $text, int $code = Response::HTTP_BAD_REQUEST, ?array $data = null): self
    {
        return new self($error, $code, $data, null, [], $text);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getData(): ?array
    {
        return $this->data;
    }

    public function getMessageKey(): ?string
    {
        return $this->messageKey;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMessageParams(): array
    {
        return $this->messageParams;
    }

    public function getText(): ?string
    {
        return $this->text;
    }

    /**
     * The admin text, else the code: for a log line, a CLI message or a problem list that shows the refusal
     * outside the answer envelope.
     */
    public function displayText(): string
    {
        return $this->text ?? $this->getMessage();
    }

    /**
     * @throws \InvalidArgumentException when `$error` is not a code ({@see self::CODE_PATTERN})
     */
    public static function assertCode(string $error): void
    {
        if (preg_match(self::CODE_PATTERN, $error) !== 1) {
            throw new \InvalidArgumentException(sprintf('A ServiceException carries a code, not a sentence: "%s"', $error));
        }
    }
}
