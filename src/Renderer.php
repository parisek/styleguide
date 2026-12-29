<?php

declare(strict_types=1);

namespace Parisek\Styleguide;

use Parisek\Styleguide\Http\Result;
use Twig\Environment;
use Twig\TwigFunction;

/**
 * @internal Implementation detail of `Styleguide::run()` dispatch path.
 *           Signature and behaviour can change in any minor release. The
 *           rendered output (HTML shape served at `/styleguide/render/...`)
 *           is loosely contractual via the URL surface in `docs/API.md`.
 *
 * Renders a single component or page into a full HTML document for iframe embedding.
 *
 * The HTML structure (`<!DOCTYPE>`, `<head>` with project CSS/JS/fonts, `<body>`)
 * lives in the package's `templates/render-cell.twig`. The component/page content
 * comes from the project's templates (loaded via the `@project` Twig namespace).
 *
 * @see render-cell.twig
 */
final class Renderer
{
    /**
     * Directory + slug of the component/page/doc CURRENTLY being rendered —
     * set by {@see renderInner()} immediately before each Twig render call,
     * read by {@see resolveStyleguideData()} (the `styleguide_data()` Twig
     * function implementation) at CALL time from inside the template being
     * rendered. `null` outside an active render: before the first render, if
     * `$templatesPath` was never configured, or AFTER the outermost render
     * has completed — {@see renderInner()} saves both in a local variable
     * before each render and restores that saved value (not `null`) in a
     * `finally` block once its Twig render call returns (or throws). This
     * makes RE-ENTRANT renders (an inner render triggered while an outer one
     * is still in progress on this same instance) correct: the outer
     * render's directory becomes active again once the inner one finishes,
     * rather than being wiped to `null`. A `styleguide_data()` call reaching
     * this class with no render active at all still resolves to `null` for
     * both, exactly as before.
     */
    private ?string $currentKind = null;
    private ?string $currentSlug = null;

    /** What a reader sees when a render fails and the detail is off. */
    private const HIDDEN_ERROR_MESSAGE = 'This entry cannot be shown.';

    private ?TemplateRoots $roots = null;

    private ?SidecarData $sidecarData = null;

    /**
     * @param array<string, mixed> $context
     * @param string|null $templatesPath
     *   Absolute path to the project's `templates_path` (mirrors the value
     *   passed to `Styleguide::__construct(['templates_path' => …])`).
     *   Required for `styleguide_data()` to resolve sidecar
     *   `styleguide.data.yaml` files on disk; `null` (the default, kept for
     *   backward compatibility with direct `new Renderer($twig, $context)`
     *   callers, e.g. existing unit tests) means `styleguide_data()` always
     *   throws — see {@see resolveStyleguideData()}.
     * @param \Parisek\Styleguide\Twig\StyleguideRuntime|null $twigRuntime
     *   The runtime that answers `styleguide_data()`. This `Renderer` announces
     *   itself to it around each render, so the function resolves against
     *   whichever fixture is rendering at CALL time.
     *
     *   `null` keeps direct `new Renderer($twig, $context)` callers working —
     *   the existing unit tests — and simply means nothing announces itself,
     *   exactly as `$templatesPath === null` already means.
     *
     *   This replaces a `styleguide_data` Twig function that `Renderer`
     *   registered on the environment itself, inside a try/catch that
     *   swallowed both a duplicate name AND "extensions already initialized".
     *   On a booted Symfony Twig service the second case meant the function
     *   silently never existed.
     * @param bool $showErrorDetail
     *   Whether the error box of a failed render shows the exception message.
     *   `Styleguide` passes its `show_source` rule (ADR-0006): off, the box
     *   says "This entry cannot be shown." and the message goes to
     *   `error_log()` with the entry id, because a Twig loader error lists
     *   the server's absolute template directories. `true` (the default, for
     *   direct `new Renderer(...)` callers) keeps the message in the box.
     */
    public function __construct(
        private Environment $twig,
        private array $context = [],
        string|TemplateRoots|null $templatesPath = null,
        private ?\Parisek\Styleguide\Twig\StyleguideRuntime $twigRuntime = null,
        private bool $showErrorDetail = true,
    ) {
        $this->roots = $templatesPath === null ? null : TemplateRoots::from($templatesPath);
        if ($twigRuntime === null) {
            $this->registerDataFunction();
        }
    }

