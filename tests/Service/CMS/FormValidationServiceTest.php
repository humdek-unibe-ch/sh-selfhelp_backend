<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS;

use App\Exception\ServiceException;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\FormList\FormListGuard;
use App\Service\CMS\FormValidationService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service-layer coverage for {@see FormValidationService::authorize()} on the
 * open-access (guest) path. Guest vs signed-in validation parity is proven at
 * the HTTP layer in FormControllerTest (F02).
 */
final class FormValidationServiceTest extends QaKernelTestCase
{
    private FormValidationService $service;
    private PageSectionFactory $pages;

    private const UNKNOWN_ID = 99_000_111;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->service(FormValidationService::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    public function testAuthorizeAcceptsOpenPageWithLinkedFormSection(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_fvs_open', openAccess: true);

        $scope = $this->service->authorize(FormListGuard::OP_CREATE, (int) $page->getId(), (int) $section->getId());

        self::assertSame($page->getId(), $scope->page->getId());
        self::assertSame($section->getId(), $scope->section->getId());
    }

    public function testAuthorizeRejectsNonOpenPageForGuest(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_fvs_closed', openAccess: false);

        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(Response::HTTP_FORBIDDEN);
        $this->service->authorize(FormListGuard::OP_CREATE, (int) $page->getId(), (int) $section->getId());
    }

    public function testAuthorizeRejectsUnknownPage(): void
    {
        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(Response::HTTP_NOT_FOUND);
        $this->service->authorize(FormListGuard::OP_CREATE, self::UNKNOWN_ID, self::UNKNOWN_ID);
    }

    public function testAuthorizeRejectsSectionNotBelongingToPage(): void
    {
        $page = $this->pages->createPage('qa_fvs_orphan_page', openAccess: true);
        $orphan = $this->pages->createSection('qa_fvs_orphan_section', 'form-record');

        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(Response::HTTP_FORBIDDEN);
        $this->service->authorize(FormListGuard::OP_CREATE, (int) $page->getId(), (int) $orphan->getId());
    }

    public function testAuthorizeRejectsNonFormSection(): void
    {
        $page = $this->pages->createPage('qa_fvs_nonform_page', openAccess: true);
        $section = $this->pages->createSection('qa_fvs_nonform_section', 'container');
        $this->pages->linkSectionToPage($page, $section, 10);

        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(Response::HTTP_BAD_REQUEST);
        $this->service->authorize(FormListGuard::OP_CREATE, (int) $page->getId(), (int) $section->getId());
    }

    public function testSubmissionValidationRejectsUnknownPageBeforeAcl(): void
    {
        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(Response::HTTP_NOT_FOUND);
        $this->service->authorize(FormListGuard::OP_CREATE, self::UNKNOWN_ID, self::UNKNOWN_ID);
    }

    public function testConditionUsesRequestLanguage(): void
    {
        $row = ['section_name' => 'qa_fvs_language', 'condition' => '{"==":[{"var":"language"},2]}'];
        $requests = $this->service(RequestStack::class);
        $requests->push(Request::create('/cms-api/v1/forms/submit?language_id=2', 'POST'));
        try {
            self::assertTrue($this->service->conditionHolds($row), 'The guest submits in language 2: the condition on language 2 holds.');
            self::assertFalse($this->service->conditionHolds($row, 1), 'An explicit language wins over the request.');
        } finally {
            $requests->pop();
        }
        $requests->push(Request::create('/cms-api/v1/forms/submit?language_id=1', 'POST'));
        try {
            self::assertFalse($this->service->conditionHolds($row), 'The same condition fails for a submit in language 1.');
        } finally {
            $requests->pop();
        }
    }

    public function testASubmitInTheLanguageThatHidesTheFormIsRefused(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_fvs_lang_form', openAccess: true);
        $this->pages->setSectionField($section, 'condition', '{"==":[{"var":"language"},2]}');
        $requests = $this->service(RequestStack::class);

        $requests->push(Request::create('/cms-api/v1/forms/submit?language_id=1', 'POST'));
        try {
            $this->service->authorize(FormListGuard::OP_CREATE, (int) $page->getId(), (int) $section->getId());
            self::fail('The form is hidden in language 1: its submit must be refused.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_FORBIDDEN, $e->getCode());
            self::assertSame('form_not_available', $e->getMessage());
        } finally {
            $requests->pop();
        }

        $requests->push(Request::create('/cms-api/v1/forms/submit?language_id=2', 'POST'));
        try {
            $scope = $this->service->authorize(FormListGuard::OP_CREATE, (int) $page->getId(), (int) $section->getId());
            self::assertSame($section->getId(), $scope->section->getId(), 'Shown in language 2, so accepted in language 2.');
        } finally {
            $requests->pop();
        }
    }

    public function testDeletionValidationRejectsUnknownPageBeforeAcl(): void
    {
        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(Response::HTTP_NOT_FOUND);
        $this->service->authorize(FormListGuard::OP_DELETE, self::UNKNOWN_ID, self::UNKNOWN_ID);
    }
}
