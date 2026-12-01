<?php

declare(strict_types=1);

namespace OxPHP\Runtime\Tests\Unit\Internal\Symfony;

use OxPHP\Runtime\Internal\Fiber\RequestScopes;
use OxPHP\Runtime\Internal\Symfony\FiberScopedRequestContext;
use OxPHP\Runtime\Tests\Stub\RequestFiber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RequestContext;

final class FiberScopedRequestContextTest extends TestCase
{
    protected function setUp(): void
    {
        RequestScopes::resetForTests();
    }

    protected function tearDown(): void
    {
        RequestScopes::resetForTests();
    }

    public function test_each_request_starts_from_the_configured_template(): void
    {
        $context = new FiberScopedRequestContext(new RequestContext('/base', 'GET', 'example.com', 'https'));

        $request = RequestFiber::start(static fn (): array => [$context->getHost(), $context->getBaseUrl(), $context->getScheme()]);

        self::assertSame(['example.com', '/base', 'https'], $request->result());
    }

    public function test_building_the_scoped_context_leaves_the_template_values_in_the_shared_scope(): void
    {
        $template = new RequestContext('/base', 'GET', 'example.com', 'https');
        $context = new FiberScopedRequestContext($template);

        self::assertSame('example.com', $context->getHost());
        self::assertSame('/base', $context->getBaseUrl());
        self::assertSame('https', $context->getScheme());
        self::assertSame(443, $context->getHttpsPort());
    }

    public function test_a_request_never_writes_to_the_template(): void
    {
        $template = new RequestContext('/base', 'GET', 'example.com', 'https');
        $context = new FiberScopedRequestContext($template);

        RequestFiber::start(static function () use ($context): void {
            $context->setHost('changed.test');
            $context->setParameter('_locale', 'ru');
        });

        self::assertSame('example.com', $template->getHost());
        self::assertFalse($template->hasParameter('_locale'));
    }

    public function test_overlapping_requests_keep_their_own_context(): void
    {
        $context = new FiberScopedRequestContext(new RequestContext());

        $a = RequestFiber::start(static function () use ($context): array {
            $context->fromRequest(Request::create('http://a.test/x'));
            $context->setParameter('_locale', 'en');
            \Fiber::suspend();

            // Read through the service again, now that request B has entered.
            return [$context->getHost(), $context->getScheme(), $context->getParameter('_locale')];
        });

        $b = RequestFiber::start(static function () use ($context): array {
            $context->fromRequest(Request::create('https://b.test/y'));
            $context->setParameter('_locale', 'ru');
            \Fiber::suspend();

            return [$context->getHost(), $context->getScheme(), $context->getParameter('_locale')];
        });

        $a->resume();
        $b->resume();

        self::assertSame(['a.test', 'http', 'en'], $a->result());
        self::assertSame(['b.test', 'https', 'ru'], $b->result());
    }

    public function test_fluent_setters_return_the_scoped_context(): void
    {
        $context = new FiberScopedRequestContext(new RequestContext());

        self::assertSame($context, $context->setHost('h'));
        self::assertSame($context, $context->fromRequest(Request::create('http://c.test/z')));
        self::assertSame($context, $context->setParameter('k', 'v'));
        self::assertSame('c.test', $context->getHost());
    }

    public function test_a_clone_keeps_the_state_and_is_independent_outside_worker_mode(): void
    {
        $context = new FiberScopedRequestContext(new RequestContext('/base', 'GET', 'example.com', 'https'));

        self::assertSame(self::expectedAfterClone(), self::cloneAndMutate($context));
    }

    public function test_a_clone_keeps_the_state_and_is_independent_inside_a_request_scope(): void
    {
        $context = new FiberScopedRequestContext(new RequestContext('/base', 'GET', 'example.com', 'https'));

        $inRequest = RequestFiber::start(static fn (): array => self::cloneAndMutate($context));

        self::assertSame(self::expectedAfterClone(), $inRequest->result());
    }

    public function test_run_with_applies_its_values_to_the_callers_request_only_and_restores_them(): void
    {
        self::requireRunWith();

        $context = new FiberScopedRequestContext(new RequestContext('/base', 'GET', 'example.com', 'https'));

        // Request A suspends inside the callback, while its temporary host is applied.
        $a = RequestFiber::start(static function () use ($context): array {
            $during = $context->runWith(static function () use ($context): array {
                \Fiber::suspend();

                // Read through the service again, now that request B has come and gone.
                return [$context->getHost(), $context->getParameter('_locale')];
            }, host: 'a.test', parameters: ['_locale' => 'ru']);

            return [$during, [$context->getHost(), $context->hasParameter('_locale')]];
        });

        $b = RequestFiber::start(static fn (): array => [$context->getHost(), $context->hasParameter('_locale')]);

        $a->resume();

        self::assertSame(['example.com', false], $b->result(), 'Request B must not see the values request A applied.');
        self::assertSame([['a.test', 'ru'], ['example.com', false]], $a->result());
    }

    public function test_run_with_returns_the_callback_result_outside_worker_mode(): void
    {
        self::requireRunWith();

        $context = new FiberScopedRequestContext(new RequestContext('/base', 'GET', 'example.com', 'https'));

        self::assertSame('a.test', $context->runWith(static fn (): string => $context->getHost(), host: 'a.test'));
        self::assertSame('example.com', $context->getHost());
    }

    public function test_run_with_restores_the_callers_request_when_the_callback_throws(): void
    {
        self::requireRunWith();

        $context = new FiberScopedRequestContext(new RequestContext('/base', 'GET', 'example.com', 'https'));
        $failure = new \RuntimeException('callback failed');

        // Request A suspends inside the callback, then throws once request B has come and gone.
        $a = RequestFiber::start(static function () use ($context, $failure): array {
            try {
                $context->runWith(static function () use ($failure): never {
                    \Fiber::suspend();

                    throw $failure;
                }, host: 'a.test', parameters: ['_locale' => 'ru']);
            } catch (\RuntimeException $caught) {
                return [$caught, $context->getHost(), $context->hasParameter('_locale')];
            }

            return [];
        });

        $b = RequestFiber::start(static fn (): string => $context->getHost());

        $a->resume();

        self::assertSame('example.com', $b->result(), 'Request B must not see the values request A applied.');
        self::assertSame([$failure, 'example.com', false], $a->result(), "The throw reaches the caller, and A's own context is restored.");
    }

    private static function requireRunWith(): void
    {
        if (!\method_exists(RequestContext::class, 'runWith')) {
            self::markTestSkipped('RequestContext::runWith() exists from symfony/routing 8.2.');
        }
    }

    /**
     * Mirrors `UrlMatcher`: `(clone $context)->fromRequest($request)` on a context that
     * already holds the current request's state.
     *
     * @return array<string, mixed>
     */
    private static function cloneAndMutate(FiberScopedRequestContext $context): array
    {
        $context->setHost('orig.test');
        $context->setParameter('_locale', 'en');

        $clone = clone $context;

        $seenByClone = [$clone->getHost(), $clone->getParameter('_locale')];

        $clone->fromRequest(Request::create('http://clone.test/p'));
        $clone->setParameter('_locale', 'ru');

        return [
            'clone before' => $seenByClone,
            'clone after' => [$clone->getHost(), $clone->getScheme(), $clone->getParameter('_locale')],
            'original after' => [$context->getHost(), $context->getScheme(), $context->getParameter('_locale')],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function expectedAfterClone(): array
    {
        return [
            'clone before' => ['orig.test', 'en'],
            'clone after' => ['clone.test', 'http', 'ru'],
            'original after' => ['orig.test', 'https', 'en'],
        ];
    }
}