    /**
     * Legacy registration for a `Renderer` built without a runtime.
     *
     * `Styleguide` always passes one, so this path is only reached by direct
     * `new Renderer($twig, $context)` callers — the existing unit tests, and
     * any consumer doing the same. Keeping it means this refactor changes
     * nothing for them.
     *
     * It carries the original defect with it on purpose: the `catch` swallows
     * a duplicate name AND "extensions already initialized", so on a locked
     * environment the function silently never exists. That is precisely what
     * the runtime path fixes; reproducing the old behaviour here is a
     * compatibility shim, not an endorsement. New code should pass a runtime.
     */
    private function registerDataFunction(): void
    {
        $renderer = $this;
        try {
            $this->twig->addFunction(new TwigFunction(
                'styleguide_data',
                static fn(?string $ref = null): array => $renderer->resolveStyleguideData($ref),
            ));
        } catch (\LogicException) {
            // See the docblock above.
        }
    }

    /**
     * `styleguide_data()` Twig function implementation: resolves `$ref` against
     * the fixture this `Renderer` is rendering. The grammar, the checks and the
     * errors live in {@see SidecarData::resolve()}, the same door a host uses.
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException When no fixture is rendering, and everything
     *         {@see SidecarData::resolve()} throws.
     *
     * @internal Reachable from StyleguideRuntime; widened from private for the
     *           Twig runtime. Not a consumer surface.
     */
    public function resolveStyleguideData(?string $ref = null): array
    {
        if ($this->roots === null || $this->currentKind === null || $this->currentSlug === null) {
            throw new \RuntimeException(
                'styleguide_data(): no active render context — this function can only be called '
                . 'while rendering a component/page/doc fixture (styleguide.twig / styleguide.<variant>.twig)',
            );
        }

        // The same form the catalogue was configured with: the form decides
        // the lookup (see SidecarData::__construct()).
        $this->sidecarData ??= new SidecarData(
            $this->roots->isLegacyString() ? $this->roots->first() : $this->roots->all(),
        );

        // The render context keeps its historical reading: `templateUrl` is
        // cast to a string, `homeUrl` counts only as a string.
        $homeUrl = $this->context['homeUrl'] ?? null;

        return $this->sidecarData->resolve(
            $ref,
            $this->currentKind . '/' . $this->currentSlug,
            (string) ($this->context['templateUrl'] ?? ''),
            is_string($homeUrl) ? $homeUrl : null,
        );
    }

