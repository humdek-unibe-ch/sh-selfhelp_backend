<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\EventListener;

use App\EventListener\ApiExceptionListener;
use App\Exception\RequestValidationException;
use App\Exception\ServiceException;
use App\Service\Core\ApiResponseFormatter;
use App\Service\Text\MessageText;
use App\Service\Text\TextStore;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Coverage for {@see ApiExceptionListener} — the listener that turns every
 * uncaught exception on a `/cms-api/` route into the canonical JSON error
 * envelope with the right HTTP status (plan Phase 7: "canonical exception
 * envelopes"). Driven through the real listener + real ApiResponseFormatter so
 * the envelope shape is the production one.
 */
final class ApiExceptionListenerTest extends QaKernelTestCase
{
    private const GERMAN = 1;

    private ApiExceptionListener $listener;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listener = $this->service(ApiExceptionListener::class);
    }

    public function testServiceExceptionMapsToItsHttpStatus(): void
    {
        $response = $this->handle(ServiceException::withText('resource_gone', 'Resource gone', Response::HTTP_NOT_FOUND));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $envelope = $this->decode($response);
        self::assertSame(Response::HTTP_NOT_FOUND, $envelope['status']);
        self::assertSame('resource_gone', $envelope['error']);
        self::assertSame('Resource gone', $envelope['message']);
    }

    public function testServiceExceptionWithInvalidCodeFallsBackTo500(): void
    {
        // code 0 is not a valid HTTP status -> must be coerced to 500.
        $response = $this->handle(new ServiceException('broken', 0));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }

    public function testRequestValidationExceptionMapsTo400WithValidationField(): void
    {
        $exception = new RequestValidationException(
            ['The property qa_field is required'],
            'requests/qa/example',
            ['qa_field' => null],
        );

        $response = $this->handle($exception);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $envelope = $this->decode($response);
        self::assertArrayHasKey('validation', $envelope, 'Validation errors must be exposed in their own field.');
        self::assertSame('requests/qa/example', $this->asArray($envelope['validation'])['schema'] ?? null);
    }

    public function testInvalidArgumentExceptionMapsTo400(): void
    {
        $response = $this->handle(new \InvalidArgumentException('Bad JSON'));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $envelope = $this->decode($response);
        self::assertSame(ApiResponseFormatter::ERROR_INVALID_ARGUMENT, $envelope['error']);
        self::assertSame('Bad JSON', $envelope['message']);
    }

    public function testHttpExceptionPreservesItsStatus(): void
    {
        $response = $this->handle(new NotFoundHttpException('Nope'));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $envelope = $this->decode($response);
        self::assertSame('not_found', $envelope['error']);
        self::assertSame('Nope', $envelope['message']);
    }

    public function testHttpExceptionWithoutCodeOfItsOwnAnswersHttpStatusCode(): void
    {
        $response = $this->handle(new HttpException(Response::HTTP_I_AM_A_TEAPOT));

        self::assertSame(Response::HTTP_I_AM_A_TEAPOT, $response->getStatusCode());
        $envelope = $this->decode($response);
        self::assertSame('http_418', $envelope['error']);
        self::assertSame("I'm a teapot", $envelope['message']);
    }

    public function testGenericExceptionMapsTo500(): void
    {
        $response = $this->handle(new \RuntimeException('Kaboom'));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(ApiResponseFormatter::ERROR_INTERNAL, $this->decode($response)['error']);
    }

    public function testValidationFailure(): void
    {
        $request = Request::create('/cms-api/v1/auth/login', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

        $response = self::bootedKernel()->handle($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        $envelope = $this->decode($response);
        self::assertSame('request_invalid', $envelope['error']);
        self::assertSame('Request validation failed', $envelope['message']);
        self::assertArrayHasKey('validation', $envelope);
    }

    public function testUnknownRoute(): void
    {
        $response = self::bootedKernel()->handle(Request::create('/cms-api/v1/no-such-route'));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('not_found', $this->decode($response)['error']);
    }

    public function testUnexpectedErrorOutsideDebug(): void
    {
        if (self::bootedKernel()->isDebug()) {
            self::ensureKernelShutdown();
            self::bootKernel(['debug' => false]);
        }
        $request = Request::create('/cms-api/v1/qa-throwing-probe');
        // A controller set before routing is kept by the router listener: the request reaches it and it throws.
        // The name of a public route lets it pass the API security listener.
        $request->attributes->set('_route', 'auth_login_v1');
        $request->attributes->set('_controller', static function (): never {
            throw new \RuntimeException('secret');
        });

        $response = self::bootedKernel()->handle($request);

        self::assertFalse(self::bootedKernel()->isDebug());
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode(), (string) $response->getContent());
        $envelope = $this->decode($response);
        self::assertSame('internal_error', $envelope['error']);
        self::assertSame(ApiResponseFormatter::GENERIC_UNEXPECTED_ERROR, $envelope['message']);
        self::assertStringNotContainsString('secret', (string) $response->getContent());
    }

    public function testNonApiPathIsLeftUntouched(): void
    {
        $event = new ExceptionEvent(
            self::bootedKernel(),
            Request::create('/not-an-api-route'),
            HttpKernelInterface::MAIN_REQUEST,
            new ServiceException('ignored', Response::HTTP_NOT_FOUND),
        );

        $this->listener->onKernelException($event);

        self::assertNull($event->getResponse(), 'Non-API routes must not be wrapped by the API exception listener.');
    }

    public function testKeyedServiceExceptionIsResolved(): void
    {
        $this->service(TextStore::class)->write(TextStore::OWNER_SYSTEM, 0, 'server.auth.invalid_credentials', self::GERMAN, 'Ungültige Anmeldedaten');

        $response = $this->handle(
            ServiceException::keyed('invalid_credentials', 'server.auth.invalid_credentials', Response::HTTP_UNAUTHORIZED),
            ['language_id' => self::GERMAN],
        );

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $envelope = $this->decode($response);
        self::assertSame('invalid_credentials', $envelope['error']);
        self::assertSame('Ungültige Anmeldedaten', $envelope['message']);
        self::assertSame('server.auth.invalid_credentials', $this->asArray($envelope['meta'])['message_key']);
    }

    public function testUnkeyedServiceExceptionKeepsItsText(): void
    {
        $envelope = $this->decode($this->handle(new ServiceException('record_not_found', Response::HTTP_NOT_FOUND)));

        self::assertSame('record_not_found', $envelope['error']);
        self::assertSame('Not Found', $envelope['message']);
        $meta = $this->asArray($envelope['meta']);
        self::assertArrayHasKey('message_key', $meta);
        self::assertNull($meta['message_key']);
    }

    public function testMessageTextInDataIsResolved(): void
    {
        $this->service(TextStore::class)->write(TextStore::OWNER_SYSTEM, 0, 'server.form.required', self::GERMAN, 'Dieses Feld ist erforderlich.');

        $response = $this->handle(
            new ServiceException('invalid_form_data', Response::HTTP_BAD_REQUEST, [
                'errors' => [['rule' => 'required', 'message' => new MessageText('server.form.required')]],
            ]),
            ['language_id' => self::GERMAN],
        );

        $errors = array_values($this->asArray($this->asArray($this->decode($response)['data'])['errors']));
        $error = $this->asArray($errors[0] ?? null);
        self::assertSame('Dieses Feld ist erforderlich.', $error['message']);
        self::assertSame('required', $error['rule']);
    }

    /**
     * @param array<string, int|string> $query
     */
    private function handle(\Throwable $exception, array $query = []): Response
    {
        $request = Request::create('/cms-api/v1/admin/qa-listener-probe', 'GET', $query);
        $event = new ExceptionEvent(
            self::bootedKernel(),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );

        $requests = $this->service(RequestStack::class);
        $requests->push($request);
        try {
            $this->listener->onKernelException($event);
        } finally {
            $requests->pop();
        }
        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response, 'API exceptions must produce a JSON envelope.');

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        return $this->asArray(json_decode((string) $response->getContent(), true));
    }
}
