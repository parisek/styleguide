<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Bridge\Symfony;

use Parisek\Styleguide\Styleguide;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Builds one `Styleguide` per request, carrying that request's asset base.
 *
 * A container service cannot hold the value the catalogue needs. `templateUrl`
 * — the base every `iframe.css`, `iframe.js`, `iframe.fonts[]`, favicon and
 * logo path is rebased onto — is run truth: `Styleguide::RUN_TRUTH_KEYS`
 * forbids it in the YAML precisely because it is correct for exactly one
 * request. The bundle's DI extension runs when the container COMPILES, where
 * there is no request to read it from, so a service built there can only ever
 * carry an empty base.
 *
 * Empty is right for a host served from the domain root and wrong everywhere
 * else. A Symfony application serving a theme through a rewrite —
 * `/wp-content/themes/<theme>/static`, `/themes/custom/<theme>/static`, or
 * simply an install in a subdirectory — would have got asset URLs pointing at
 * the domain root with no way to correct them, because the bundle exposes no
 * key for it. That was the gap this class closes.
 *
 * Building per request costs one YAML parse and one Twig environment: about a
 * millisecond, measured, against roughly seven for the cheapest real request.
 * For a developer tool that is the right trade, and it removes the question of
 * shared mutable state from the bundle entirely — each request gets its own
 * instance, exactly as the library front controller has always done.
 */
final class StyleguideFactory
{
    /**
     * @param string|null $configPath one fixed `styleguide.yaml`, or null when a resolver picks it per request
     * @param list<\Twig\Extension\ExtensionInterface> $twigExtensions the host's Twig extensions for the catalogue's own Twig
     * @param StyleguideConfigResolverInterface|null $resolver picks the config file per request
     * @param StyleguideAssetBaseResolverInterface|null $assetBaseResolver gives the asset base per request; a new optional parameter always goes LAST, so the positional order of earlier releases holds
     */
    public function __construct(
        private readonly ?string $configPath,
        private readonly array $twigExtensions = [],
        private readonly ?StyleguideConfigResolverInterface $resolver = null,
        private readonly ?StyleguideAssetBaseResolverInterface $assetBaseResolver = null,
    ) {
        if (($configPath === null) === ($resolver === null)) {
            throw new \LogicException('StyleguideFactory needs exactly one of a config path and a config resolver.');
        }
    }

    /**
     * @param string $assetBase The consumer's asset base for this request —
     *        Symfony's `Request::getBasePath()`, which is the framework's
     *        equivalent of the front controller's
     *        `rtrim(dirname($_SERVER['SCRIPT_NAME']), '/')`. Verified equal
     *        across four deployment shapes in `BundleTest`.
     *        An asset base resolver, when set, may replace it.
     * @param Request|null $request the request the resolvers read; required when either resolver is set
     */
    public function forRequest(string $assetBase, ?Request $request = null): Styleguide
    {
        // The config resolver first: an asset base resolver may read state the
        // config resolver set for this request (which catalogue it picked).
        $configPath = $this->configPath ?? $this->resolve($request);
        $assetBase = $this->assetBase($assetBase, $request);

        // Passed through $overrides, the ONLY route run truth may travel by.
        // twig_context merges key by key, so the project's own homeUrl,
        // frontPageUrl and langcode from the YAML survive alongside it.
        $overrides = ['twig_context' => ['templateUrl' => $assetBase]];
        if ($this->twigExtensions !== []) {
            $overrides['twig_extensions'] = $this->twigExtensions;
        }

        return Styleguide::fromYaml($configPath, $overrides);
    }

    /**
     * Asks the resolver, every time: the next request may be another catalogue,
     * so nothing is kept.
     */
    private function resolve(?Request $request): string
    {
        if ($this->resolver === null || $request === null) {
            throw new \LogicException('A config resolver needs the request.');
        }

        try {
            $path = $this->resolver->resolve($request);
        } catch (NotFoundHttpException) {
            // A fixed message: the resolver's own may carry the host or a path,
            // and neither belongs in a response.
            throw new NotFoundHttpException('No catalogue answers this request.');
        }

        if ($path === '' || !is_file($path) || !is_readable($path)) {
            throw new \RuntimeException(sprintf(
                'styleguide.config_resolver: %s returned "%s", which is not a readable file.',
                $this->resolver::class,
                $path,
            ));
        }

        return $path;
    }

    /**
     * The host's base for this request, or the computed one when the host has
     * no asset base resolver or its resolver returns null.
     *
     * The value is checked, not trusted to be a path: it becomes `templateUrl`
     * in every fixture and the prefix of every rebased asset URL. A typo such
     * as `build/alpha` would make each of them relative to the page, and a
     * scheme other than http(s) has no place in a `src` or `href`.
     */
    private function assetBase(string $computed, ?Request $request): string
    {
        if ($this->assetBaseResolver === null) {
            return $computed;
        }

        if ($request === null) {
            throw new \LogicException('An asset base resolver needs the request.');
        }

        $base = $this->assetBaseResolver->assetBase($request);
        if ($base === null) {
            return $computed;
        }

        // Checked before the trailing `/` goes: `///` would trim to `''`.
        $protocolRelative = str_starts_with($base, '//');
        $base = rtrim($base, '/');
        if ($base === '' && !$protocolRelative) {
            return '';
        }

        $rootRelative = str_starts_with($base, '/') && !str_starts_with($base, '//');
        $absolute = self::isHttpUrl($base);
        // `?` and `#` would put every appended asset path into a query or a
        // fragment, and a `.` or `..` segment would leave the base folder.
        $badCharacter = preg_match('/[\x00-\x20\x7f"\'<>\\\\?#]/', $base) === 1;
        // A browser also reads `%2e` as a dot in a path segment.
        $dotSegment = preg_match('#/(\.|%2e){1,2}(/|$)#i', $base) === 1;
        if ((!$rootRelative && !$absolute) || $badCharacter || $dotSegment) {
            throw new \RuntimeException(sprintf(
                'styleguide.asset_base_resolver: %s returned "%s". An asset base is "", a root-relative path or an http(s) URL, without spaces, quotes, angle brackets, a query, a fragment or a dot segment.',
                $this->assetBaseResolver::class,
                $base,
            ));
        }

        return $base;
    }

    /**
     * An `http(s)` URL with a DNS host name and an optional port 1–65535: no
     * user info, no empty label, no label that starts or ends with `-`, no IP
     * literal in brackets. The path is checked by the caller.
     */
    private static function isHttpUrl(string $base): bool
    {
        if (preg_match('#^https?://([^/:]+)(?::([0-9]{1,5}))?(?:/|$)#i', $base, $match) !== 1) {
            return false;
        }

        if (isset($match[2]) && ((int) $match[2] < 1 || (int) $match[2] > 65535)) {
            return false;
        }

        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

        return preg_match('/^' . $label . '(?:\\.' . $label . ')*$/i', $match[1]) === 1;
    }
}
