<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Text;

use App\Entity\Language;
use App\Entity\User;
use App\Http\RequestContext;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\UserContextAwareService;
use App\Service\Text\RequestLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The one language chain of a request (P3 step 2): explicit, then the `language_id` query, then the user's language,
 * then the effective default.
 */
final class RequestLanguageTest extends TestCase
{
    public function testExplicitWins(): void
    {
        self::assertSame(5, $this->resolver(2, 3)->languageId(5));
    }

    /**
     * @return iterable<string, array{?int, ?int, int}>
     */
    public static function chainCases(): iterable
    {
        yield 'the requested language comes first' => [2, 3, 2];
        yield 'then the language of the signed-in user' => [null, 3, 3];
        yield 'then the effective default' => [null, null, 1];
    }

    #[DataProvider('chainCases')]
    public function testQueryThenUserThenDefault(?int $requested, ?int $userLanguage, int $expected): void
    {
        self::assertSame($expected, $this->resolver($requested, $userLanguage)->languageId(null));
    }

    private function resolver(?int $requested, ?int $userLanguage): RequestLanguage
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/cms-api/v1/pages/1', 'GET', $requested === null ? [] : ['language_id' => (string) $requested]));

        $user = null;
        if ($userLanguage !== null) {
            $language = $this->createStub(Language::class);
            $language->method('getId')->willReturn($userLanguage);
            $user = $this->createStub(User::class);
            $user->method('getLanguage')->willReturn($language);
        }
        $users = $this->createStub(UserContextAwareService::class);
        $users->method('getCurrentUser')->willReturn($user);

        $translations = $this->createStub(TranslationResolver::class);
        $translations->method('effectiveDefaultLanguageId')->willReturn(1);

        return new RequestLanguage(new RequestContext($stack), $users, $translations);
    }
}
