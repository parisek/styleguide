<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Bridge\Symfony\EventListener;

use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\ProfilerListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps the web debug toolbar out of component previews, and keeps the
 * profile.
 *
 * A preview is a complete HTML document served into an iframe, which is
 * exactly what the toolbar injects itself into. Left alone, it renders across
 * the bottom of every component in the catalogue and into every screenshot a
 * visual test takes.
 *
 * `Profiler::disable()` would stop the toolbar too, and it would throw away the
 * profile — and "which component render is slow" is the question a profiler
 * answers here. So only the injection stops: `ProfilerListener` sets
 * `X-Debug-Token`, `WebDebugToolbarListener` reads it later, and this listener
 * runs directly after the first of the two and removes it. The profile stays
 * browsable at `/_profiler`.
 *
 * Symfony 7 dropped `framework.profiler.matcher`, the configuration node that
 * used to say this, and no replacement accepts an exclusion.
 *
 * @internal registered by StyleguideKernel; not a consumer extension point
 */
final class ToolbarOutOfPreviewsListener
{
    private readonly string $renderPrefix;

    /**
     * @param string $baseUrl the catalogue's mount path, from the
     *                        `styleguide.base_url` container parameter
     */
    public function __construct(string $baseUrl)
    {
        $this->renderPrefix = rtrim($baseUrl, '/') . '/render/';
    }

    /**
     * One step after the installed `ProfilerListener`.
     *
     * Read from the listener, not written down as a number: Symfony 8.1 moved
     * the profiler from -100 to -1024 and the toolbar from -128 to -2048, and a
     * fixed priority between the old pair ran before both of the new one.
     */
    public static function priority(): int
    {
        $subscriptions = (array) (ProfilerListener::getSubscribedEvents()[KernelEvents::RESPONSE] ?? []);

        // One subscription is `[method, priority]`, several are a list of those.
        // Symfony 8.2 also accepts the keys `method` and `priority`.
        $isList = is_array($subscriptions[0] ?? null);
        foreach ($isList ? $subscriptions : [$subscriptions] as $subscription) {
            if (is_array($subscription) && ($subscription['method'] ?? $subscription[0] ?? null) === 'onKernelResponse') {
                return (int) ($subscription['priority'] ?? $subscription[1] ?? 0) - 1;
            }
        }

        throw new \LogicException(sprintf('%s has no onKernelResponse() subscription to follow.', ProfilerListener::class));
    }

    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        // The render route only. The SPA shell at /styleguide/ is a page on
        // which the toolbar is useful.
        if (!str_starts_with($event->getRequest()->getPathInfo(), $this->renderPrefix)) {
            return;
        }

        // X-Debug-Token-Link goes too. It is only ever set beside the token,
        // and a link to a toolbar that never renders reads as a bug in the
        // network panel.
        $event->getResponse()->headers->remove('X-Debug-Token');
        $event->getResponse()->headers->remove('X-Debug-Token-Link');
    }
}