    /**
     * Render a component / page / foundations view into a full HTML
     * document for iframe embedding.
     *
     * @param array{
     *   project?:array<string,mixed>,
     *   iframe?:array<string,mixed>,
     *   styleguide?:array<string,mixed>,
     *   component_name?:string,
     *   render?:string,
     *   body_class?:string,
     *   foundations_css_url?:string,
     *   foundations_js_url?:string,
     *   variant?:string,
     * } $config
     *   Resolved configuration from styleguide.yaml (project + iframe sections
     *   plus, for the foundations kind, the full yaml under `styleguide`).
     *   `variant`, when present and syntactically valid, is threaded into
     *   {@see self::renderInner()} to prefer a `styleguide.<variant>.twig`
     *   sibling over the default `styleguide.twig` — see that method for the
     *   full resolution order and fallback contract.
     * @param string $theme
     *   `'light'` or `'dark'` — stamps `class="dark"` + a matching
     *   `color-scheme` on the rendered `<html>`. Callers should route the
     *   raw (query-string-sourced) value through {@see Router::whitelistTheme()}
     *   first; this method re-coerces anyway as a defensive fallback.
     */
    public function render(string $kind, string $slug, array $config, string $langcode = 'en', string $theme = 'light'): Result
    {
        if (!in_array($kind, ['component', 'page', 'doc', 'foundations', 'icons'], true)) {
            return Result::html($this->render404($kind, $slug, $config), 404);
        }

        // Consumer asset base (`twig_context.templateUrl`) — '' standalone, the
        // theme static web path under WordPress / Drupal. Every consumer-supplied
        // asset path the package emits is rebased onto it via resolveAssetUrl()
        // so styleguide.yaml can keep short, docroot-agnostic paths. Resolved up
        // here (before renderBody) because the foundations body reads
        // styleguide.logo; the iframe css/js/fonts are rebased further down after
        // list-normalisation. The SPA shell favicon is rebased separately in
        // Styleguide::dispatchSpa (that path doesn't go through this renderer).
        $assetBase = (string) ($this->context['templateUrl'] ?? '');
        if (isset($config['project']['favicon']) && is_string($config['project']['favicon'])) {
            $config['project']['favicon'] = self::resolveAssetUrl($config['project']['favicon'], $assetBase);
        }
        if (isset($config['styleguide']['logo']) && is_array($config['styleguide']['logo'])) {
            foreach ($config['styleguide']['logo'] as $key => $entry) {
                if (is_array($entry) && isset($entry['src']) && is_string($entry['src'])) {
                    $config['styleguide']['logo'][$key]['src'] = self::resolveAssetUrl($entry['src'], $assetBase);
                }
            }
        }
        if (isset($config['styleguide']) && is_array($config['styleguide'])) {
            $config['styleguide'] = self::rebaseAuditAssets($config['styleguide'], $assetBase);
        }

        // 200 unless something below says otherwise. The status used to be a
        // side effect — `http_response_code()` called from inside this method
        // and from render404() — so a caller holding the returned HTML had no
        // way to know which status went with it. Now it travels WITH the body.
        $status = 200;

        try {
            $body = $this->renderBody($kind, $slug, $config);
            if ($body === null) {
                return Result::html($this->render404($kind, $slug, $config), 404);
            }
        } catch (\Throwable $e) {
            // A component/page that throws during render used to return HTTP 200
            // with error markup — a health check or CI smoke test polling
            // `/render/component/<id>` would see "success" for a broken
            // component. The error markup itself stays visible (still useful for
            // local dev — the whole point of NOT swallowing it into a generic
            // "something went wrong" page). Only the exception message is
            // withheld when the detail is off — see errorMarkup().
            $status = 500;
            $body = $this->errorMarkup($e, $kind, $slug);
        }

        // `iframe.css` / `iframe.fonts` accept a single URL string or a list of
        // URLs in styleguide.yaml. Normalise both to a list here so the template
        // (render-cell.twig) can simply loop. Backward compatible with the
        // historical shapes (`css: <string>`, `fonts: [<list>]`).
        $iframe = $config['iframe'] ?? [];
        if (!is_array($iframe)) {
            $iframe = [];
        }
        $iframe['css'] = self::normaliseStylesheets($iframe['css'] ?? []);
        $iframe['fonts'] = self::normaliseStylesheets($iframe['fonts'] ?? []);

        // Rebase relative iframe asset URLs onto the consumer's asset base
        // (`twig_context.templateUrl`) so `styleguide.yaml` can keep a short,
        // docroot-agnostic path like `/dist/css/style.css`. Standalone layouts
        // pass an empty templateUrl → URLs are returned untouched (the historical
        // behaviour); WordPress/Drupal pass the theme's static web path
        // (`/wp-content/themes/<theme>/static`) → the same `/dist/...` value
        // resolves to the real file instead of 404-ing at the domain root.
        // See self::resolveAssetUrl() for the (backward-compatible) rules.
        // ($assetBase computed once at the top of render().)
        $iframe['css'] = array_map(static fn(string $u): string => self::resolveAssetUrl($u, $assetBase), $iframe['css']);
        $iframe['fonts'] = array_map(static fn(string $u): string => self::resolveAssetUrl($u, $assetBase), $iframe['fonts']);
        if (isset($iframe['js']) && is_string($iframe['js']) && trim($iframe['js']) !== '') {
            $iframe['js'] = self::resolveAssetUrl($iframe['js'], $assetBase);
        }

        return Result::html($this->twig->render('render-cell.twig', [
            'kind' => $kind,
            'slug' => $slug,
            'langcode' => $langcode,
            // Callers other than Styleguide::dispatchRender() (notably tests,
            // and any future direct Renderer use) may pass an unwhitelisted
            // string — re-coerce defensively rather than trusting the caller,
            // same rationale as ComponentParser::normaliseRender().
            'theme' => $theme === 'dark' ? 'dark' : 'light',
            'project' => $config['project'] ?? [],
            'iframe' => $iframe,
            // The catalogue's mount path, for the standalone back-link and
            // the error relay's URL.
            'base_url' => \is_string($config['base_url'] ?? null) ? $config['base_url'] : MountPath::DEFAULT,
            'relay_version' => self::relayVersion(),
            'component' => [
                'id' => $slug,
                'name' => $config['component_name'] ?? $slug,
                // Re-normalise defensively: callers other than Styleguide.php
                // (notably tests) may pass an unvalidated string. ComponentParser
                // owns the canonical list, so we route the coercion through it.
                'render' => ComponentParser::normaliseRender($config['render'] ?? null),
                // Optional per-entry <body> class — merged after the global
                // `iframe.body_class` in render-cell.twig.
                'body_class' => $config['body_class'] ?? '',
            ],
            'body' => $body,
            'foundations_css_url' => $config['foundations_css_url'] ?? null,
            'foundations_js_url' => $config['foundations_js_url'] ?? null,
        ]), $status);
    }

