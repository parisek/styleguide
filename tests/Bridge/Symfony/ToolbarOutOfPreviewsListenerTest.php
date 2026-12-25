<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests\Bridge\Symfony;

use Parisek\Styleguide\Bridge\Symfony\EventListener\ToolbarOutOfPreviewsListener;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\WebProfilerBundle\EventListener\WebDebugToolbarListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\ProfilerListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The listener follows the mount path it is given, so it needs no change
 * when the mount becomes configurable.
 */
final class ToolbarOutOfPreviewsListenerTest extends TestCase
{
    #[Test]
    public function it_strips_the_token_under_the_given_mount(): void
    {
        $response = $this->respond(new ToolbarOutOfPreviewsListener('/catalogue'), '/catalogue/render/component/card');

        self::assertFalse($response->headers->has('X-Debug-Token'));
        self::assertFalse($response->headers->has('X-Debug-Token-Link'));
    }

    #[Test]
    public function it_leaves_the_shell_and_other_mounts_alone(): void
    {
        $listener = new ToolbarOutOfPreviewsListener('/catalogue');

        self::assertTrue($this->respond($listener, '/catalogue/')->headers->has('X-Debug-Token'));
        self::assertTrue($this->respond($listener, '/styleguide/render/component/card')->headers->has('X-Debug-Token'));
    }

    #[Test]
    public function a_trailing_slash_on_the_mount_changes_nothing(): void
    {
        $response = $this->respond(new ToolbarOutOfPreviewsListener('/styleguide/'), '/styleguide/render/component/card');

        self::assertFalse($response->headers->has('X-Debug-Token'));
    }

    /**
     * Both priorities belong to Symfony and have moved together once (8.1), so
     * the test reads them from the installed version.
     */
    #[Test]
    public function it_runs_between_the_profiler_and_the_toolbar(): void
    {
        $profiler = $this->responsePriority(ProfilerListener::getSubscribedEvents(), 'onKernelResponse');
        $toolbar = $this->responsePriority(WebDebugToolbarListener::getSubscribedEvents(), 'onKernelResponse');

        self::assertLessThan($profiler, ToolbarOutOfPreviewsListener::priority());
        self::assertGreaterThan($toolbar, ToolbarOutOfPreviewsListener::priority());
    }

    /**
     * One subscription is `[method, priority]`, several are a list of those.
     * Symfony 8.2 writes them with the keys `method` and `priority`.
     *
     * @param array<string, mixed> $events
     */
    private function responsePriority(array $events, string $method): int
    {
        $subscriptions = $events[KernelEvents::RESPONSE];
        self::assertIsArray($subscriptions);

        foreach (is_array($subscriptions[0] ?? null) ? $subscriptions : [$subscriptions] as $subscription) {
            if (($subscription['method'] ?? $subscription[0]) === $method) {
                return $subscription['priority'] ?? $subscription[1] ?? 0;
            }
        }

        self::fail(sprintf('No %s() subscription for the response.', $method));
    }

    private function respond(ToolbarOutOfPreviewsListener $listener, string $path): Response
    {
        $response = new Response('<html><body></body></html>');
        $response->headers->set('X-Debug-Token', 'abc');
        $response->headers->set('X-Debug-Token-Link', '/_profiler/abc');

        $listener(new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create($path),
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));

        return $response;
    }
}