    /**
     * Normalise an `iframe.css` / `iframe.fonts` value to a list of URL strings.
     *
     * Accepts a single URL string or a list of URLs (the two shapes allowed in
     * `styleguide.yaml`). Empty input becomes an empty list; non-string entries
     * and empty strings inside a list are dropped. Order is preserved.
     *
     * @return list<string>
     */
    public static function normaliseStylesheets(mixed $value): array
    {
        if (is_string($value)) {
            $value = trim($value) === '' ? [] : [$value];
        } elseif (!is_array($value)) {
            $value = [];
        }

        $urls = [];
        foreach ($value as $url) {
            // Drop non-strings (e.g. nested arrays) and blank / whitespace-only
            // entries so they never render an empty `<link href="">`.
            if (is_string($url) && trim($url) !== '') {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    /**
     * Rebase a single iframe asset URL (css / js / font stylesheet) onto the
     * consumer's asset base — the `twig_context.templateUrl` the styleguide
     * bootstrap derives from where its front controller lives:
     *   - standalone (static dir IS the docroot): templateUrl = ''  → no-op
     *   - WordPress:  '/wp-content/themes/<theme>/static'
     *   - Drupal:     '/themes/custom/<theme>/static'
     *
     * This lets `styleguide.yaml` keep a short, docroot-agnostic path
     * (`/dist/css/style.css`) that resolves correctly in every layout instead
     * of hardcoding the theme path per project.
     *
     * Backward compatible — left untouched when:
     *   - base is empty (standalone) — historical behaviour, byte-for-byte
     *   - the URL is external / protocol-relative / data: / an anchor
     *   - the URL is already under the base (a consumer that hardcoded the full
     *     theme path keeps working — no double prefix)
     */
    public static function resolveAssetUrl(string $url, string $base): string
    {
        $base = rtrim($base, '/');
        if ($base === '' || $url === '') {
            return $url;
        }
        // External (`https:`, `mailto:`…), protocol-relative (`//cdn…`),
        // `data:` URIs, and in-page anchors are never rebased.
        if (
            str_starts_with($url, '#')
            || str_starts_with($url, '//')
            || preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1
        ) {
            return $url;
        }
        // Already rooted under the asset base — don't double-prefix.
        if ($url === $base || str_starts_with($url, $base . '/')) {
            return $url;
        }
        // Root-relative or bare-relative project asset — rebase onto the base.
        return $base . '/' . ltrim($url, '/');
    }

    /**
     * Rebase the browser-facing asset paths inside `favicon_audit` /
     * `og_image_audit` onto the consumer asset base.
     *
     * {@see FaviconAudit} and {@see OgImageAudit} are pure filesystem
     * auditors — they resolve the yaml paths against `static_path` on disk
     * and echo the *yaml* value back out. That value is docroot-agnostic by
     * design (`/images/touch/favicon.svg`), so foundations.twig rendering it
     * straight into `<img src>` 404s on every consumer whose static dir is
     * not the docroot (WordPress: `/wp-content/themes/<theme>/static`).
     * Rebasing has to happen here, where `templateUrl` is known — pushing it
     * into the auditors would make them resolve one path for disk and a
     * different one for the browser.
     *
     * Two shapes, deliberately handled differently:
     *  - `favicon_audit.{tab_icon,touch_icon,maskable_icon}` are
     *    browser-only (the mockup `<img>`s) — rebased in place. The
     *    per-entry `entries[*].path` is NOT touched: the template prints it
     *    as a `<code>` echo of what the yaml says, and rebasing it would
     *    show the author a path they never wrote.
     *  - `og_image_audit.path` is dual-use (both `<img src>` and a `<code>`
     *    echo), so instead of mutating it a rebased `url` twin is added.
     *    Always set when `path` is a non-empty string, so the template can
     *    read `og_audit.url` unconditionally.
     *
     * @param array<string, mixed> $styleguide
     *
     * @return array<string, mixed>
     */
    private static function rebaseAuditAssets(array $styleguide, string $base): array
    {
        if (isset($styleguide['favicon_audit']) && is_array($styleguide['favicon_audit'])) {
            foreach (['tab_icon', 'touch_icon', 'maskable_icon'] as $key) {
                $value = $styleguide['favicon_audit'][$key] ?? null;
                if (is_string($value) && $value !== '') {
                    $styleguide['favicon_audit'][$key] = self::resolveAssetUrl($value, $base);
                }
            }
        }

        if (isset($styleguide['og_image_audit']) && is_array($styleguide['og_image_audit'])) {
            $path = $styleguide['og_image_audit']['path'] ?? null;
            if (is_string($path) && $path !== '') {
                $styleguide['og_image_audit']['url'] = self::resolveAssetUrl($path, $base);
            }
        }

        return $styleguide;
    }

    /**
     * Dispatch the inner body render by kind. Components / pages render the
     * project's own template; foundations renders the package-shipped
     * template against the full styleguide.yaml.
     * @param array<string, mixed> $config
     */
    private function renderBody(string $kind, string $slug, array $config): ?string
    {
        return match ($kind) {
            'component', 'page', 'doc' => $this->renderInner(
                $kind,
                $slug,
                is_string($config['variant'] ?? null) ? $config['variant'] : null,
            ),
            'foundations' => $this->twig->render('foundations.twig', [
                'styleguide' => $config['styleguide'] ?? [],
            ] + $this->context),
            'icons' => $this->twig->render('icons.twig', [
                'styleguide' => $config['styleguide'] ?? [],
            ] + $this->context),
            default => null,
        };
    }

    /**
     * Look up the actual component/page Twig template and render it with the
     * styleguide context.
     *
     * Resolution order: the requested variant sibling (only when `$variant`
     * is non-null AND syntactically valid) → the default `styleguide.twig`
     * demo file → the component's own `<slug>.twig`. Same convention as the
     * legacy TwigStyleguide renderer, extended with the variant preference
     * on top.
     *
     * The regex re-check is defensive, not redundant: `Renderer` is
     * unit-tested and can be called directly (bypassing `Router::
     * whitelistVariant()` entirely), so an invalid/malformed `$variant`
     * must never reach the candidate list — it degrades to exactly the
     * no-variant case, same as an unknown-but-well-formed id that has no
     * matching file. Either way a deleted/renamed/mistyped variant never
     * 404s a bookmarked deep link.
     *
     * `$currentKind`/`$currentSlug` are reset to `null` in a `finally` block
     * around the Twig render call — regardless of whether the render
     * succeeds or throws — so `styleguide_data()` can never reuse a STALE
     * "currently rendering" directory left over from a previous, already-
     * completed render. Without this reset, a direct `styleguide_data()`
     * invocation on the environment after `render()` has returned would
     * silently resolve the PREVIOUS render's sidecar instead of throwing
     * the "no active render context" `RuntimeException` a truly inactive
     * environment should produce.
     */
    /**
     * @internal For `Api\MarkupEndpoint`: the HTML one preview renders,
     *           without the iframe document around it. Null when the entry
     *           has no template.
     */
    public function renderMarkup(string $kind, string $slug, ?string $variant = null): ?string
    {
        return $this->renderInner($kind, $slug, $variant);
    }

    /**
     * @internal The files of an entry that can be its preview, best one first.
     *
     * @return list<string>
     */
    public static function entryFiles(string $slug, ?string $variant): array
    {
        $files = ['styleguide.twig', $slug . '.twig'];
        if ($variant !== null && preg_match('/^[a-z0-9-]+$/', $variant) === 1) {
            array_unshift($files, 'styleguide.' . $variant . '.twig');
        }

        return $files;
    }

    private function renderInner(string $kind, string $slug, ?string $variant = null): ?string
    {
        // Twig turns a backslash into a slash, so a slug could name another
        // entry. `renderObserved()` reaches this without the HTTP check.
        foreach (explode('/', $slug) as $segment) {
            if (!PathGuard::isPlainName($segment)) {
                return null;
            }
        }

        $loader = $this->twig->getLoader();
        $namespace = '@project/' . $kind . '/' . $slug;
        $ownerRoot = null;
        if ($this->roots !== null && !$this->roots->isSingle()) {
            // Entry-level ownership: look in the owning root's namespace only,
            // so a kit fixture can never stand in for a project entry that has
            // none. No owner, no entry.
            $ownerIndex = $this->roots->ownerIndex($kind, $slug);
            if ($ownerIndex === null) {
                return null;
            }
            $ownerRoot = $this->roots->all()[$ownerIndex];
            $namespace = '@' . TemplateRoots::rootNamespace($ownerIndex) . '/' . $kind . '/' . $slug;
        }

        foreach (self::entryFiles($slug, $variant) as $file) {
            $path = $namespace . '/' . $file;
            if ($loader->exists($path)) {
                // Overlay containment: the file Twig found must still sit
                // inside the owning root after realpath(), so a symlink from a
                // project into the kit cannot smuggle a kit file in as its own.
                if ($ownerRoot !== null) {
                    $found = $loader->getSourceContext($path)->getPath();
                    $realRoot = realpath($ownerRoot);
                    $realFound = $found === '' ? false : realpath($found);
                    if ($realRoot === false || $realFound === false
                        || !str_starts_with($realFound, $realRoot . DIRECTORY_SEPARATOR)) {
                        return null;
                    }
                }
                // Bind the "currently rendering" directory for
                // styleguide_data() BEFORE calling render() — the Twig
                // function reads $this->currentKind/$currentSlug at CALL
                // time from inside the template about to render.
                //
                // Save-and-restore, not reset-to-null: a render can be
                // RE-ENTRANT (e.g. `Styleguide::renderObserved()` invoked
                // again while an outer render is still in progress on this
                // same `Renderer` instance). Resetting to `null` in the
                // `finally` — instead of restoring whatever was active
                // before this call — would leave `styleguide_data()`
                // unable to resolve once the inner render returns and the
                // outer template keeps executing, even though an outer
                // render context genuinely is still active. Ordinary
                // (non-reentrant) exceptions unwind correctly either way;
                // this only changes behaviour for the nested case.
                $previousKind = $this->currentKind;
                $previousSlug = $this->currentSlug;
                $this->currentKind = $kind;
                $this->currentSlug = $slug;
                // Push onto the runtime's stack for the duration of the
                // render and pop in the same `finally` that restores the
                // pointers above. A stack, not a slot: renders nest, and two
                // Styleguide objects sharing one environment share the runtime
                // while owning different Renderers — a single slot let an inner
                // render by another Renderer clear the outer one on its way
                // out.
                $this->twigRuntime?->pushRenderer($this);
                try {
                    return $this->twig->render($path, $this->context);
                } finally {
                    $this->currentKind = $previousKind;
                    $this->currentSlug = $previousSlug;
                    $this->twigRuntime?->popRenderer();
                }
            }
        }

        return null;
    }

    /**
     * The 404 BODY. The status is the caller's to carry — it used to be set
     * here as a side effect, which is exactly what made it invisible.
     *
     * @param array<string, mixed> $config
     */
    private function render404(string $kind, string $slug, array $config): string
    {
        return $this->twig->render('styleguide-404.twig', [
            'kind' => $kind,
            'slug' => $slug,
            'project' => $config['project'] ?? [],
        ]);
    }

    /**
     * The error box of a failed render (ADR-0006).
     *
     * A Twig loader error lists every directory it searched, and those are
     * absolute paths of the server. With the detail off the box carries a
     * fixed sentence only, and the full message goes to the host's log with
     * the entry id. The status is the caller's and does not change.
     */
    private function errorMarkup(\Throwable $e, string $kind, string $slug): string
    {
        $box = '<div style="padding:20px;color:#dc2626;font-family:ui-monospace,monospace;border:1px solid #fecaca;background:#fef2f2;border-radius:4px">';

        if ($this->showErrorDetail) {
            return $box
                . '<strong>Render error:</strong><br>'
                . htmlspecialchars($e->getMessage())
                . '</div>';
        }

        error_log(sprintf('[parisek/styleguide] render of %s/%s failed: %s', $kind, $slug, $e->getMessage()));

        return $box . self::HIDDEN_ERROR_MESSAGE . '</div>';
    }

    /**
     * A short content hash of dist/render-relay.js for its `?v=`. The file's
     * name carries no hash (render-cell.twig must know it), so AssetServer
     * sends it with a one-hour cache; the query makes a package update reach
     * the previews at once. Empty when the file is missing (a broken build).
     *
     * Cached against the file's mtime and size, not for the process's life:
     * a long-running worker (FrankenPHP, a Symfony runtime) outlives a
     * package update or a rebuild in the symlinked development setup, and a
     * stale hash would keep browsers on the old relay for up to an hour.
     */
    private static function relayVersion(): string
    {
        static $key = null;
        static $version = '';
        $path = \dirname(__DIR__) . '/dist/render-relay.js';
        clearstatcache(false, $path);
        $stat = @stat($path);
        $now = \is_array($stat) ? $stat['mtime'] . ':' . $stat['size'] : 'missing';
        if ($now !== $key) {
            $key = $now;
            $hash = \is_array($stat) ? @md5_file($path) : false;
            $version = \is_string($hash) ? substr($hash, 0, 8) : '';
        }

        return $version;
    }
}
