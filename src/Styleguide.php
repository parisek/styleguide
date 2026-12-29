<?php

declare(strict_types=1);

namespace Parisek\Styleguide;

use Parisek\Styleguide\Twig\StyleguideRuntime;
use Parisek\Styleguide\Twig\StyleguideTwigExtension;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Extension\CoreExtension;
use Twig\Extension\EscaperExtension;
use Twig\Extension\OptimizerExtension;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\Loader\LoaderInterface;
use Twig\RuntimeLoader\FactoryRuntimeLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Public bootstrap entry for the styleguide.
 *
 * @api This class and its public methods (`__construct`, `run`, `renderObserved`,
 *      `inventory`, `componentDirectories`, `fromYaml`) are the only part of the
 *      PHP surface covered by SemVer. The config array shape passed to the
 *      constructor is part of the contract — see `docs/API.md` § PHP API. All
 *      other classes in `Parisek\Styleguide\*` (Router, Renderer, ComponentParser
 *      methods other than `RENDER_MODES`/`normaliseRender`, AssetServer,
 *      Placeholder, RenderObserver, Api\*) are `@internal` — refactor without
 *      bumping major is allowed.
 *
 * Usage in project's static/index.php:
 *
 *     (new \Parisek\Styleguide\Styleguide([
 *         'templates_path'  => __DIR__ . '/templates',
 *         'static_path'     => __DIR__,
 *         'config_yaml'     => __DIR__ . '/styleguide.yaml',
 *         'default_locale'  => 'cs',
 *     ]))->run();
 *
 * Or, once `styleguide.yaml` carries a `bootstrap:` section (see
 * {@see self::fromYaml()}), both the HTTP entry point and any CLI consumer can
 * share the exact same project config instead of restating it:
 *
 *     \Parisek\Styleguide\Styleguide::fromYaml(__DIR__ . '/styleguide.yaml', [
 *         'twig_context' => ['templateUrl' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/')],
 *     ])->run();
 *
 * `run()` inspects the request URI via {@see Router::parse()} and dispatches to:
 * - {@see AssetServer::serve()}      for /styleguide/assets/<path>
 * - {@see Renderer::render()}        for /styleguide/render/<kind>/<slug>
 * - {@see Api\*Endpoint::handle()}   for /styleguide/api/<endpoint>
 * - dist/index.html (SPA bootstrap)  for /styleguide and all view URLs
 *
 * If the request isn't a /styleguide/* URI, `run()` returns and the project's
 * own routing takes over.
 */
final class Styleguide
{
    /** @var array<string, mixed> */
    private array $config;
    /** @var array<string, mixed> */
    private array $yamlConfig;
    /** @var list<int>|null `viewports.compare`, validated; null when absent */
    private ?array $compareWidths;

    /** `pages.group_by`, validated; null when absent */
    private ?string $pagesGroupBy;

    /** `components.group_by`, validated; null when absent */
    private ?string $componentsGroupBy;
    /** `components.sections`, validated; null when absent */
    private ?ComponentSections $componentSections = null;
    /** `components.include`, validated; null when absent */
    private ?ComponentFilter $componentFilter = null;
    /** `pages.include`, validated; null when absent */
    private ?ComponentFilter $pageFilter = null;
    /** `highlight_source`, validated; true when absent */
    private bool $highlightSource;

    /** `source_url`, validated; null when absent */
    private ?string $sourceUrl;

    /** @var list<string> `source_views`, validated; the default set when absent */
    private array $sourceViews;

    /** `overview.default`, validated; 'foundations' when absent */
    private string $landing;

    /** @var list<string> `builtin_pages` switched off, validated; empty when absent */
    private array $disabledPages;

    /** The package's own pages `builtin_pages` can switch off. */
    private const BUILTIN_PAGES = ['foundations', 'icons', 'fields', 'overview', 'grid'];
    private Environment $twig;
    private TemplateRoots $roots;

    private ComponentParser $parser;
    private Renderer $renderer;
    private AssetServer $assetServer;
    private string $distRoot;
    private RenderObserver $observer;

    /**
     * Where the catalogue is served: `base_url`, normalised by
     * {@see MountPath::normalise()}, `/styleguide` by default. Every URL this
     * class produces or recognises reads it from here.
     */
    private string $mountPath;

    /**
     * Where this request's catalogue URLs start: the host's base path plus
     * the mount. Null outside a request. Saved and restored around
     * handle(), which a consumer's Twig callback may re-enter.
     */
    private ?string $publicBase = null;

    /**
     * Everything the bundled helpers need that a request can move. Built
     * before {@see registerBundledHelpers()} because the runtime loader it
     * installs closes over this property.
     */
    private StyleguideRuntime $twigRuntime;

    /**
     * Helpers the supplied environment refused, for any reason.
     *
     * @var array<string, string> helper name => Twig's own message
     */
    private array $refusedRegistrations = [];

    /** How many helpers the environment accepted. */
    private int $acceptedRegistrations = 0;

    /**
     * Function and filter names the host's own extensions define, read
     * before the package adds anything. A bundled helper of the same name is
     * not registered, so the host's version renders, as in production.
     *
     * @var array{functions: array<string, true>, filters: array<string, true>}
     */
    private array $hostHelperNames = ['functions' => [], 'filters' => []];

    /**
     * The extras the package registers itself when they are absent. Not host
     * definitions (specification R5.15).
     */
    private const PACKAGE_SIDE_EXTRAS = [
        \Parisek\Twig\TypographyExtension::class,
        \Parisek\Twig\AttributeExtension::class,
        \Twig\Extra\Intl\IntlExtension::class,
        \Twig\Extra\String\StringExtension::class,
        \Symfony\Bridge\Twig\Extension\DumpExtension::class,
    ];

    /**
     * Bundled helpers a host definition shadows, as `name()` or `|name`.
     * Read by {@see diagnostics()} for `styleguide doctor`.
     *
     * @var list<string>
     */
    private array $shadowedHelpers = [];

    /**
     * Environments this package has already registered its helpers on.
     *
     * Weak on purpose: an entry must never be the reason a consumer's
     * `Environment` stays alive. See {@see environmentRefusesEverything()}
     * for why remembering beats interrogating.
     *
     * @var \WeakMap<Environment, true>|null
     */
    private static ?\WeakMap $registeredEnvironments = null;

    /**
     * The shadowed helpers the first construction on an environment found.
     *
     * A later construction on the same environment sees its own earlier
     * registrations as refusals and cannot tell them from a host's
     * `addFunction()`. It reports this list instead.
     *
     * @var \WeakMap<Environment, list<string>>|null
     */
    private static ?\WeakMap $shadowedByEnvironment = null;

    /**
     * The host names the first construction on an environment skipped.
     *
     * @var \WeakMap<Environment, array{functions: array<string, true>, filters: array<string, true>}>|null
     */
    private static ?\WeakMap $hostNamesByEnvironment = null;

    /**
     * Non-null only when `translations_path` was supplied — discovers and
     * parses `.mo` catalogues on demand. See {@see \Parisek\Styleguide\Translation\TranslationCatalog}.
     */
    private ?\Parisek\Styleguide\Translation\TranslationCatalog $translationCatalog = null;
    /**
     * The locale a `render` request asked for via `?locale=`, resolved
     * against the discovered catalogues — read fresh, at call time, by the
     * `__()`/`_x()`/`_n()`/`_nx()` closures registered in
     * {@see registerBundledHelpers()}, exactly the way `default_locale` is
     * read fresh by the TypographyExtension resolver (see that method's
     * docblock for why that's safe: one `Styleguide` instance per HTTP
     * request). Defaults to `default_locale` — an absent `?locale=` renders
     * exactly as it did before this feature existed.
     */
    private string $requestLocale;
    /**
     * Names of the observation-carrying functions (`component_*`/`page_*`)
     * that lost their registration to something already present on the
     * supplied Twig environment — populated in {@see registerBundledHelpers()},
     * consumed by {@see renderObserved()} to refuse rather than silently
     * return an incomplete trace. Always empty for a package-built
     * environment (the `twig` config key omitted), since there is nothing
     * pre-registered to collide with.
     *
     * @var list<string>
     */
    private array $unobservableFunctions = [];

    /**
     * The single authoritative list of run-truth config keys — values true
     * only about THIS RUN (which process is rendering, over HTTP or CLI),
     * never about the project itself, and therefore forbidden inside a
     * `bootstrap:` YAML section ({@see self::fromYaml()}) even though every
     * one of them is a legal key on the array constructor above. This is the
     * ONE place this ENFORCEMENT is declared — {@see self::fromYaml()}
     * validates purely by walking this list, so adding a new run-truth key
     * (top-level or nested) means changing exactly two things: one entry
     * here, AND the matching entry in the prose enumeration at
     * `docs/API.md` § YAML schemas → `bootstrap:` (the **Forbidden keys**
     * paragraph — that paragraph is itself the single authoritative copy
     * within the docs; the other two mentions of this set elsewhere in
     * `docs/API.md`, plus the `CHANGELOG.md` entry that introduced
     * `fromYaml()`, point back at it instead of re-listing the keys, so
     * they need no edit). Nothing mechanically enforces the docs edit —
     * it is a manual, but deliberately small (one file, one paragraph),
     * companion step to this const. Forgetting to add a new key here means
     * it is silently treated as project-truth (accepted from YAML) rather
     * than silently forbidden — loud in the sense that a project that
     * meant to keep it run-truth would need to notice the acceptance, not
     * that omission itself throws.
     *
     * Entries are `bootstrap.*`-relative dotted paths: a bare name
     * (`'auth'`) checks a top-level `bootstrap` key; a dotted name
     * (`'twig_context.templateUrl'`) checks a key nested one level deep.
     * {@see self::assertNoRunTruthKeys()} walks each path generically, so a
     * nested entry needs no bespoke check the way `templateUrl` once did.
     *
     * Known limitation, not worth the cure: a `bootstrap:` mapping whose keys
     * are numeric (`{0: a, 1: b}`) is reported as a YAML sequence. Symfony's
     * parser produces the identical PHP array for that and for a real
     * sequence — `array_is_list()` cannot tell them apart because PHP does not
     * keep the distinction — so separating them would mean re-parsing the raw
     * YAML for a config nobody writes. The message is wrong; the rejection is
     * not.
     *
     * @var list<string>
     */
    private const RUN_TRUTH_KEYS = [
        'twig',
        'twig_options',
        'twig_extensions',
        'auth',
        'dist_path',
        'config_yaml',
        'twig_context.templateUrl',
    ];

    /**
     * @param array{
     *   templates_path: string|list<string>,
     *   static_path: string,
     *   config_yaml: string,
     *   default_locale?: string,
     *   base_url?: string,
     *   twig_context?: array<string,mixed>,
     *   twig?: Environment,
     *   twig_options?: array<string,mixed>,
     *   twig_extensions?: list<\Twig\Extension\ExtensionInterface>,
     *   typography_config?: string|null,
     *   namespaces?: array<string,string>,
     *   dist_path?: string,
     *   auth?: callable(array<string,mixed>):bool,
     *   translations_path?: string|null,
     *   source_locale?: string|null,
     *   autoescape?: bool,
     * } $config
     *
     * `dist_path` is @internal for tests only (points `dispatchSpa()` at a
     * throwaway fixture dist/ instead of the package's real built one — see
     * SpaConfigTest). Not part of the `@api`-covered config shape below;
     * consumers must never set it.
     *
     * If `twig` is provided, the package reuses the project's existing
     * environment — required when component templates depend on extensions /
     * functions / filters registered by the project (`component_*`, `_x()`,
     * `placeholder()`, `|resizer`, …). The package then layers its own
     * `templates/` directory and a `@project` namespace onto that environment's
     * loader, leaving everything else (filters, extensions) untouched.
     *
     * If `twig` is omitted, the package builds a pristine environment with
     * only the project's templates wired up — sufficient for unit tests and
     * for projects whose templates don't reach for extension-provided helpers.
     * The pristine env defaults to `cache: false`, `debug: true`,
     * `autoescape: false`. The first two mirror what every consumer wants
     * during local dev; the third matches the project-wide convention that
     * `|typography`, WYSIWYG content, and `|raw`-equivalent filters return
     * HTML that must NOT be re-escaped. Twig's own default of
     * `autoescape: 'html'` would mangle that markup on render, so the
     * package opts out at the env-construction layer rather than asking
     * every consumer to override it.
     *
     * `twig_extensions` is a list of Twig extension objects the package adds to
     * the environment it builds, for functions and globals the templates call
     * but the package does not define (`url()`, `build_url`). Run-truth, so
     * `$overrides` only. It cannot be combined with `twig`: register the
     * extensions on your own environment instead.
     *
     * Consumers that need different defaults (e.g. `cache: '/tmp/twig'` in
     * production, `autoescape: 'html'` for a project that opts back into
     * Twig's escaping) can pass `twig_options` — a map merged on top of the
     * three defaults. Only meaningful when `twig` is omitted; ignored when
     * a fully-built Environment is provided, since the package never
     * mutates options on a consumer-owned env.
     *
     * `autoescape: true` turns escaping on for the whole project: Twig's `html`
     * strategy on the package's own environment, and the `|typography` input,
     * which Twig's strategy does not reach. A template then marks HTML with
     * `|raw`. It is project-truth, so `bootstrap:` accepts it: a template is
     * written for one mode, whoever renders it. Cannot be combined with
     * `twig`, because the host owns that environment. An explicit
     * `twig_options.autoescape` still wins for Twig's strategy.
     *
     * Conventional namespaces are auto-registered when the matching directory
     * exists. Under `templates_path`: `@component` (`/component`), `@macro`
     * (`/macro`), `@page` (`/page`), `@static` (root). Under `static_path`:
     * `@icons` (`/images/icons`), `@images` (`/images`). Projects no longer
     * need to call `$loader->addPath(...)` for any of these. Anything else
     * (or non-standard image roots) goes into the `namespaces` config map as
     * `<name> => <absolute path>`.
     */
    public function __construct(array $config)
    {
        foreach (['templates_path', 'static_path', 'config_yaml'] as $key) {
            if (empty($config[$key])) {
                throw new \InvalidArgumentException("Styleguide: missing required config key '{$key}'");
            }
        }

        // `auth` gates every request (see `isAuthorized()`) — a typo'd or
        // wrong-shape value here (a string, an array missing `__invoke`, …)
        // must fail loudly at boot rather than silently falling back to
        // "allow everything" inside `isAuthorized()`'s `is_callable()` check.
        // Fail-open at request time on a misconfigured gate would be a
        // security bug masquerading as backward compatibility; failing here
        // instead surfaces it the moment the project boots, before it ever
        // serves a request.
        if (array_key_exists('auth', $config) && $config['auth'] !== null && !is_callable($config['auth'])) {
            throw new \InvalidArgumentException(
                "Styleguide: config key 'auth' must be null or callable(array<string,mixed>):bool",
            );
        }

        // `twig_extensions` extends the environment the package builds. A host
        // that passes its own `twig` already owns that environment, and the
        // package never mutates it, so the two keys cannot meet.
        if (($config['twig'] ?? null) !== null && ($config['twig_extensions'] ?? []) !== []) {
            throw new \InvalidArgumentException(
                "Styleguide: config key 'twig_extensions' cannot be combined with 'twig'. Register the extensions on your own environment.",
            );
        }

        if (array_key_exists('autoescape', $config) && !is_bool($config['autoescape'])) {
            throw new \InvalidArgumentException(sprintf(
                "Styleguide: config key 'autoescape' must be a boolean, got %s",
                get_debug_type($config['autoescape']),
            ));
        }

        // Refused, not ignored: a project that asks for escaping must not
        // believe it has it while its own environment runs without.
        if (($config['twig'] ?? null) !== null && ($config['autoescape'] ?? false)) {
            throw new \InvalidArgumentException(
                "Styleguide: config key 'autoescape' cannot be combined with 'twig'. Set the option on your own environment, and register its TypographyExtension with escape_input: true.",
            );
        }

        // The mount is validated here, not only in fromYaml(), so a
        // programmatic config gets the same refusal. An invalid value is an
        // error at boot: it decides which URLs this instance answers, and a
        // guess would serve the catalogue somewhere nobody expects.
        try {
            $this->mountPath = MountPath::normalise($config['base_url'] ?? MountPath::DEFAULT);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException("Styleguide: config key 'base_url': " . $e->getMessage(), 0, $e);
        }

        $this->config = $config + [
            'default_locale' => 'en',
            'base_url' => MountPath::DEFAULT,
            'twig_context' => [],
            'twig' => null,
            // Right-hand merged onto the package defaults inside
            // buildOwnTwig(), so a partial override (`['cache' => '...']`)
            // doesn't reset the other two flags.
            'twig_options' => [],
            // Path-only config — `typography.yml` lives in the project's
            // tree (each project has its own palette / fonts), and the
            // bundled TypographyExtension just points at it.
            'typography_config' => null,
            // Extra Twig namespaces for paths that live outside `templates_path`
            // (e.g. `images/`, `images/icons/`). Conventional subdirs of
            // `templates_path` (component/macro/page) are auto-discovered and
            // don't need to be listed here.
            'namespaces' => [],
            // Optional programmatic gate — callable(array $route): bool. Checked once
            // per request in dispatch(), before ANY handler (SPA/render/api/asset).
            // Null (the default) means "allow everything", i.e. today's behaviour —
            // fully backward compatible. See README § Bootstrap → Constructor config
            // for the recommended alternative (web-server-level HTTP Basic Auth) on
            // publicly reachable deployments.
            'auth' => null,
            // Absolute path to a directory of compiled `.mo` catalogues, one
            // per locale (`cs_CZ.mo`, `en_US.mo`, …). Null (the default)
            // means no real translator — `__()`/`_x()`/`_n()`/`_nx()` stay
            // the identity stubs, i.e. today's behaviour. See
            // `docs/superpowers/specs/2026-08-11-styleguide-language-switching-design.md`
            // in tailwind-base for the design this key implements.
            'translations_path' => null,
            // The language the msgids are written in. It never has a `.mo`
            // of its own, so without this the locale switcher could never
            // offer it and `?locale=` could never select it. Listed next to
            // the discovered catalogues and rendered with the msgids
            // unchanged. Only read when `translations_path` is set; null
            // opts out.
            'source_locale' => 'en_US',
            'autoescape' => false,
        ];

        // Load styleguide.yaml content config (favicon, iframe.css/js/fonts, etc.)
        $this->yamlConfig = is_file($config['config_yaml'])
            ? (array) Yaml::parseFile($config['config_yaml'])
            : [];
        $this->compareWidths = self::compareWidths($this->yamlConfig['viewports'] ?? null);
        $this->pagesGroupBy = self::pagesGroupBy($this->yamlConfig['pages'] ?? null);
        $this->componentsGroupBy = self::componentsGroupBy($this->yamlConfig['components'] ?? null);
        $this->componentSections = ComponentSections::fromConfig($this->yamlConfig['components'] ?? null);
        $this->componentFilter = ComponentFilter::fromConfig($this->yamlConfig['components'] ?? null);
        $this->pageFilter = ComponentFilter::fromConfig($this->yamlConfig['pages'] ?? null, 'page');
        $this->highlightSource = self::highlightSource($this->yamlConfig['highlight_source'] ?? null);
        $this->sourceUrl = self::sourceUrl($this->yamlConfig['source_url'] ?? null);
        $this->sourceViews = self::sourceViews($this->yamlConfig['source_views'] ?? null);
        $this->landing = self::landing($this->yamlConfig['overview'] ?? null);
        $this->disabledPages = self::disabledPages($this->yamlConfig['builtin_pages'] ?? null);
        $this->landing = self::landingAmong($this->landing, $this->disabledPages, isset($this->yamlConfig['overview']['default']));

        // `dist_path` override exists for tests only (SpaConfigTest points it at a
        // throwaway temp dir so writing a synthetic index.html fixture doesn't
        // corrupt the package's real built dist/). Consumers never set this.
        $this->distRoot = (string) ($config['dist_path'] ?? (__DIR__ . '/../dist'));

        $translationsPath = $this->config['translations_path'];
        if ($translationsPath !== null) {
            if (!is_string($translationsPath) || $translationsPath === '') {
                throw new \InvalidArgumentException(
                    "Styleguide: config key 'translations_path' must be null or a non-empty string",
                );
            }
            $sourceLocale = $this->config['source_locale'];
            // An empty string opts out, exactly like null and like the YAML
            // form — one contract for both ways of writing the config.
            if ($sourceLocale !== null && !is_string($sourceLocale)) {
                throw new \InvalidArgumentException(
                    "Styleguide: config key 'source_locale' must be null or a string",
                );
            }
            // A code the render route would refuse could be listed in the
            // switcher and then never selected (`?locale=` runs through
            // Router::whitelistLocale() first), so an unusable value fails
            // here instead of shipping a dead entry.
            if (is_string($sourceLocale) && $sourceLocale !== ''
                && Router::whitelistLocale($sourceLocale) === null) {
                throw new \InvalidArgumentException(sprintf(
                    "Styleguide: config key 'source_locale' must be a locale code the render route "
                        . "accepts (letters, digits, '_' or '-', 2-35 characters), got \"%s\"",
                    $sourceLocale,
                ));
            }
            $this->translationCatalog = new \Parisek\Styleguide\Translation\TranslationCatalog(
                $translationsPath,
                $sourceLocale,
            );
        }
        // Every render starts on default_locale — dispatchRender() narrows
        // this to the request's own `?locale=` once the route is parsed.
        $this->requestLocale = (string) $this->config['default_locale'];

        $this->roots = TemplateRoots::from($config['templates_path']);

        $this->twig = $this->config['twig'] instanceof Environment
            ? $this->attachLoaders($this->config['twig'], $this->roots)
            : $this->buildOwnTwig($this->roots);

        $this->registerBundledExtensionsOrExplain($this->twig);

        // After the extras, before the helpers: an extra the package just
        // added comes after every host extension, so it wins over a host
        // name it shares, and hostHelperNames() must see it.
        // A second construction on one environment skips what the first one
        // skipped, and no more: the first one's helpers are already there, so
        // a host extension added since cannot win, and its report is reused.
        self::$hostNamesByEnvironment ??= new \WeakMap();
        if (isset(self::$registeredEnvironments[$this->twig])) {
            $this->hostHelperNames = self::$hostNamesByEnvironment[$this->twig]
                ?? ['functions' => [], 'filters' => []];
        } else {
            $this->hostHelperNames = self::hostHelperNames($this->twig);
            self::$hostNamesByEnvironment[$this->twig] = $this->hostHelperNames;
        }

        // A runtime already on this environment, on an environment this
        // package has registered on before, belongs to an earlier
        // `Styleguide` built against it, and Twig has cached it — a loader
        // registered later cannot displace it. Adopt it rather than building a
        // second one nothing would ever reach: the helpers resolve to the
        // cached instance, so a fresh runtime would leave `styleguide_data()`
        // without an active `Renderer` and send observations to an observer
        // `renderObserved()` does not read.
        //
        // The observer comes with it, so both objects record into one trace
        // frame stack, which is what the shared environment already implies.
        // What does NOT transfer is this instance's locale resolver and
        // translation catalogue: the first construction's win. Identical
        // configs — the reason anyone constructs twice — are unaffected;
        // differing ones silently follow the first, which is the price of
        // sharing an environment at all.
        $adopted = $this->adoptableRuntime($this->twig);

        if ($adopted !== null) {
            $this->twigRuntime = $adopted;
            $this->observer = $adopted->observer();
        } else {
            $this->observer = new RenderObserver();
            $this->twigRuntime = new StyleguideRuntime(
                $this->observer,
                $this->translationCatalog,
                fn(): string => $this->requestLocale,
                $this->translationFingerprint(),
            );
        }
        $this->registerBundledHelpers($this->twig, $this->observer);
        $this->refuseAForeignRuntime();
        $this->refuseALockedEnvironment();
        self::$registeredEnvironments ??= new \WeakMap();
        if ($this->acceptedRegistrations > 0) {
            self::$registeredEnvironments[$this->twig] = true;
        }

        $this->parser = new ComponentParser($this->roots);
        // Against every component on disk, before the include filter is set.
        $this->componentSections?->assertAllExist($this->parser->listDirectories('component'));
        if ($this->componentFilter !== null) {
            // Checked before the filter is set, against every component on disk.
            $this->componentFilter->assertAllExist($this->parser->listDirectories('component'));
            $this->parser->restrictComponents($this->componentFilter);
        }
        if ($this->pageFilter !== null) {
            $this->pageFilter->assertAllExist($this->parser->listDirectories('page'));
            $this->parser->restrictPages($this->pageFilter);
        }
        $this->renderer = new Renderer(
            $this->twig,
            $this->config['twig_context'],
            $this->roots,
            $this->twigRuntime,
            $this->showSource(),
        );
        $this->assetServer = new AssetServer($this->distRoot);
    }

    /**
     * @api Loader layered over the array constructor — never replaces it.
     *      Reads a project's `styleguide.yaml` `bootstrap:` section and
     *      constructs a `Styleguide` from it, so the HTTP entry point
     *      (`static/index.php`) and any other consumer that needs to render
     *      the same project (e.g. a CLI fixture-coverage audit) share one
     *      declaration of the project's config instead of each restating it.
     *      See `docs/superpowers/specs/2026-08-08-styleguide-render-trace-api-design.md`
     *      § 5 in `tailwind-base` for the design rationale, and `docs/API.md`
     *      § YAML schemas → `bootstrap:` for the key reference.
     *
     * **What goes in the YAML vs. `$overrides` — project-truth vs. run-truth,
     * enforced, not just documented.** Everything true about the PROJECT
     * regardless of who is rendering it (`templates_path`, `static_path`,
     * `default_locale`, `base_url`, `typography_config`, `namespaces`, and
     * the project-shaped part of `twig_context` — `homeUrl`, `frontPageUrl`,
     * `langcode`, …) belongs in `bootstrap:`. Everything true only about
     * THIS RUN — `templateUrl` (computed from `$_SERVER['SCRIPT_NAME']`,
     * correct for exactly one HTTP request and quietly wrong for a CLI
     * process on another machine), a pre-built `twig` environment,
     * `twig_options`, `auth`, `dist_path` — can ONLY arrive via `$overrides`.
     * The exhaustive, single-source list of these keys — top-level and
     * nested alike — is {@see self::RUN_TRUTH_KEYS}; this paragraph
     * describes the distinction the list encodes, not a second copy of it.
     * Writing one of them into `bootstrap:` anyway is a hard
     * `\InvalidArgumentException`, not a silent no-op: a value that merely
     * failed to be READ (the old behaviour for the top-level keys, since
     * nothing copied them out of `$bootstrap` into `$config`) looks
     * identical, from the author's chair, to a value that was silently
     * IGNORED — and `bootstrap.twig_context` used to be copied wholesale,
     * so `templateUrl` written there WAS honoured, not ignored. Both failure
     * shapes are refused now, by name. A key outside this fixed forbidden
     * set that isn't otherwise recognised is not an error — it's forward
     * compatibility with a future schema, the same tolerance
     * `sync-styleguide` already relies on for `project:`/`labels:`.
     *
     * `twig_context` is the one YAML key `$overrides` can partially
     * override: an override supplying only `templateUrl` (the run-dependent
     * value) is merged key-by-key on top of the YAML's own `twig_context`
     * (`homeUrl`/`frontPageUrl`/`langcode`), rather than replacing it
     * wholesale — otherwise every CLI caller would have to restate the
     * project's routes just to add the one key that's actually theirs to
     * supply. Every other config key is a plain override: whatever
     * `$overrides` sets for a scalar key wins outright over the YAML.
     *
     * `config_yaml` is NOT an overridable key via `$overrides` — `$path` IS
     * the file being read, so an override claiming a different `config_yaml`
     * would contradict the very call that produced this config. It is
     * always set to `$path`, after the override merge, so a stray
     * `'config_yaml' => …` entry in `$overrides` is silently correct rather
     * than silently wrong. It is also forbidden as a `bootstrap.*` YAML key
     * (see above) — unlike `$overrides`, there's no benign reading of a
     * project author writing `config_yaml:` inside the file it's already
     * being read from, so that one is refused rather than tolerated.
     *
     * Relative `bootstrap.*` paths (`templates_path`, `static_path`,
     * `typography_config`, each `namespaces.*` value) resolve relative to
     * the YAML FILE'S OWN DIRECTORY, not `__DIR__` of whatever script calls
     * this method and not the process's current working directory — the
     * portability property called out in the design doc: the same
     * `styleguide.yaml` produces the same absolute paths whether it's read
     * by `static/index.php` (HTTP) or a CLI script invoked from an
     * arbitrary cwd.
     *
     * @param array<string, mixed> $overrides Run-truth config, layered on top of the YAML's project-truth. See above.
     * @throws \InvalidArgumentException When `$path` doesn't exist, isn't valid YAML, doesn't parse to a
     *         top-level mapping, has a non-mapping `bootstrap:` key, is missing a required
     *         `bootstrap.templates_path` / `bootstrap.static_path` string, contains a forbidden
     *         run-truth key (see {@see self::RUN_TRUTH_KEYS} for the exhaustive list, top-level and
     *         nested alike), or has a present-but-optional key (`default_locale`, `base_url`, `typography_config`,
     *         `translations_path`, `source_locale`, `autoescape`, `namespaces`, `namespaces.*`, `twig_context`) of the wrong type. Each message names the
     *         file and the specific problem — this method never falls back to a guessed default for
     *         a required key and never coerces or silently drops a malformed optional one, because a
     *         guessed `templates_path` that's wrong, or a forbidden key that's quietly ignored, is a
     *         silent-wrong-config bug wearing the same clothes as the `ReflectionProperty` hack this
     *         whole API replaces.
     */
    public static function fromYaml(string $path, array $overrides = []): self
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException(sprintf(
                "Styleguide::fromYaml(): config file not found at '%s'",
                $path,
            ));
        }

        try {
            $data = Yaml::parseFile($path);
        } catch (ParseException $e) {
            throw new \InvalidArgumentException(sprintf(
                "Styleguide::fromYaml(): '%s' is not valid YAML: %s",
                $path,
                $e->getMessage(),
            ), 0, $e);
        }

        // array_is_list() rejects a YAML sequence (`- one\n- two`) too — that
        // parses to a PHP list, which is_array() alone would accept, but it
        // isn't the mapping shape `bootstrap:`/`project:`/… keys need.
        if (!is_array($data) || array_is_list($data)) {
            throw new \InvalidArgumentException(sprintf(
                "Styleguide::fromYaml(): '%s' must parse to a YAML mapping at the top level, got %s",
                $path,
                is_array($data) ? 'a YAML sequence' : get_debug_type($data),
            ));
        }

        // A `bootstrap:` key that's simply absent from the document is not
        // an error here (the required-key checks below report that) — but a
        // key that IS present and is the wrong shape must say so, not fall
        // through and get misreported as "missing bootstrap.templates_path".
        // Two shapes disguise themselves as "missing" if only is_array() is
        // checked: a YAML sequence (`bootstrap:\n  - a\n  - b`) parses to a
        // PHP list, which is_array() alone accepts; and `bootstrap:` with no
        // value parses to null, which `?? []` used to silently coerce to an
        // empty mapping. array_is_list() catches the sequence case the same
        // way the top-level `$data` check above does; the `!== []` guard
        // keeps a genuinely empty mapping (`bootstrap: {}`) — a legal,
        // still-missing-its-required-keys shape — out of that branch, since
        // array_is_list([]) is true for an empty array.
        if (array_key_exists('bootstrap', $data)) {
            $bootstrap = $data['bootstrap'];
            if (!is_array($bootstrap) || ($bootstrap !== [] && array_is_list($bootstrap))) {
                throw new \InvalidArgumentException(sprintf(
                    "Styleguide::fromYaml(): '%s' key 'bootstrap' must be a mapping, got %s",
                    $path,
                    is_array($bootstrap) ? 'a YAML sequence' : get_debug_type($bootstrap),
                ));
            }
        } else {
            $bootstrap = [];
        }

        foreach (['templates_path', 'static_path'] as $key) {
            $isList = $key === 'templates_path' && is_array($bootstrap[$key] ?? null)
                && $bootstrap[$key] !== [] && array_is_list($bootstrap[$key]);
            if ($isList) {
                // A list of roots, strongest first (see TemplateRoots).
                foreach ($bootstrap[$key] as $index => $entry) {
                    if (!is_string($entry) || $entry === '') {
                        throw new \InvalidArgumentException(sprintf(
                            "Styleguide::fromYaml(): '%s' key 'bootstrap.%s[%d]' must be a non-empty string, got %s",
                            $path,
                            $key,
                            $index,
                            get_debug_type($entry),
                        ));
                    }
                }
                continue;
            }
            if (empty($bootstrap[$key]) || !is_string($bootstrap[$key])) {
                throw new \InvalidArgumentException(sprintf(
                    "Styleguide::fromYaml(): '%s' is missing required 'bootstrap.%s' (non-empty string%s)",
                    $path,
                    $key,
                    $key === 'templates_path' ? ' or list of strings' : '',
                ));
            }
        }

        // Run-truth keys are forbidden inside bootstrap: — not merely
        // unrecognised. `$overrides` is documented as the ONLY place they can
        // arrive from (see docblock § What goes in the YAML vs. $overrides);
        // an author who deliberately writes one here (e.g. `auth:` expecting
        // it to gate the styleguide) must be told it was refused, not have
        // it silently vanish while looking like it took effect. Contrast
        // with a genuinely unknown key, which round-trips unharmed for
        // forward compatibility (see the `sync-styleguide` generator-safety
        // note in docs/API.md) — only the fixed set in self::RUN_TRUTH_KEYS
        // fails, top-level or nested alike.
        self::assertNoRunTruthKeys($bootstrap, $path);

        // Resolve relative bootstrap.* paths against the YAML's own
        // directory (see docblock) — NOT __DIR__ of the caller, NOT cwd.
        $baseDir = dirname($path);
        $realBase = realpath($baseDir);
        if ($realBase !== false) {
            $baseDir = $realBase;
        }

        $config = [
            'templates_path' => is_array($bootstrap['templates_path'])
                ? array_map(
                    static fn(string $entry): string => self::resolveYamlPath($entry, $baseDir),
                    $bootstrap['templates_path'],
                )
                : self::resolveYamlPath((string) $bootstrap['templates_path'], $baseDir),
            'static_path' => self::resolveYamlPath((string) $bootstrap['static_path'], $baseDir),
        ];

        // Every other bootstrap.* key is optional — omitted here (not
        // defaulted) when absent from the YAML, so Styleguide::__construct's
        // OWN default-merging (`$config + [...]`) is the single place those
        // defaults live, rather than restating them a second time. Unlike
        // the old silent-ignore behaviour, a key that IS present but carries
        // the wrong type throws — a typo'd `base_url: []` must fail loudly
        // at load time, naming the offending key, rather than quietly
        // falling back to the constructor's default as if nothing was
        // written at all.
        if (array_key_exists('default_locale', $bootstrap)) {
            if (!is_string($bootstrap['default_locale']) || $bootstrap['default_locale'] === '') {
                throw new \InvalidArgumentException(sprintf(
                    "Styleguide::fromYaml(): '%s' key 'bootstrap.default_locale' must be a non-empty string, got %s",
                    $path,
                    get_debug_type($bootstrap['default_locale']),
                ));
            }
            $config['default_locale'] = $bootstrap['default_locale'];
        }
        if (array_key_exists('base_url', $bootstrap)) {
            if (!is_string($bootstrap['base_url']) || $bootstrap['base_url'] === '') {
                throw new \InvalidArgumentException(sprintf(
                    "Styleguide::fromYaml(): '%s' key 'bootstrap.base_url' must be a non-empty string, got %s",
                    $path,
                    get_debug_type($bootstrap['base_url']),
                ));
            }
            $config['base_url'] = $bootstrap['base_url'];
        }
        if (array_key_exists('typography_config', $bootstrap)) {
            if (!is_string($bootstrap['typography_config'])) {
                throw new \InvalidArgumentException(sprintf(
                    "Styleguide::fromYaml(): '%s' key 'bootstrap.typography_config' must be a string, got %s",
                    $path,
                    get_debug_type($bootstrap['typography_config']),
                ));
            }
            // An explicit empty string means "no typography config" — a
            // legitimate no-op, not an error, and not distinguishable in
            // the YAML from "key absent" any other way.
            if ($bootstrap['typography_config'] !== '') {
                $config['typography_config']
                    = self::resolveYamlPath($bootstrap['typography_config'], $baseDir);
            }
        }
        if (array_key_exists('translations_path', $bootstrap)) {
            if (!is_string($bootstrap['translations_path'])) {
                throw new \InvalidArgumentException(sprintf(
                    "Styleguide::fromYaml(): '%s' key 'bootstrap.translations_path' must be a string, got %s",
                    $path,
                    get_debug_type($bootstrap['translations_path']),
                ));
            }
            // Same "explicit empty string opts out, same as absent" shape as
            // typography_config above.
            if ($bootstrap['translations_path'] !== '') {
                $config['translations_path']
                    = self::resolveYamlPath($bootstrap['translations_path'], $baseDir);
            }
        }
        if (array_key_exists('source_locale', $bootstrap)) {
            if ($bootstrap['source_locale'] !== null && !is_string($bootstrap['source_locale'])) {
                throw new \InvalidArgumentException(sprintf(
                    "Styleguide::fromYaml(): '%s' key 'bootstrap.source_locale' must be a string or null, got %s",
                    $path,
                    get_debug_type($bootstrap['source_locale']),
                ));
            }
            // Empty string or null opts out, same shape as typography_config.
            $config['source_locale'] = ($bootstrap['source_locale'] ?? '') === ''
                ? null
                : $bootstrap['source_locale'];
        }
        if (array_key_exists('autoescape', $bootstrap)) {
            if (!is_bool($bootstrap['autoescape'])) {
                throw new \InvalidArgumentException(sprintf(
                    "Styleguide::fromYaml(): '%s' key 'bootstrap.autoescape' must be a boolean, got %s",
                    $path,
                    get_debug_type($bootstrap['autoescape']),
                ));
            }
            $config['autoescape'] = $bootstrap['autoescape'];
        }
        if (array_key_exists('namespaces', $bootstrap)) {
            if (!is_array($bootstrap['namespaces']) || array_is_list($bootstrap['namespaces'])) {
                throw new \InvalidArgumentException(sprintf(
                    "Styleguide::fromYaml(): '%s' key 'bootstrap.namespaces' must be a mapping of "
                        . 'name => path, got %s',
                    $path,
                    is_array($bootstrap['namespaces']) ? 'a YAML sequence' : get_debug_type($bootstrap['namespaces']),
                ));
            }
            $namespaces = [];
            foreach ($bootstrap['namespaces'] as $name => $namespacePath) {
                if (!is_string($name) || $name === '') {
                    throw new \InvalidArgumentException(sprintf(
                        "Styleguide::fromYaml(): '%s' key 'bootstrap.namespaces' has a non-string or empty "
                            . 'namespace name, got %s',
                        $path,
                        get_debug_type($name),
                    ));
                }
                if (!is_string($namespacePath) || $namespacePath === '') {
                    throw new \InvalidArgumentException(sprintf(
                        "Styleguide::fromYaml(): '%s' key 'bootstrap.namespaces.%s' must be a non-empty "
                            . 'string, got %s',
                        $path,
                        $name,
                        get_debug_type($namespacePath),
                    ));
                }
                $namespaces[$name] = self::resolveYamlPath($namespacePath, $baseDir);
            }
            $config['namespaces'] = $namespaces;
        }
        if (array_key_exists('twig_context', $bootstrap)) {
            if (!is_array($bootstrap['twig_context']) || array_is_list($bootstrap['twig_context'])) {
                throw new \InvalidArgumentException(sprintf(
                    "Styleguide::fromYaml(): '%s' key 'bootstrap.twig_context' must be a mapping, got %s",
                    $path,
                    is_array($bootstrap['twig_context']) ? 'a YAML sequence' : get_debug_type($bootstrap['twig_context']),
                ));
            }
            // `templateUrl` (the canonical run-truth value this whole
            // boundary exists for — computed from $_SERVER['SCRIPT_NAME'],
            // correct for exactly one HTTP request) is already refused by
            // the self::assertNoRunTruthKeys() call above, which walks
            // self::RUN_TRUTH_KEYS including the nested 'twig_context.*'
            // entries — nothing bespoke needed here.
            $config['twig_context'] = $bootstrap['twig_context'];
        }

        // $overrides is run-truth (see docblock). twig_context is merged
        // key-by-key rather than replaced wholesale, so an override
        // supplying only the run-dependent `templateUrl` doesn't blow away
        // the project's own homeUrl/frontPageUrl/langcode from the YAML.
        if (isset($overrides['twig_context']) && is_array($overrides['twig_context'])) {
            $overrides['twig_context'] = $overrides['twig_context'] + ($config['twig_context'] ?? []);
        }

        $config = $overrides + $config;
        // Never overridable — $path IS the file this config was read from.
        $config['config_yaml'] = $path;

        return new self($config);
    }

    /**
     * Walks {@see self::RUN_TRUTH_KEYS} against `$bootstrap` and throws on
     * the first one present, whether top-level (`'auth'`) or nested
     * (`'twig_context.templateUrl'`). Reports the same message shape either
     * way, naming the full dotted `bootstrap.*` path so a nested hit points
     * at the leaf, not just the containing mapping.
     *
     * A dotted entry only matches when every intermediate segment is itself
     * an array — a `bootstrap.twig_context` that fails its OWN type check
     * later (e.g. a string instead of a mapping) simply doesn't match here,
     * so this method never masks that separate, more specific error.
     *
     * @param array<string, mixed> $bootstrap
     */
    private static function assertNoRunTruthKeys(array $bootstrap, string $path): void
    {
        foreach (self::RUN_TRUTH_KEYS as $keyPath) {
            $cursor = $bootstrap;
            $present = true;
            foreach (explode('.', $keyPath) as $segment) {
                if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                    $present = false;
                    break;
                }
                $cursor = $cursor[$segment];
            }
            if ($present) {
                throw new \InvalidArgumentException(sprintf(
                    "Styleguide::fromYaml(): '%s' key 'bootstrap.%s' is a run-truth value — it can only "
                        . 'be supplied via $overrides, never via the YAML. See Styleguide::fromYaml() docblock.',
                    $path,
                    $keyPath,
                ));
            }
        }
    }

    /**
     * Resolves a `bootstrap.*` YAML value against `$baseDir` (the YAML
     * file's own directory) unless it's already absolute. `realpath()` is
     * used opportunistically to normalise `../` segments and symlinks when
     * the target already exists; a target that doesn't exist yet (a
     * `namespaces` entry for a directory created later, say) falls back to
     * plain string concatenation rather than failing — mirrors how the
     * array constructor never requires `templates_path`/`static_path` to
     * exist ahead of time either.
     */
    private static function resolveYamlPath(string $value, string $baseDir): string
    {
        if ($value === '') {
            return $baseDir;
        }
        if (self::isAbsoluteFilesystemPath($value)) {
            return $value;
        }
        $joined = rtrim($baseDir, '/') . '/' . $value;
        $real = realpath($joined);
        return $real !== false ? $real : $joined;
    }

    /**
     * `/…` (POSIX/UNC-style, incl. `\\server\share` normalised forms) or
     * `C:\…` / `C:/…` (Windows drive letter) — the two absolute-path shapes
     * worth distinguishing from "relative to the YAML's directory".
     */
    private static function isAbsoluteFilesystemPath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\\\')
            || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
    }

    private function buildOwnTwig(TemplateRoots $roots): Environment
    {
        $loader = new FilesystemLoader();
        // Every root under `@project`, strongest first: Twig searches the
        // paths of a namespace in the order they were added.
        foreach ($roots->all() as $root) {
            $loader->addPath($root, 'project');
        }
        $loader->addPath(__DIR__ . '/../templates');
        $this->registerConventionalNamespaces($loader, $roots);

        // Right-hand merge so a consumer who only sets one key (e.g. cache)
        // keeps the other two package defaults.
        $overrides = is_array($this->config['twig_options'] ?? null) ? $this->config['twig_options'] : [];
        $options = array_merge([
            'cache' => false,
            'debug' => true,
            'autoescape' => $this->config['autoescape'] ? 'html' : false,
        ], $overrides);

        $twig = new Environment($loader, $options);
        if ($this->config['autoescape']) {
            $twig->addExtension(new Twig\AutoescapeExtension());
        }

        // Run-truth hook: the host adds its own functions (`url()`) to the
        // package's own environment without handing the environment over.
        // Validated in __construct(), so a bad list never reaches here.
        foreach ($this->twigExtensions() as $extension) {
            if (!$twig->hasExtension($extension::class)) {
                $twig->addExtension($extension);
            }
        }

        return $twig;
    }

    /**
     * The `twig_extensions` run-truth value, checked: a list of
     * `Twig\Extension\ExtensionInterface` objects, nothing else. A service id
     * is a Symfony bridge concept; the bridge resolves it before it gets here.
     *
     * @return list<\Twig\Extension\ExtensionInterface>
     */
    private function twigExtensions(): array
    {
        $extensions = $this->config['twig_extensions'] ?? [];
        if (!is_array($extensions) || !array_is_list($extensions)) {
            throw new \InvalidArgumentException(
                "Styleguide: config key 'twig_extensions' must be a list of Twig\\Extension\\ExtensionInterface objects",
            );
        }
        foreach ($extensions as $extension) {
            if (!$extension instanceof \Twig\Extension\ExtensionInterface) {
                throw new \InvalidArgumentException(
                    "Styleguide: config key 'twig_extensions' must be a list of Twig\\Extension\\ExtensionInterface objects",
                );
            }
        }

        return $extensions;
    }

    /**
     * Wire the conventional namespaces onto a FilesystemLoader:
     *
     * Under `templates_path`:
     *   - `templates_path/component` → `@component`
     *   - `templates_path/macro`     → `@macro`
     *   - `templates_path/page`      → `@page`
     *   - `templates_path`           → `@static`
     *
     * Under `static_path` (project root, sibling of `templates/`):
     *   - `static_path/images/icons` → `@icons`
     *   - `static_path/images`       → `@images`
     *
     * Then any extras the project supplied via the `namespaces` config map
     * (path-by-namespace, last write wins so a project can also override one
     * of the conventional locations if its layout is exotic).
     *
     * Each entry is added only when the target directory exists AND the path
     * isn't already registered under that namespace, so a project that
     * constructs `Styleguide` twice (or pre-registered some of these on its
     * own env before passing it in) doesn't end up with duplicate paths
     * slowing down template resolution.
     */
    private function registerConventionalNamespaces(FilesystemLoader $loader, TemplateRoots $roots): void
    {
        $staticPath = (string) ($this->config['static_path'] ?? '');

        // Namespace => paths, strongest root first. A namespace with several
        // paths is the overlay: a template missing in the project is found in
        // the kit.
        $candidates = [];
        foreach (['component' => '/component', 'macro' => '/macro', 'page' => '/page', 'doc' => '/doc', 'static' => ''] as $namespace => $suffix) {
            foreach ($roots->all() as $root) {
                $candidates[$namespace][] = $root . $suffix;
            }
        }
        // `images/` and `images/icons/` live next to `templates/` on every
        // consuming project we've shipped, so detect them off `static_path`
        // and register `@icons` / `@images` without forcing each project to
        // re-declare them in the `namespaces` config. Projects with a non-
        // standard image root can still override via that map (handled below).
        if ($staticPath !== '') {
            $candidates['icons'] = [$staticPath . '/images/icons'];
            $candidates['images'] = [$staticPath . '/images'];
        }

        $extras = is_array($this->config['namespaces'] ?? null) ? $this->config['namespaces'] : [];
        foreach ($extras as $name => $path) {
            if (!is_string($name) || $name === '' || !is_string($path) || $path === '') {
                continue;
            }
            $candidates[$name] = [$path];
        }

        // One namespace per root, for the entry-level lookup: an entry's
        // fixtures are read from its owning root only.
        if (!$roots->isSingle()) {
            foreach ($roots->all() as $index => $root) {
                $candidates[TemplateRoots::rootNamespace($index)] = [$root];
            }
        }

        foreach ($candidates as $namespace => $paths) {
            foreach ($paths as $path) {
                if (!is_dir($path)) {
                    continue;
                }
                if ($this->loaderHasPath($loader, (string) $namespace, $path)) {
                    continue;
                }
                $loader->addPath($path, (string) $namespace);
            }
        }
    }

    /**
     * True when `$path` is already registered under `$namespace` on the
     * loader. Path comparison goes through `realpath()` because
     * `FilesystemLoader::addPath()` normalises stored paths (trailing slash,
     * symlinks), so a naive string match would miss equal-but-differently-
     * spelled paths and the caller would add a duplicate.
     */
    private function loaderHasPath(FilesystemLoader $loader, string $namespace, string $path): bool
    {
        $real = realpath($path);
        if ($real === false) {
            return false;
        }
        // FilesystemLoader::getPaths() returns [] for unknown namespaces in
        // current Twig versions, but historically threw — guard either way
        // so callers (registerConventionalNamespaces) don't need to know.
        try {
            $paths = $loader->getPaths($namespace);
        } catch (\Twig\Error\LoaderError) {
            return false;
        }
        foreach ($paths as $existing) {
            if (realpath($existing) === $real) {
                return true;
            }
        }
        return false;
    }

    /**
     * Register the Twig extensions the package's own templates depend on,
     * idempotently. `foundations.twig` uses `create_attribute()` (parisek/twig-
     * attribute) and the `|typography` filter (parisek/twig-typography); the
     * sibling intl-extra / string-extra are shipped together because
     * consumers' component templates routinely reach for them too.
     *
     * The check via `hasExtension($class)` makes this safe to call after
     * `attachLoaders()` — projects that already registered any of these
     * (e.g. tailwind-base's `static/index.php`) won't see a double-registration
     * error, and their (possibly project-tuned, e.g. TypographyExtension with
     * a settings YAML) instance wins. Trade-off: a project that pre-registered
     * its own single-argument `TypographyExtension('...')` (no locale resolver)
     * before upgrading past 1.9.0 keeps working exactly as before — no fatal,
     * no behaviour change — but silently misses the per-language layer this
     * method would otherwise wire up. That is the same trade-off `hasExtension()`
     * has always made for every setting the project's own instance carries
     * (a tuned YAML path is silently kept too); it is not a new failure mode,
     * just a new instance of the existing one. Documented in README.md § Bootstrap.
     */
    private function registerBundledExtensions(Environment $twig): void
    {
        // TypographyExtension accepts an optional config-file path; when the
        // project supplied one via `typography_config`, register the extension
        // with that path instead of the default empty instance. Keep the
        // hasExtension() check so projects that pre-registered it themselves
        // win — their instance carries whatever runtime settings they tuned.
        //
        // The second constructor argument (parisek/twig-typography >= 1.3) is
        // a locale resolver — a zero-arg callable returning the locale to
        // typeset against, invoked fresh on every `|typography` call.
        // `default_locale` is already this package's single source of truth
        // for "what locale is this render in" — it drives `<html lang>`
        // (dispatchSpa()) and the `langcode` context value handed to every
        // component/page render (dispatchRender()), which a project's own
        // translator (WP `_x()` etc., wired ahead of the identity stubs
        // below) is free to read. Reusing it here keeps that one config key
        // meaning one thing consistently instead of adding a second key a
        // project would have to keep in sync with the first. A styleguide
        // request only ever
        // renders one locale — there is no per-request language switch; the
        // SPA's locale switcher changes only the chrome UI language, never
        // `default_locale` — so a resolver reading `$this->config` fresh on
        // each call (rather than capturing the value up front) is safe: every
        // HTTP request builds its own `Styleguide` instance with its own
        // config, so there is no cross-request bleed.
        if (
            class_exists(\Parisek\Twig\TypographyExtension::class)
            && !$twig->hasExtension(\Parisek\Twig\TypographyExtension::class)
        ) {
            $typographyConfig = $this->config['typography_config'] ?? null;
            $arg = (is_string($typographyConfig) && is_file($typographyConfig)) ? $typographyConfig : '';
            $twig->addExtension(new \Parisek\Twig\TypographyExtension(
                $arg,
                fn(): string => (string) $this->config['default_locale'],
                escape_input: $this->config['autoescape'],
            ));
        }

        // DumpExtension needs a VarCloner instance — `new $class()` in the
        // foreach below would error. The extension enables `{{ dump(var) }}`
        // in templates; safe to register unconditionally because templates
        // with a `dump()` call leaking into production are caught by the
        // `DumpRule` twig-cs-fixer lint (see tailwind-base's lint config),
        // not by withholding the extension itself.
        if (
            class_exists(\Symfony\Bridge\Twig\Extension\DumpExtension::class)
            && class_exists(\Symfony\Component\VarDumper\Cloner\VarCloner::class)
            && !$twig->hasExtension(\Symfony\Bridge\Twig\Extension\DumpExtension::class)
        ) {
            $twig->addExtension(new \Symfony\Bridge\Twig\Extension\DumpExtension(
                new \Symfony\Component\VarDumper\Cloner\VarCloner(),
            ));
        }

        $extensions = [
            \Twig\Extra\Intl\IntlExtension::class,
            \Twig\Extra\String\StringExtension::class,
            \Parisek\Twig\AttributeExtension::class,
        ];
        foreach ($extensions as $class) {
            if (class_exists($class) && !$twig->hasExtension($class)) {
                $twig->addExtension(new $class());
            }
        }
    }

    /**
     * Registers the bundled helpers onto a consumer-supplied environment, one
     * at a time, tolerating collisions.
     *
     * The definitions themselves now live in {@see StyleguideTwigExtension}.
     * This method is LIBRARY mode's registration strategy for them, not a
     * second implementation of them.
     *
     * It cannot simply call `addExtension()`. That throws on the first name a
     * consumer already registered, and letting a host's own `__()` win is a
     * documented contract, asserted in `tests/BundledHelpersTest.php`. A
     * Symfony bundle registers the same extension class whole when the
     * container compiles, where a collision SHOULD be a loud error — which is
     * the difference between the two modes, and the only difference.
     */
    private function registerBundledHelpers(Environment $twig, RenderObserver $observer): void
    {
        $extension = new StyleguideTwigExtension($this->config);

        $twig->addRuntimeLoader(new FactoryRuntimeLoader([
            StyleguideRuntime::class => fn(): StyleguideRuntime => $this->twigRuntime,
        ]));

        $collided = [];
        foreach ($extension->getFunctions() as $function) {
            $name = $function->getName();
            // component_* and page_* are the catalogue's render path, not a
            // helper: the package keeps its own over a host extension (ADR-0011).
            // A host addFunction() still wins, as before.
            $renderPath = in_array($name, ['component_*', 'page_*'], true);
            if (!$renderPath && isset($this->hostHelperNames['functions'][$name])) {
                // A host extension defines this name. Twig initialises the
                // staging extension last, so adding ours would override the
                // host's: skip it. Not a refusal, so the locked-environment
                // count does not see it.
                $this->shadowedHelpers[] = $name . '()';
                $added = false;
            } else {
                $added = $this->tryAddFunction($twig, $function);
                if (!$added) {
                    $collided[] = $name . '()';
                }
            }

            // ONLY these two may enter $unobservableFunctions. The array is
            // not a log of collisions: renderObserved() refuses outright
            // whenever it is non-empty (see that method) and names its
            // contents in the message. Recording, say, a consumer's own
            // `placeholder` here would take renderObserved() away from a
            // project whose wiring is perfectly fine. Only component_*/page_*
            // carry the observer, so only their loss makes a trace
            // untrustworthy.
            //
            // Recorded here, judged later. A failure to register does NOT by
            // itself mean the trace is untrustworthy: a consumer following
            // README § "If your environment is already initialised"
            // pre-registers StyleguideTwigExtension, whose component_*/page_*
            // resolve through StyleguideRuntime — and the runtime loader this
            // method installs hands them THIS instance, with this observer.
            //
            // Whether that is what actually happened cannot be settled from
            // here. Twig initialises registered extensions before its staging
            // extension, so a consumer's own `component_*` function overrides
            // the extension's, and `hasExtension()` cannot see that. Only the
            // EFFECTIVE callable can, and reading it initialises the
            // environment — so {@see renderObserved()} asks, at a point where
            // initialising is free.
            if (!$added && in_array($function->getName(), ['component_*', 'page_*'], true)) {
                $this->unobservableFunctions[] = $function->getName();
            }
        }

        foreach ($extension->getFilters() as $filter) {
            $name = $filter->getName();
            if (isset($this->hostHelperNames['filters'][$name])) {
                $this->shadowedHelpers[] = '|' . $name;
            } elseif (!$this->tryAddFilter($twig, $filter)) {
                $collided[] = '|' . $name;
            }
        }

        // A refusal next to accepted helpers is a name the host added with
        // `addFunction()` / `addFilter()`: the host's version wins there too.
        // With nothing accepted, the refusals are a second construction's own
        // footprint (or a closed environment, which is refused later).
        self::$shadowedByEnvironment ??= new \WeakMap();
        if ($this->acceptedRegistrations > 0) {
            array_push($this->shadowedHelpers, ...$collided);
            self::$shadowedByEnvironment[$twig] = $this->shadowedHelpers;
        } elseif (isset(self::$shadowedByEnvironment[$twig])) {
            array_push($this->shadowedHelpers, ...self::$shadowedByEnvironment[$twig]);
        }
    }

    /**
     * Function and filter names the host's extensions on this environment
     * define.
     *
     * Reads `getExtensions()` and each extension's own definitions. Neither
     * initialises the environment, so a later `addFunction()` still works.
     *
     * Order counts. Twig initialises extensions in registration order, and a
     * later definition replaces an earlier one. So a package-side extension
     * (a pre-registered {@see StyleguideTwigExtension}, README § *If your
     * environment is already initialised*, or one of the extras) removes the
     * names it defines from the host extensions before it: those do not
     * render. Only a host extension after it wins. The package adds the
     * extras it registers itself after every host extension, so a host
     * `|format_date` loses to `IntlExtension` and the package keeps its own.
     *
     * Left out: Twig's own extensions.
     *
     * @return array{functions: array<string, true>, filters: array<string, true>}
     */
    private static function hostHelperNames(Environment $twig): array
    {
        $notHost = [
            CoreExtension::class,
            EscaperExtension::class,
            OptimizerExtension::class,
        ];
        $packageSide = self::PACKAGE_SIDE_EXTRAS;

        $names = ['functions' => [], 'filters' => []];
        foreach ($twig->getExtensions() as $class => $extension) {
            if ($extension instanceof StyleguideTwigExtension || in_array($class, $packageSide, true)) {
                foreach ($extension->getFunctions() as $function) {
                    unset($names['functions'][$function->getName()]);
                }
                foreach ($extension->getFilters() as $filter) {
                    unset($names['filters'][$filter->getName()]);
                }
                continue;
            }
            // By class name, not by namespace: a host's anonymous
            // `extends AbstractExtension` reports a `Twig\\Extension\\…` name.
            if (in_array($class, $notHost, true)) {
                continue;
            }
            foreach ($extension->getFunctions() as $function) {
                $names['functions'][$function->getName()] = true;
            }
            foreach ($extension->getFilters() as $filter) {
                $names['filters'][$filter->getName()] = true;
            }
        }

        return $names;
    }

    /**
     * Body of the `merge_resizer()` function.
     *
     * @return list<mixed>
     *
     * @internal Declared in {@see \Parisek\Styleguide\Twig\StyleguideTwigExtension}.
     */
    public static function mergeResizer(mixed ...$items): array
    {
        // Drop nulls / non-arrays before the loop. Twig templates
        // routinely call merge_resizer(image_xl, image_md, image)
        // where some sources are unset for a given record — those
        // resolve to `null` and used to TypeError on the typed-
        // variadic signature. array_values() re-indexes so the
        // "last list contributes its fallback" semantics below
        // refer to the last *real* list, not the last positional
        // arg.
        // Keep each surviving list's ORIGINAL 1-based call position
        // alongside it. The diagnostic below names an argument, and
        // a number counted after re-indexing points at the wrong
        // one the moment any earlier argument was null:
        // `merge_resizer($a, null, $bad, $fallback)` would report
        // `$bad` as #2 when the author wrote it third.
        $positions = [];
        $lists = [];
        $position = 0;
        foreach ($items as $item) {
            $position++;
            if (is_array($item)) {
                $positions[] = $position;
                $lists[] = $item;
            }
        }
        $items = $lists;
        // Cache the last index once — `array_key_last()` is
        // O(1) on an array but evaluating it inside the nested
        // loop is wasted work on every image.
        $lastKey = array_key_last($items);
        $images = [];
        foreach ($items as $key => $item) {
            $kept = 0;
            foreach ($item as $image) {
                // All but the last list contribute only their
                // media-queried entries (variants with `media`).
                // The last list contributes everything — its
                // medialess fallback becomes the `<img>` baseline.
                if ($key !== $lastKey) {
                    if (isset($image['media'])) {
                        $images[] = $image;
                        $kept++;
                    }
                } else {
                    $images[] = $image;
                    $kept++;
                }
            }
            // A non-final argument that arrived non-empty and
            // contributed NOTHING is always an authoring mistake,
            // never a legitimate state — and it fails silently: the
            // whole viewport layer disappears and the remaining one
            // stretches across every breakpoint. The symptom reads
            // as a CSS bug (wrong image at wrong width), so the
            // hunt starts nowhere near the template that caused it.
            //
            // Deliberately NOT reported: a partially-consumed
            // argument (some entries have `media`, some don't).
            // Dropping a non-final argument's fallback-shaped
            // entries is the documented contract, not a mistake —
            // warning there would flag correct templates.
            //
            // The message names symptom and rule, not a single
            // cause, because there are several ways to reach here
            // and the most tempting one-line remedy is wrong for
            // some of them. A single-tuple argument is the common
            // case (the last tuple of a `|resizer` call is the
            // unconditional fallback, so it never gets a `media`).
            // But two tuples are not sufficient either — the
            // non-final one also needs a non-empty numeric
            // breakpoint. And a pass-through case such as an
            // animated GIF (which `{@see self::resizerFilter()}`
            // returns untouched, by design) yields one medialess
            // entry no matter how many tuples were requested; that
            // argument cannot serve a non-final position at all.
            //
            // `error_log()` rather than a throw: a styleguide that
            // dies on a fixture typo is worse than one that renders
            // and complains, and this mirrors how the
            // `component_*` / `page_*` misses already report.
            if ($kept === 0 && $item !== [] && $key !== $lastKey) {
                error_log(sprintf(
                    'merge_resizer(): argument #%d contributed no variants and was dropped — '
                    . 'all %d of its entries lack a `media` key, and non-final arguments keep '
                    . 'only media-queried ones. Give it at least one NON-LAST tuple with a '
                    . 'non-empty numeric maxWidth (the last tuple of a `|resizer` call is always '
                    . 'the medialess fallback). Sources that pass through `|resizer` untouched, '
                    . 'such as animated GIFs, can only be used in the final position.',
                    $positions[$key],
                    count($item),
                ));
            }
        }
        return $images;
    }

    /**
     * Body of the `placeholder()` function.
     *
     * @param array<string, mixed> $opts
     * @return list<array<string, mixed>>
     *
     * @internal Declared in {@see \Parisek\Styleguide\Twig\StyleguideTwigExtension}.
     */
    public static function placeholder(array $opts = []): array
    {
        return Placeholder::generate($opts);
    }

    /**
     * Body of the `|resizer` filter — the orientation-map entry point that
     * dispatches into {@see resizerFilter()}.
     *
     * @internal Declared in {@see \Parisek\Styleguide\Twig\StyleguideTwigExtension}.
     */
    public static function resizer(mixed $value, mixed ...$sizes): mixed
    {
        $first = $sizes[0] ?? null;
        $isOrientationMap = count($sizes) === 1
            && is_array($first)
            && (
                array_key_exists('landscape', $first)
                || array_key_exists('portrait', $first)
                || array_key_exists('square', $first)
            );
        if ($isOrientationMap) {
            if (!is_array($value)) {
                return $value;
            }
            $bucket = self::classifyAspect($value);
            // `landscape` is the documented fallback when the
            // matched bucket is empty / absent. Null-coalescing
            // alone isn't enough — it only kicks in on `null` /
            // absent keys, but `square => []` would short-circuit
            // to `[]` and skip the landscape fallback. Treat
            // empty-or-non-array as "no tuples in this bucket"
            // before deciding whether to fall through.
            $matched = $first[$bucket] ?? null;
            $tuples = (is_array($matched) && !empty($matched))
                ? $matched
                : ($first['landscape'] ?? null);
            if (!is_array($tuples) || empty($tuples)) {
                return $value;
            }
            return self::resizerFilter($value, ...$tuples);
        }
        // Tuples mode — historical behaviour.
        return self::resizerFilter($value, ...$sizes);
    }

    /**
     * Body of the `|cachebust` filter. See the extended rationale on
     * {@see \Parisek\Styleguide\Twig\StyleguideTwigExtension::getFilters()}.
     *
     * `$staticPath` was a `use ($staticPath)` capture while this lived inside
     * the registration method. It is a parameter now because the extension
     * that declares the filter holds the config and binds it — the value is
     * fixed at construction, so it never belonged in the runtime.
     *
     * @internal Declared in {@see \Parisek\Styleguide\Twig\StyleguideTwigExtension}.
     */
    public static function cachebust(mixed $url, string $staticPath): mixed
    {
        if (!is_string($url) || $url === '' || !str_starts_with($url, '/')) {
            return $url;
        }
        $relativeUrl = ltrim((string) parse_url($url, PHP_URL_PATH), '/');
        $dir = $staticPath;
        // Walk up max 6 levels — covers `wp-content/themes/<theme>/static`
        // (3 hops to docroot) and `web/themes/custom/<theme>/static`
        // (3 hops). 6 leaves headroom for nested fork projects.
        for ($i = 0; $i < 6 && $dir !== '' && $dir !== '/' && $dir !== '.'; $i++) {
            $candidate = $dir . '/' . $relativeUrl;
            if (is_file($candidate)) {
                $mtime = @filemtime($candidate);
                if ($mtime !== false) {
                    $sep = str_contains($url, '?') ? '&' : '?';
                    return $url . $sep . 'v=' . $mtime;
                }
            }
            $dir = dirname($dir);
        }
        return $url;
    }

    /**
     * Locale-light date formatter. Default output is the project's
     * canonical "j. n. Y" (Czech short-date) layout; pass
     * `'custom'` with a `format` to emit any PHP date() pattern.
     * Accepts integer timestamps, numeric strings, or ISO/RFC
     * strings that strtotime() can parse.
     *
     * @internal Body of the `|format_date` filter, declared in
     *           {@see \Parisek\Styleguide\Twig\StyleguideTwigExtension}.
     */
    public static function formatDate(int|string $timestamp, string $type = 'medium', string $format = ''): string
    {
        if (is_string($timestamp) && !is_numeric($timestamp)) {
            // strtotime() returns false on parse failure; casting
            // false to int yields 0 → "1. 1. 1970", which is a
            // misleading "successful" output. Return the original
            // string so the caller can see what didn't parse.
            $parsed = strtotime($timestamp);
            if ($parsed === false) {
                return $timestamp;
            }
            $timestamp = $parsed;
        } else {
            $timestamp = (int) $timestamp;
        }
        if ($type === 'custom' && $format !== '') {
            return date($format, $timestamp);
        }
        return date('j. n. Y', $timestamp);
    }

    /**
     * Formats a `{ number, currency_code }` shape into the
     * project's canonical price string. CZK: `1 234 Kč`
     * (integer, narrow-space group, suffix). EUR: `€ 1 234,56`
     * (prefix, comma decimal, narrow-space group). Any other
     * currency falls through to the raw number — the project's
     * Twig template should never see an unknown currency, but a
     * passthrough is safer than throwing inside a filter.
     *
     * @internal Body of the `|custom_price_format` filter, declared in
     *           {@see \Parisek\Styleguide\Twig\StyleguideTwigExtension}.
     */
    public static function customPriceFormat(mixed $value): mixed
    {
        if (!is_array($value) || !isset($value['number'], $value['currency_code'])) {
            return $value;
        }
        return match ($value['currency_code']) {
            'CZK' => number_format((float) $value['number'], 0, ',', ' ') . ' Kč',
            'EUR' => '€ ' . number_format((float) $value['number'], 2, ',', ' '),
            default => $value['number'],
        };
    }

    /**
     * Register a Twig function, swallowing any `LogicException` from
     * `addFunction()`. See {@see registerBundledHelpers()} for why we can't
     * distinguish "duplicate name" from "extensions already initialized"
     * cleanly (Twig exposes both as a bare `LogicException` with only the
     * message text differing, and that text isn't a stable API — matching on
     * it to decide whether to rethrow broke once already). Swallow-and-defer:
     * never crash a consumer's boot because of a Twig internal-message
     * change; log to error_log() only when the message doesn't look like the
     * expected "already registered" collision, so the rare genuine-misuse
     * case (constructing Styleguide against an env that's already been used
     * to render) still leaves a breadcrumb for whoever's debugging it.
     *
     * Returns whether OUR function actually won the registration — `true`
     * when `addFunction()` succeeded, `false` on either failure shape
     * (duplicate name, or the extension set already locked). This return
     * value is how {@see registerBundledHelpers()} detects, for
     * `component_*`/`page_*` specifically, that the render observer did NOT
     * get wired into a consumer-supplied environment — see
     * `$this->unobservableFunctions` and {@see renderObserved()}. No
     * internals reflection needed: the ordinary `addFunction()` call this
     * method already makes for every other helper is itself sufficient
     * detection, because success/failure IS the fact renderObserved() needs.
     */
    private function tryAddFunction(Environment $twig, TwigFunction $function): bool
    {
        try {
            $twig->addFunction($function);
            $this->acceptedRegistrations++;
            return true;
        } catch (\LogicException $e) {
            $this->recordRegistrationFailure($function->getName(), $e);
            return false;
        }
    }

    /**
     * Sibling of {@see tryAddFunction()} for filters.
     */
    private function tryAddFilter(Environment $twig, TwigFilter $filter): bool
    {
        try {
            $twig->addFilter($filter);
            $this->acceptedRegistrations++;
            return true;
        } catch (\LogicException $e) {
            $this->recordRegistrationFailure($filter->getName(), $e);
            return false;
        }
    }

    /**
     * Record a registration Twig refused, whatever it said about why.
     *
     * Deliberately does NOT inspect the message. Commit 494cbc7 removed a
     * `str_contains($e->getMessage(), 'already registered')` test for a good
     * reason — it is a version-fragile match against Twig's internal wording,
     * and the failure mode is nasty: reword the string upstream and a
     * legitimate duplicate-name collision starts being read as something else.
     *
     * {@see refuseALockedEnvironment()} discriminates by COUNT instead, which
     * needs no wording at all.
     */
    private function recordRegistrationFailure(string $name, \LogicException $e): void
    {
        $this->refusedRegistrations[$name] = $e->getMessage();
    }

    /**
     * Refuse to hand back a `Styleguide` whose helpers never arrived.
     *
     * Until now this failed quietly. A consumer whose environment was already
     * initialised got a working-looking object with `component_*`,
     * `placeholder()`, `styleguide_data()` and `|cachebust` simply absent; the
     * only trace was an `error_log()` line per helper, written after the
     * response had been served, into a file nobody watches. The first symptom
     * a human saw was an opaque Twig error in a template, a long way from the
     * cause.
     *
     * **The test is the count, not the message.** Twig raises one exception
     * class for both "this name is taken" and "this environment is closed",
     * and commit 494cbc7 deliberately stopped telling them apart by matching
     * `'already registered'` in the text — a version-fragile read of Twig's
     * internal wording. Reintroducing that match would be worse than the bug
     * it fixes: reword the string upstream and an ordinary duplicate-name
     * collision starts being reported as a locked environment, crashing a
     * WordPress consumer's boot over someone else's copy edit.
     *
     * Counting narrows it: a closed environment refuses EVERY registration.
     * But "none accepted" is not the same as "closed" — constructing
     * `Styleguide` twice against one environment refuses all of them too, as
     * duplicates, and that is a supported pattern with a test of its own
     * (`repeated_construction_does_not_duplicate_paths`). Counting alone
     * would break it.
     *
     * {@see environmentRefusesEverything()} settles the remaining ambiguity by
     * remembering which environments this package has already registered on,
     * so a second construction recognises its own footprint. No wording is
     * read and the environment is neither modified nor initialised.
     *
     * Throwing at all is a behaviour change, and a deliberate one: such a
     * consumer's styleguide was already broken, this only makes it say so. It
     * is safe to be loud now because there is somewhere to send them, which
     * {@see StyleguideTwigExtension} exists to provide. Shipping the refusal
     * before that remedy existed would have been a crash with no fix.
     */
    private function refuseALockedEnvironment(): void
    {
        self::$registeredEnvironments ??= new \WeakMap();

        if ($this->refusedRegistrations === [] || $this->acceptedRegistrations > 0) {
            return;
        }

        if (!$this->environmentRefusesEverything($this->twig)) {
            return;
        }

        $names = array_keys($this->refusedRegistrations);
        sort($names);

        throw new \RuntimeException(sprintf(
            "Styleguide: the Twig environment passed as `twig` accepted none of the package's "
            . "%d helpers (%s).\n\n"
            . "Twig refuses to register anything once an environment's extension set has been "
            . 'initialised, and reading a single function or filter from it is enough to do that '
            . '— which a framework that builds Twig as a compiled, lazily-booted service has '
            . "usually done before your code runs.\n\n"
            . "Register them yourself, before anything reads from the environment:\n\n"
            . "    \$twig->addExtension(new %s(\$config));\n\n"
            . 'Plus the extensions the package would have added — TypographyExtension, '
            . 'AttributeExtension, IntlExtension, StringExtension, DumpExtension — which are '
            . "registered first and refused just as hard.\n\n"
            . 'Do NOT register a StyleguideRuntime or a runtime loader: this package installs '
            . 'its own, and a loader registered before it wins by registration order, leaving '
            . "the helpers pointing at a runtime nothing configures.\n\n"
            . 'See README § "If your environment is already initialised". Twig said: %s',
            count($names),
            implode(', ', $names),
            StyleguideTwigExtension::class,
            reset($this->refusedRegistrations),
        ));
    }

    /**
     * Did this environment refuse everything, or does it simply already carry
     * our helpers from an earlier construction?
     *
     * Both look identical from {@see tryAddFunction()}: nothing accepted, one
     * `LogicException` class per name, separated only by a message this
     * package does not read (commit 494cbc7).
     *
     * Two earlier designs were rejected on review, and the reasons are worth
     * keeping:
     *
     * - Adding a randomly named probe function discriminated correctly but
     *   SUCCEEDED on an open environment and left the function behind, so
     *   every repeated construction grew the function set without bound.
     * - Asking `getFunction()` whether a refused name is present mutated
     *   nothing, but `getFunction()` initialises the extension set — so
     *   constructing twice permanently closed a consumer-owned environment
     *   and stopped them adding extensions afterwards.
     *
     * Both were attempts to interrogate the environment. Remembering our own
     * work is cheaper and touches nothing: an environment this package has
     * already registered helpers on is recorded here, and a later
     * construction that is refused everywhere recognises its own footprint.
     * The map is weak, so it never keeps an environment alive.
     *
     * Two things therefore count as "these are our own names": a previous
     * construction recorded in the map, and — caught late, by review — a
     * pre-registered {@see StyleguideTwigExtension}, which is the remedy this
     * whole refusal points consumers at. Without that second check the package
     * refused the very fix it recommends.
     *
     * What remains is a consumer who hand-registered every one of our names
     * without using the extension. They are refused, and the message lists
     * each name, so it is still true and actionable — someone holding all of
     * them has replaced the package's whole surface.
     */
    private function environmentRefusesEverything(Environment $twig): bool
    {
        // The README's own remedy. A consumer who registered the extension
        // while the environment was still open has every helper in place, so
        // of course nothing here was accepted — every name is taken, by us.
        // Refusing them would punish the exact fix this refusal points at.
        //
        // `hasExtension()` reads the extension list without initialising it,
        // unlike `getFunction()`.
        if ($twig->hasExtension(StyleguideTwigExtension::class)) {
            return false;
        }

        return !isset(self::$registeredEnvironments[$twig]);
    }

    /**
     * {@see registerBundledExtensions()}, with the diagnostic a closed
     * environment deserves.
     *
     * That method adds extensions with a bare `addExtension()` and no tolerant
     * wrapper, so on an initialised environment it throws on the first one the
     * consumer has not already registered — and Twig's message names that
     * extension. Which misleads: the extension is not missing, and whoever
     * reads it goes looking for a dependency that is already installed. The
     * real cause is the same lock {@see refuseALockedEnvironment()} reports,
     * reached a few lines earlier because extensions register before helpers.
     *
     * The wrapper SUGGESTS the cause rather than asserting it, and keeps
     * Twig's exception as `$previous`. Asserting would mean reading Twig's
     * wording, which is exactly what commit 494cbc7 established this package
     * does not do.
     */
    private function registerBundledExtensionsOrExplain(Environment $twig): void
    {
        try {
            $this->registerBundledExtensions($twig);
        } catch (\LogicException $e) {
            throw new \RuntimeException(
                'Styleguide: the Twig environment passed as `twig` would not accept the '
                . "package's extensions.\n\n"
                . 'The message below may name an extension. That is usually not the problem: an '
                . 'environment refuses every registration once its extension set has been '
                . 'initialised, and reading a single function or filter from it is enough to do '
                . "that.\n\n"
                . 'If your framework initialises Twig before your code runs, register these '
                . "yourself while it is still open, alongside StyleguideTwigExtension:\n\n"
                . "    Parisek\Twig\TypographyExtension\n"
                . "    Parisek\Twig\AttributeExtension\n"
                . "    Twig\Extra\Intl\IntlExtension\n"
                . "    Twig\Extra\String\StringExtension\n"
                . "    Symfony\Bridge\Twig\Extension\DumpExtension\n\n"
                . 'See README § "If your environment is already initialised". Twig said: '
                . $e->getMessage(),
                0,
                $e,
            );
        }
    }

    /**
     * Invoke a registered Twig function by name, returning $fallback when the
     * function is absent or its callable can't be resolved.
     *
     * The translators (`__`/`_x`/`_n`/`_nx`) are registered just before the
     * typography aliases call this, so the fallback is unreachable at runtime
     * for the bundled ones — it exists because Twig's `getFunction()` and `getCallable()`
     * are both nullable in the type signature, and the project bans
     * ignore-annotations / `assert()` for narrowing.
     *
     * @param list<mixed> $args
     *
     * @internal Reachable from StyleguideRuntime; widened from private for the
     *           Twig runtime. Not a consumer surface.
     */
    public static function invokeTwigFunction(Environment $twig, string $name, array $args, string $fallback): string
    {
        $function = $twig->getFunction($name);
        $callable = $function?->getCallable();

        // The bundled translators are runtime callables, `[Runtime::class,
        // 'method']`: a class-string and a non-static method, which
        // `is_callable()` rejects. Twig resolves them through its runtime
        // loaders, so do the same. Without this every `…t` alias fell back to
        // the source string and never translated, whatever the catalogue held.
        // Twig prepends the environment and the context for these options. The
        // environment is at hand, so prepend it exactly as Twig would. The
        // context is not: the aliases never receive it, so a translator that
        // asks for it cannot be called correctly, and keeps the source string.
        if (null !== $function && $function->needsContext()) {
            return $fallback;
        }
        if (null !== $function && $function->needsEnvironment()) {
            array_unshift($args, $twig);
        }

        if (is_array($callable) && is_string($callable[0] ?? null) && !is_callable($callable)) {
            try {
                $callable = [$twig->getRuntime($callable[0]), $callable[1] ?? ''];
            } catch (\Twig\Error\RuntimeError) {
                return $fallback;
            }
        }

        return is_callable($callable) ? (string) $callable(...$args) : $fallback;
    }

    /**
     * Classifies a placeholder/CMS image's orientation by `width / height`
     * ratio with a default ±0.1 tolerance band around 1:1. Public surface
     * is the orientation-mode shape of the `|resizer` Twig filter — this
     * helper stays private because consumers needing the bucket outside
     * Twig should call the upstream `Resizer::classifyAspect()` on the
     * WordPress runtime, where the same method is intentionally exposed.
     *
     * Missing-metadata / non-numeric / zero-dimension sources fall back to
     * `landscape` so legacy assets (pre-ACF imports, SVG without intrinsic
     * dimensions) keep the kit's historical wide-crop default. Components
     * adopting the new filter don't silently shift their rendering for
     * legacy assets.
     * @param array<string, mixed> $image
     */
    private static function classifyAspect(array $image, float $tolerance = 0.1): string
    {
        $first = $image[0] ?? null;
        if (!is_array($first)) {
            return 'landscape';
        }
        $rawW = $first['width'] ?? null;
        $rawH = $first['height'] ?? null;
        $w = is_numeric($rawW) ? (float) $rawW : 0.0;
        $h = is_numeric($rawH) ? (float) $rawH : 0.0;
        if ($w <= 0 || $h <= 0) {
            return 'landscape';
        }
        // Cross-multiplication form of `abs($w/$h - 1) <= $tolerance`. Stays
        // exact at the band boundary for integer dimensions (both CMS imports
        // and our placeholder() output always are): IEEE 754 represents
        // 1100/1000 as 1.1 + 8.88e-17, which would trip the naïve `<=` to
        // false at the exact 10 % edge. Cross-multiplying keeps the comparison
        // in integer/scaled-float arithmetic and makes the boundary inclusive
        // as the spec promises.
        if (abs($w - $h) <= $tolerance * $h) {
            return 'square';
        }
        return $w > $h ? 'landscape' : 'portrait';
    }

    /**
     * `<picture>` source-set builder. Each requested size becomes one
     * `<source>` with a `min-width` media query, except the last which is
     * the bare fallback consumed as `<img>`.
     *
     * Two input kinds, one output shape (issue #70):
     *  - `placeholder()` fixtures (marked by `_placeholderOpts`) — each
     *    variant re-generates the SVG at the tuple's exact dimensions, so
     *    it's trivial to see which source the browser chose.
     *  - Real fixture images — each variant reuses the ORIGINAL `src`
     *    (the styleguide has no image pipeline and doesn't need one) but
     *    carries the tuple's declared `width`/`height`/`media`. The DOM
     *    then mirrors the multi-source markup the CMS resizer emits in
     *    production, which is what DOM-structural checks (tailwind-base
     *    `picture.contract.js`) assert against.
     *
     * Animated-GIF parity: production (timber-kit `Resizer::$skip_animated`)
     * returns animated sources untouched — re-encoding would flatten them
     * to frame 0. The styleguide can't cheaply prove animation (src is a
     * URL, not a readable path), so ANY `.gif` fixture passes through
     * whole. A static GIF fixture loses nothing real (same file either
     * way), and an animated one renders exactly like production.
     */
    private static function resizerFilter(mixed $value, mixed ...$sizes): mixed
    {
        if (!is_array($value) || empty($value) || empty($sizes)) {
            return $value;
        }
        // Guard against CMS image shapes that arrive as associative arrays
        // (`{src: …, alt: …}` directly, not wrapped in a list). Without this
        // the `_placeholderOpts` lookup would throw on undefined offset.
        // Real placeholder() output is always a list with at least `[0]` set.
        if (!isset($value[0]) || !is_array($value[0])) {
            return $value;
        }
        $base = $value[0];
        $baseOpts = $base['_placeholderOpts'] ?? null;
        $baseW = (float) ($base['width'] ?? 0);
        $baseH = (float) ($base['height'] ?? 0);
        if ($baseOpts) {
            // Placeholder regeneration needs a concrete aspect to derive a
            // missing tuple axis from — placeholder() always provides both.
            if ($baseW <= 0 || $baseH <= 0) {
                return $value;
            }
        } else {
            // Real image. Animated-GIF passthrough parity — see docblock.
            $src = (string) ($base['src'] ?? '');
            $type = (string) ($base['type'] ?? '');
            if ($type === 'image/gif' || preg_match('/\.gif(\?|#|$)/i', $src) === 1) {
                return $value;
            }
        }
        // Real images without usable width/height metadata (legacy fixtures,
        // SVG) keep a null aspect: variants are then emitted with only the
        // tuple axes that were explicitly provided, never derived.
        $aspect = ($baseW > 0 && $baseH > 0) ? $baseW / $baseH : null;

        // Pre-filter the requested sizes to valid (positive, numeric) tuples
        // so the cascade below can trust `count - 1` to mark the fallback.
        $valid = [];
        foreach ($sizes as $size) {
            // The third tuple element is the viewport min-width at which
            // this <source> becomes the chosen variant (passed through to
            // `(min-width: Npx)` in the media query below). The historical
            // tailwind-base API names this tuple slot `maxW` — preserved
            // here only at the public boundary; internally we read it as
            // `$minW` to match the `(min-width: ...)` semantics.
            [$w, $h, $minW] = array_pad((array) $size, 3, '');
            $w = is_numeric($w) ? (int) $w : null;
            $h = is_numeric($h) ? (int) $h : null;
            if (($w === null || $w <= 0) && ($h === null || $h <= 0)) {
                continue;
            }
            // Derive the missing axis from the source aspect when known;
            // with no aspect (real image without metadata) keep it null and
            // emit the variant with the provided axis only.
            if (($h === null || $h <= 0) && $aspect !== null) {
                $h = (int) round($w / $aspect);
            }
            if (($w === null || $w <= 0) && $aspect !== null) {
                $w = (int) round($h * $aspect);
            }
            $valid[] = [$w, $h, $minW];
        }
        if (!$valid) {
            return $value;
        }

        $lastIdx = count($valid) - 1;
        $entries = [];
        foreach ($valid as $i => [$w, $h, $minW]) {
            if ($baseOpts) {
                // Re-call placeholder() at the variant's dimensions so each
                // <source> renders an SVG sized exactly to the breakpoint —
                // makes it trivial to see which source the browser chose.
                $opts = $baseOpts;
                $opts['width'] = $w;
                $opts['height'] = $h;
                $opts['label'] = true;
                unset($opts['aspect']);
                $variant = Placeholder::generate($opts)[0];
                unset($variant['_placeholderOpts']);
            } else {
                // Real image: same src for every variant, only the declared
                // dimensions differ — the browser downloads one file, the
                // DOM mirrors production's per-tuple <source> structure.
                $variant = $base;
                unset($variant['media']);
                if ($w !== null && $w > 0) {
                    $variant['width'] = $w;
                } else {
                    unset($variant['width']);
                }
                if ($h !== null && $h > 0) {
                    $variant['height'] = $h;
                } else {
                    unset($variant['height']);
                }
            }
            if ($minW !== '' && is_numeric($minW) && $i < $lastIdx) {
                $variant['media'] = sprintf('(min-width: %dpx)', (int) $minW);
            }
            $entries[] = $variant;
        }
        return $entries;
    }

    /**
     * Shared render path for `component_*` / `page_*`. Resolves
     * `<namespace>/<name>/<name>.twig`; on miss falls back to the project's
     * `@component/alert/alert.twig` with an error message; if that also
     * misses, returns a bare inline error. `_` in the function name is
     * normalised to `-` to match the directory convention
     * (`component_header_menu` → `@component/header-menu/header-menu.twig`).
     * @param array<string, mixed> $content
     * @param array<string, mixed> $context
     *
     * @internal Reachable from StyleguideRuntime; widened from private for the
     *           Twig runtime. Not a consumer surface.
     */
    public static function renderNamespaced(
        Environment $env,
        array $context,
        string $namespace,
        string $template_name,
        array $content,
        string $kindLabel,
        RenderObserver $observer,
    ): string {
        $normalised = str_replace('_', '-', $template_name);

        // ONLY a genuine miss falls back. A LoaderError means the file is not
        // there — the case the alert below actually describes. Every other
        // throw (SyntaxError: the template exists and does not compile;
        // RuntimeError: it compiled and blew up while rendering) propagates to
        // Renderer::render(), which turns it into HTTP 500 plus the real
        // message.
        //
        // Catching \Throwable here defeated that: a template with a fatal Twig
        // syntax error was reported as "not found", served 200, and the actual
        // parser message only reached error_log. Renderer's 500 path — added
        // precisely so "a health check or CI smoke test polling
        // /render/component/<id>" cannot see success for a broken component —
        // could never fire, because the throw was already swallowed one layer
        // below it. Downstream, eleven templates shipped broken for days with
        // every check green (portadesign/tailwind-base, 2026-07).
        //
        // Caveat worth knowing, not worth guarding: FilesystemLoader also
        // raises LoaderError for its path-traversal check, so that would report
        // as "not found" too. Unreachable from here — both interpolated tokens
        // are fixed by the caller and `$normalised` has its underscores
        // rewritten, leaving no user-controlled path segment.
        //
        // The render() call is deliberately OUTSIDE the try: a LoaderError
        // raised by a nested {% include %} while rendering is a failure of THIS
        // template, not evidence that this template is missing, and must not be
        // relabelled as one.
        try {
            $template = $env->load("$namespace/$normalised/$normalised.twig");
        } catch (\Twig\Error\SyntaxError $e) {
            // Exists but does not compile. Logged for the same reason as the
            // render failure below, then rethrown so Renderer::render() can
            // turn it into a 500 with the real parser message.
            error_log(sprintf(
                '[parisek/styleguide] %s template "%s" does not compile: %s',
                $kindLabel,
                $normalised,
                $e->getMessage(),
            ));
            throw $e;
        } catch (LoaderError $e) {
            // Genuine miss — the only case the alert fallback describes.

            error_log(sprintf('[parisek/styleguide] %s template "%s" missing: %s', $kindLabel, $normalised, $e->getMessage()));
            try {
                $alert = $env->load('@component/alert/alert.twig');
                return $alert->render(array_merge($context, [
                    'content' => [
                        'type' => 'error',
                        'container' => 'container',
                        'message' => sprintf('%s template <strong>%s.twig</strong> not found', $kindLabel, $normalised),
                    ],
                ]));
            } catch (\Throwable $inner) {
                error_log(sprintf('[parisek/styleguide] alert fallback also failed: %s', $inner->getMessage()));
                return sprintf(
                    '<div>%s template <strong>%s.twig</strong> not found</div>',
                    htmlspecialchars($kindLabel, ENT_QUOTES, 'UTF-8'),
                    htmlspecialchars($normalised, ENT_QUOTES, 'UTF-8'),
                );
            }
        }

        // Record this call BEFORE rendering — depth-at-entry is what marks a
        // call "direct" (nothing on the stack yet) vs "nested" (something
        // is), and the parent name has to be read off the stack as it stood
        // right before this call pushed onto it. The `finally` mirrors
        // Renderer::renderInner()'s own reset pattern: the stack pops
        // whether the render below succeeds or throws, so a component that
        // fails mid-render never leaves a stale entry that would misreport
        // its siblings as nested inside it.
        $observer->enter($normalised, $content);
        try {
            try {
                return $template->render(array_merge($context, ['content' => $content]));
            } catch (\Throwable $e) {
                // Log, then RETHROW. The miss path above logs, and a production
                // consumer whose CMS or proxy swallows the 500 body would
                // otherwise be left with an unexplained failure and no
                // server-side trace at all — strictly less diagnosable than the
                // behaviour this change replaced, which at least logged.
                error_log(sprintf(
                    '[parisek/styleguide] %s template "%s" failed to render: %s',
                    $kindLabel,
                    $normalised,
                    $e->getMessage(),
                ));
                throw $e;
            }
        } finally {
            $observer->exit();
        }
    }

    /**
     * The manifest key both runtimes look up for the built JS entry.
     *
     * The Vite INPUT path, which is what Vite writes the record under. Same
     * string as `StarterBase::ENTRY_MANIFEST_KEY` in `parisek/timber-kit` and
     * `VITE_ENTRY_KEY` in tailwind-base's `sync-styleguide` — three places
     * decide which file is the entry, and they must not disagree.
     */
    private const VITE_ENTRY_KEY = 'src/js/script.js';

    /**
     * Whether a built entry filename carries a content hash.
     *
     * Mirrors `Parisek\TimberKit\StarterBase::isContentHashedEntryFile()` so the
     * two runtimes agree on what "already immutable" means. Matches
     * `script.B-Kb6C8P.min.js` and `script.B-Kb6C8P.js`; rejects a plain
     * `script.js`, which needs its cache-busting query.
     *
     * Applied only to the JS entry — never to CSS or font URLs, where a
     * two-dot name would match this shape without being content-addressed.
     */
    private static function isContentHashedEntryFile(string $file): bool
    {
        return preg_match('/\.[A-Za-z0-9_-]{8,}(?:\.min)?\.js$/', $file) === 1;
    }

    /**
     * Substitute the built filename for the logical one in `iframe.js`.
     *
     * `styleguide.yaml` names `/dist/js/script.js`. Once the consumer's build
     * hashes its entry that file does not exist, and the iframe loads nothing —
     * silently, because the shell still renders and the missing script is a
     * 404 nobody watches.
     *
     * WHY THE YAML KEEPS THE LOGICAL NAME. The hash changes on every build, so
     * a yaml holding it is stale the moment anyone rebuilds without re-running
     * `sync-styleguide`. One place knows the hash — the manifest beside the
     * bundle — and every consumer resolves through it.
     *
     * Returns the config unchanged whenever anything is unclear: no
     * `static_path`, no manifest, a manifest that does not name this entry, or
     * a named file that is not on disk. A theme that has not rebuilt keeps
     * working exactly as before, which is what lets this ship ahead of the
     * build change.
     *
     * @param array<string, mixed> $iframe
     * @return array<string, mixed>
     */
    private function resolveIframeEntry(array $iframe): array
    {
        $url = $iframe['js'] ?? null;
        if (!is_string($url) || trim($url) === '') {
            return $iframe;
        }

        // Root-relative only — the same gate `cachebust` applies, and omitting
        // it was a real defect: a LOCAL manifest rewrote
        // `https://cdn.example.com/dist/js/script.js` to a local hash, because
        // only the path was ever inspected. `//host/path` is caught by the
        // second test; it is protocol-relative, i.e. also remote.
        if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return $iframe;
        }

        $staticPath = (string) ($this->config['static_path'] ?? '');
        if ($staticPath === '') {
            return $iframe;
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        // A trailing slash means the URL names a directory, not a file. Without
        // this, `/dist/js/` is read as though `js` were the filename and the
        // search moves up to `/dist/.vite` — where an unrelated manifest would
        // be free to rewrite it.
        if ($path === '' || str_ends_with($path, '/')) {
            return $iframe;
        }

        // Only the LOGICAL entry is rewritten. The decision was made from the
        // URL's directory alone, so `/dist/js/admin.js` beside a valid manifest
        // became the script entry's hash — a second bundle silently replaced by
        // the first. `main.js`, which `sync-styleguide` still emits as an
        // alternative, hit the same path.
        if (basename($path) !== basename(self::VITE_ENTRY_KEY)) {
            return $iframe;
        }

        $relative = ltrim($path, '/');
        $directory = dirname($relative);
        // A bare `/script.js` has no directory to look beside. Resolving it
        // would mean searching every level from `static_path` upward for any
        // manifest at all, which is how an unrelated ancestor build gets
        // selected. Left unresolved deliberately.
        if ($directory === '.' || $directory === '') {
            return $iframe;
        }

        // Walk up from static_path the same way `cachebust` does — the yaml path
        // is docroot-relative and the docroot sits somewhere above us.
        $dir = $staticPath;
        for ($i = 0; $i < 6 && $dir !== '' && $dir !== '/' && $dir !== '.'; $i++) {
            $jsDir = $dir . '/' . $directory;
            $manifest = $jsDir . '/.vite/manifest.json';

            if (is_readable($manifest)) {
                $built = self::entryFileFromManifest($manifest, $jsDir);
                if ($built !== null) {
                    // Carry the query and fragment across. A consumer may have
                    // put a cache-buster or an anchor on the yaml value, and
                    // dropping it silently changes the URL it asked for.
                    $suffix = substr($url, strlen($path));
                    $iframe['js'] = rtrim(dirname($path), '/') . '/' . $built . $suffix;
                    // The built name carries a content hash, so the URL is
                    // already immutable and `cachebust` must leave it alone.
                    // Appending `?v=<mtime>` on top produces a SECOND url for
                    // one file: the chunk that imports the entry names it
                    // without a query, the shell names it with one, and the
                    // browser fetches and parses the whole bundle twice.
                    // Measured on tailwind-base after the entry was hashed:
                    // `script.<hash>.min.js?v=…` and `script.<hash>.min.js`,
                    // 120879 B each, on every preview load.
                    //
                    // Being manifest-resolved is NOT the same as being hashed.
                    // `entryFileFromManifest()` accepts any existing `.js`
                    // basename, and a consumer may keep `entryFileNames:
                    // 'script.js'` while still emitting a manifest — that file
                    // resolves, carries no hash, and would then never be busted
                    // again. Stale JavaScript under a long `max-age` is a worse
                    // failure than the duplicate request this removes, so the
                    // filename is checked rather than assumed.
                    //
                    // The check is confined to the JS ENTRY, which is the same
                    // narrow input `parisek/timber-kit` inspects
                    // (`StarterBase::isContentHashedEntryFile()`, then
                    // `$hashed ? null : $ver`). It deliberately does NOT live in
                    // `cachebust`: that filter also runs on `iframe.css` and
                    // font stylesheets, where an ordinary two-dot name matches
                    // the same shape and a false positive would strip busting
                    // from an asset that needs it.
                    if (self::isContentHashedEntryFile($built)) {
                        $iframe['js_hashed'] = true;
                    }
                    return $iframe;
                }
                return $iframe;
            }

            $dir = dirname($dir);
        }

        return $iframe;
    }

    /**
     * Read the built entry filename out of a Vite manifest.
     *
     * Mirrors `StarterBase::isUsableEntryFile()`: a bare filename, a `.js`
     * suffix, and present on disk. This decides what to SERVE and that one
     * decides what to ENQUEUE — a manifest either would refuse has to be
     * refused by both, or the disagreement is itself the defect.
     *
     * @return string|null Filename inside `$jsDir`, or null when unusable.
     */
    private static function entryFileFromManifest(string $manifest, string $jsDir): ?string
    {
        // Silenced deliberately, and only here: `is_readable()` was checked a
        // moment ago, so the remaining failure is the file vanishing in
        // between. This renders an HTML document, where a PHP warning is
        // corrupted output rather than a log line — and the `false` return is
        // already handled below.
        $raw = @file_get_contents($manifest);
        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        $record = $decoded[self::VITE_ENTRY_KEY] ?? null;
        if (!is_array($record) || empty($record['isEntry'])) {
            return null;
        }

        $file = $record['file'] ?? '';
        if (!is_string($file) || $file === '' || basename($file) !== $file) {
            return null;
        }

        if (!str_ends_with(strtolower($file), '.js') || !is_file($jsDir . '/' . $file)) {
            return null;
        }

        return $file;
    }

    /**
     * Layer the package's template paths onto an existing Twig environment.
     *
     * The project's existing loader keeps every namespace it already owns
     * (`@component`, `@page`, `@styleguide`, …); the package adds `@project`
     * (for Renderer template lookup) and a non-namespaced path so
     * `render-cell.twig` / `styleguide-404.twig` resolve.
     *
     * If the existing loader is already a `FilesystemLoader`, we mutate it in
     * place. Otherwise (rare — Twig\Loader\ArrayLoader in tests, ChainLoader in
     * exotic setups) we wrap it in a `ChainLoader` with a fresh
     * `FilesystemLoader` carrying the package's paths.
     */
    private function attachLoaders(Environment $twig, TemplateRoots $roots): Environment
    {
        $existing = $twig->getLoader();
        $packagePath = __DIR__ . '/../templates';

        if ($existing instanceof FilesystemLoader) {
            if (!in_array('project', $existing->getNamespaces(), true)) {
                foreach ($roots->all() as $root) {
                    $existing->addPath($root, 'project');
                }
            }
            if (!in_array($packagePath, $existing->getPaths(), true)) {
                $existing->addPath($packagePath);
            }
            $this->registerConventionalNamespaces($existing, $roots);
            return $twig;
        }

        $packageLoader = new FilesystemLoader();
        foreach ($roots->all() as $root) {
            $packageLoader->addPath($root, 'project');
        }
        $packageLoader->addPath($packagePath);
        $this->registerConventionalNamespaces($packageLoader, $roots);
        $twig->setLoader(new ChainLoader([$existing, $packageLoader]));
        return $twig;
    }

    /**
     * Host functions whose concrete name is a catalogue entry:
     * `component_<id>` or `page_<id>` for an existing component or page.
     *
     * The package defines only the dynamic names, so each such function is a
     * host's, and Twig resolves it before the dynamic one. A host helper that
     * names no entry (`page_title()`) is not a render path and does not count.
     * An entry is an id the parser finds without the include filter: a
     * component that `components.include` hides is still one a listed one can
     * call, and an entry with only a marker file (ADR-0009) counts too. A
     * template a host loader resolves outside the catalogue roots does not.
     * Reading the functions initialises the environment: call it only where a
     * render follows.
     *
     * @return list<string>
     */
    private function concreteRenderPathOverrides(): array
    {
        $listed = null;
        $names = [];
        foreach (array_keys($this->twig->getFunctions()) as $name) {
            if (preg_match('/^(component|page)_([^*]+)$/', (string) $name, $m) !== 1) {
                continue;
            }
            // The same mapping as renderNamespaced().
            $id = str_replace('_', '-', $m[2]);
            // Scanned only when a name could be an entry: most environments
            // have none, and lint calls this once per fixture.
            $listed ??= self::unfilteredEntryIds($this->roots);
            if (isset($listed[$m[1]][$id])) {
                $names[] = $name . '()';
            }
        }
        sort($names);

        return $names;
    }

    /**
     * Component and page ids on disk, without the include filter.
     *
     * @return array{component: array<string, int>, page: array<string, int>}
     */
    private static function unfilteredEntryIds(TemplateRoots $roots): array
    {
        $parser = new ComponentParser($roots);

        return [
            'component' => array_flip(array_column($parser->listDirectories('component'), 'id')),
            'page' => array_flip(array_column($parser->listDirectories('page'), 'id')),
        ];
    }

    /**
     * Are `component_*` and `page_*` actually backed by THIS `Styleguide`'s
     * runtime, whatever the registration attempt reported?
     *
     * A failed registration is not by itself proof of an unobservable render.
     * A consumer following README § "If your environment is already
     * initialised" pre-registers {@see StyleguideTwigExtension}, so the package
     * cannot add its own copies — and does not need to, because the
     * extension's definitions resolve through {@see StyleguideRuntime} and the
     * runtime loader installed during construction hands them this instance,
     * with this observer.
     *
     * `hasExtension()` is NOT enough to decide that, which a review caught.
     * Twig initialises registered extensions before its staging extension, so
     * a consumer's own `component_*` function overrides the extension's while
     * `hasExtension()` still reports true — the trace would then look complete
     * while every call bypassed the observer. The effective callable is the
     * only honest answer.
     *
     * Reading it initialises the extension set, which is why this is asked
     * here and not during construction: by the time anyone calls
     * `renderObserved()` the environment is about to render anyway, so there
     * is nothing left to keep open.
     *
     * A consumer who registered their own `StyleguideRuntime` loader first
     * wins by registration order and would defeat this, so construction
     * refuses that outright — see {@see refuseAForeignRuntime()}.
     */
    private function observationIsWiredIn(): bool
    {
        foreach (['component_*' => 'renderComponent', 'page_*' => 'renderPage'] as $name => $method) {
            $callable = $this->twig->getFunction($name)?->getCallable();

            if (
                !is_array($callable)
                || ($callable[0] ?? null) !== StyleguideRuntime::class
                || ($callable[1] ?? null) !== $method
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The configuration a runtime answers for, as a value that can be
     * compared.
     *
     * Four keys change how a translator or a `…t` alias answers.
     * `translations_path` decides which catalogues exist, `source_locale`
     * which language the msgids are in, `default_locale` where a render starts
     * before `?locale=` narrows it — and `typography_config`, which a review
     * caught being missed: the `…t` aliases pipe translated text through the
     * environment's `typography` filter, and on a shared environment the first
     * instance's `TypographyExtension` is the one that stays, because
     * `hasExtension()` skips the second.
     *
     * Paths are resolved so two spellings of one directory compare equal.
     * `realpath()` returning false — a configured path that is not there —
     * falls back to the raw value, which still compares equal to itself.
     *
     * `json_encode` rather than joining on a delimiter, also from review: a
     * path may legitimately contain the delimiter, which makes the field
     * boundaries ambiguous and lets two different configurations produce one
     * string.
     */
    private function translationFingerprint(): string
    {
        $resolve = static function (mixed $value): string {
            $path = (string) ($value ?? '');

            return $path === '' ? '' : (realpath($path) ?: $path);
        };

        return json_encode([
            $resolve($this->config['translations_path'] ?? null),
            (string) ($this->config['source_locale'] ?? ''),
            (string) $this->config['default_locale'],
            $resolve($this->config['typography_config'] ?? null),
        ], \JSON_THROW_ON_ERROR);
    }

    /**
     * A `StyleguideRuntime` already reachable on this environment, if it is
     * one of ours to adopt.
     *
     * Called before the runtime loader is installed, so anything it finds was
     * put there by an earlier construction against the same environment.
     * Adopting is not a nicety: Twig caches the first runtime a loader returns,
     * so a second instance's own runtime would never be reached by any helper.
     *
     * `null` covers both "nothing registered it" and "something registered
     * something else" — the latter is {@see refuseAForeignRuntime()}'s business,
     * which runs after the loader is in place and can compare against the
     * instance this object actually ended up with.
     */
    private function adoptableRuntime(Environment $twig): ?StyleguideRuntime
    {
        self::$registeredEnvironments ??= new \WeakMap();

        // Only a runtime WE put there is adoptable. Without this check a
        // consumer's own loader would be adopted as well, which is the one
        // thing {@see refuseAForeignRuntime()} exists to prevent — their
        // runtime has no `Renderer` and no observer this object can reach, and
        // silently adopting it would turn a refusal into the exact silent
        // breakage the refusal was written for.
        if (!isset(self::$registeredEnvironments[$twig])) {
            return null;
        }

        try {
            $resolved = $twig->getRuntime(StyleguideRuntime::class);
        } catch (\Twig\Error\RuntimeError) {
            return null;
        }

        if (!$resolved instanceof StyleguideRuntime) {
            return null;
        }

        // Adoption carries the FIRST construction's catalogue and locale
        // resolver, because they live on the runtime. Identical configs — the
        // only reason anyone constructs twice — are unaffected. Differing ones
        // would render this object's pages with the other object's
        // translations, silently, while its constructor reported success. A
        // review called that what it is: accepting a configuration and then
        // ignoring it.
        //
        // So say so instead. Refusing is honest and leaves the consumer a
        // choice they can act on; carrying on would not.
        if (!$resolved->answersTo($this->translationFingerprint())) {
            throw new \RuntimeException(sprintf(
                'Styleguide: this Twig environment already carries a %s from an earlier '
                . "Styleguide whose translation configuration differs from this one's.\n\n"
                . 'Twig caches the first runtime a loader returns, so the two cannot both apply — '
                . 'this object would render using the earlier one\'s catalogue and locale while '
                . "reporting that its own were accepted.\n\n"
                . 'Either construct both with the same `translations_path`, `default_locale`, '
                . '`source_locale` and `typography_config`, or give this one its own `Twig\Environment`.',
                StyleguideRuntime::class,
            ));
        }

        return $resolved;
    }

    /**
     * Refuse an environment whose `StyleguideRuntime` is somebody else's.
     *
     * Twig resolves runtime loaders in registration order and caches the first
     * instance returned, so a loader registered before this package's wins.
     * The helpers then reach a runtime nothing configures: `styleguide_data()`
     * throws "no active render context" because its `Renderer` is never set,
     * and every observation lands in an observer `renderObserved()` does not
     * read.
     *
     * The README says not to register one. That is not a guard — a container
     * can be configured that way by accident, and the failure it produces is
     * silent and far from its cause, so it is checked rather than requested.
     */
    private function refuseAForeignRuntime(): void
    {
        self::$registeredEnvironments ??= new \WeakMap();

        try {
            $resolved = $this->twig->getRuntime(StyleguideRuntime::class);
        } catch (\Twig\Error\RuntimeError) {
            // No loader can resolve it. Nothing is wired to the wrong
            // instance, and any real problem surfaces at render time with
            // Twig's own message.
            return;
        }

        if ($resolved === $this->twigRuntime) {
            return;
        }

        throw new \RuntimeException(sprintf(
            'Styleguide: the Twig environment resolves %s to an instance this Styleguide does '
            . "not own.\n\n"
            . 'Twig resolves runtime loaders in registration order, so a loader registered before '
            . "this package's wins. The helpers then point at a runtime nothing configures: "
            . 'styleguide_data() cannot see the active Renderer, and renderObserved() records into '
            . "an observer it never reads.\n\n"
            . 'Remove that runtime loader. Registering %s is enough — this package installs the '
            . 'runtime itself, and can do so even on an already-initialised environment.',
            StyleguideRuntime::class,
            StyleguideTwigExtension::class,
        ));
    }

    /**
     * @api Render observation. Renders ONE fixture (`kind`/`slug`[/`variant`])
     *      and returns both the resulting HTML and the trace of every
     *      `component_*`/`page_*` invocation the render produced —
     *      observations, not judgement (see the design rationale in
     *      `docs/superpowers/specs/2026-08-08-styleguide-render-trace-api-design.md`
     *      in the `tailwind-base` repo): no flattening, no truthiness
     *      evaluation, no coverage computed. What counts as a defect is a
     *      consumer-owned decision; this method only reports what happened.
     *
     * Named `renderObserved()` — deliberately generic ("render observation"),
     * not `renderWithTrace()`/`inventory()`-style placeholders tied to any one
     * consumer's vocabulary. Lives on `Styleguide` rather than a new facade
     * because this class is already the package's one `@api`-covered surface
     * and already owns both collaborators (`$this->renderer`, `$this->parser`)
     * the method needs — a separate facade would only add an indirection with
     * nothing of its own to hide. `Renderer` stays fully `@internal`; nothing
     * about its own surface changes here.
     *
     * The recorder ({@see RenderObserver}) is wired into the `component_*`/
     * `page_*` Twig functions themselves (registered in
     * {@see registerBundledHelpers()}, which every `Styleguide` construction
     * runs), not layered on afterward by this method. That wiring IS
     * registration-order dependent, though: when a consumer supplies their
     * own Twig environment (the `twig` config key) with `component_*`/
     * `page_*` already registered — a WordPress theme does this because its
     * component templates need those functions before `Styleguide` ever
     * gets constructed — this package's own closures lose the registration
     * race and the recorder never sees a single call. That state is
     * detected at construction time (see `$this->unobservableFunctions`)
     * and this method REFUSES to run rather than return a silently
     * incomplete trace — see the check at the top of the method body.
     * `run()`'s HTTP path is unaffected: it doesn't consult
     * `$this->unobservableFunctions`, so the consumer's pre-registered
     * `component_*`/`page_*` keeps rendering exactly as before. A
     * package-built environment (the `twig` config key omitted) never hits
     * this: there is nothing pre-registered to collide with, so the
     * recorder is always wired in and every call above this point continues
     * to hold. Nesting/position is derived from a call-stack the observer
     * maintains across the recursive `renderNamespaced()` calls a nested
     * render produces (depth 0 = direct, depth > 0 = nested, with the
     * immediate parent's name attached) — see {@see RenderObserver} for the
     * full mechanism.
     *
     * `{% include '@component/<x>/<x>.twig' with {...} %}` bypasses the
     * recorder entirely — `include` is a Twig TAG compiled into the generated
     * template class, not a function this package can wrap. Rather than
     * silently missing that call, this method DECLARES it: a regex scan of
     * the top-level fixture's own Twig source (nested includes inside an
     * included file are not walked — a declared limitation, not a silent
     * one) finds `{% include '@component/<x>/<x>.twig' … %}` /
     * `{% include '@page/<x>/<x>.twig' … %}` shapes and adds one entry per
     * match to the returned `unobservable` list. See parisek/styleguide#119.
     *
     * `status` (added in 1.20.0) is the HTTP status `Renderer::render()`
     * itself would have emitted for this fixture: `200` for an ordinary
     * render, `404`/`500` for a fixture that fails to render (see
     * {@see \Parisek\Styleguide\Renderer::render()} and
     * parisek/styleguide#144, which moved that status off the
     * `http_response_code()` side effect and onto the returned `Result`).
     * A caller that needs to tell a failed render apart from a successful
     * one — `parisek/definition-kit`'s `FixtureAudit\Auditor` is the reason
     * this key exists — reads `status`, not `http_response_code()`: nothing
     * in `renderObserved()` calls that function any more, so reading it
     * after this method returns observes stale or unrelated state, not this
     * render's outcome. Adding the key is purely additive: existing callers
     * destructuring only `html`/`calls`/`unobservable` are unaffected.
     *
     * @param 'component'|'page'|'doc' $kind
     * `null_content` (added after 1.35.0) lists the `component_*()` / `page_*()`
     * calls that received `null` as content. `null` renders as `[]`, so the
     * matching `calls[].arguments` reads `[]`, the same as an intentional empty
     * array; this list is how a caller tells the two apart. One entry per
     * fixture, component and call site, each with the calling template and its
     * Twig line (`null` when the caller cannot be read off the backtrace).
     * `styleguide lint` reports it as the `null-content` rule. Purely
     * additive, like `status`.
     *
     * @return array{
     *   html: string,
     *   status: int,
     *   calls: list<array{component: string, arguments: array<string, mixed>, fixture: array{kind: string, slug: string, variant: string|null}, position: 'direct'|'nested', parent: string|null}>,
     *   unobservable: list<array{component: string|null, kind: 'component'|'page'|null, fixture: array{kind: string, slug: string, variant: string|null}, source: string, reason?: string}>,
     *   null_content: list<array{component: string, kind: 'component'|'page', fixture: array{kind: string, slug: string, variant: string|null}, caller: array{template: string|null, line: int|null}}>,
     * }
     * @throws \InvalidArgumentException When `$kind` isn't `component`/`page`/`doc`.
     * @throws UnobservableRenderException (a `LogicException`) When the host
     *         defines a concrete `component_<id>` / `page_<id>` for a
     *         catalogue entry, or when the supplied Twig environment already had
     *         `component_*`/`page_*` registered before `Styleguide` was
     *         constructed (or its extension set was already locked), so the
     *         render observer could not be wired in — this environment is
     *         not observable. See the class-level check below and the
     *         `$this->unobservableFunctions` docblock for how this is
     *         detected without reflecting into Twig internals.
     */
    public function renderObserved(string $kind, string $slug, ?string $variant = null): array
    {
        if ($this->unobservableFunctions !== [] && !$this->observationIsWiredIn()) {
            throw new UnobservableRenderException(sprintf(
                'Styleguide::renderObserved(): cannot observe this render — the package did not register %s. '
                . 'A host `addFunction()` of that name on the `twig` environment, or a locked extension set, '
                . 'was already present before Styleguide was constructed (ADR-0011). renderObserved() requires exclusive control '
                . 'of component_*/page_* to record a trace, and a partial/silent trace would be worse than this '
                . 'refusal. Fix: construct Styleguide with a pristine environment (omit the `twig` config key, '
                . 'the package builds its own), or, if a shared environment is required, do not '
                . 'addFunction() component_*/page_* on it — the package registers its own '
                . '(honouring any OTHER pre-registered helper, e.g. real WP __()) and both run() and '
                . 'renderObserved() work off the same wiring. This does not affect run()\'s HTTP path, which '
                . 'keeps rendering with the component_*/page_* Twig resolves.',
                implode(', ', $this->unobservableFunctions),
            ));
        }

        if (!in_array($kind, ['component', 'page', 'doc'], true)) {
            throw new \InvalidArgumentException(sprintf(
                'Styleguide::renderObserved(): kind must be one of component/page/doc, got "%s"',
                $kind,
            ));
        }

        // A concrete host `component_<id>` / `page_<id>` beats the dynamic
        // name in Twig's lookup, so those calls bypass the observer even when
        // the dynamic name is the package's. Asked here, where initialising
        // the environment is free.
        $concrete = $this->concreteRenderPathOverrides();
        if ($concrete !== []) {
            throw new UnobservableRenderException(sprintf(
                'Styleguide::renderObserved(): cannot observe this render — the host defines %s. Twig resolves '
                . 'a concrete name before component_*/page_*, so those calls bypass the package renderer and '
                . 'the trace would miss them. Fix: rename the host function, or keep it out of the environment '
                . 'the catalogue uses. run()\'s HTTP path is not affected.',
                implode(', ', $concrete),
            ));
        }

        $fixture = ['kind' => $kind, 'slug' => $slug, 'variant' => $variant];

        $renderConfig = [
            'project' => $this->yamlConfig['project'] ?? [],
            'iframe' => $this->resolveIframeEntry($this->yamlConfig['iframe'] ?? []),
            'base_url' => $this->publicBase(),
            'styleguide' => $this->yamlConfig,
        ];
        if ($variant !== null) {
            $renderConfig['variant'] = $variant;
        }

        $this->observer->arm($fixture);
        try {
            $result = $this->renderer->render($kind, $slug, $renderConfig, (string) $this->config['default_locale']);
            $html = $result->body ?? '';
            $status = $result->status;
        } finally {
            $observed = $this->observer->disarmWithNullContent();
        }

        $unobservable = $this->detectUnobservableIncludes($kind, $slug, $variant, $fixture);

        // No "non-empty HTML with an empty trace" assertion here (there used
        // to be one — see RenderObservedTest for the history). It guarded
        // against the recorder being bypassed by a pre-registered consumer
        // `component_*`/`page_*` — a state this method now refuses outright
        // at the top (see the `$this->unobservableFunctions` check above),
        // so by the time execution reaches this point the recorder is
        // guaranteed to have been wired into whatever render just happened.
        // The only way left to reach "non-empty HTML, empty trace" is a
        // fixture that is plain markup — content-only, no
        // component_*/page_*/include call at all — which a `doc/` fixture
        // (changelog, icon gallery, typography specimen) is BY DEFINITION.
        // Keeping the assertion would mean inventory() enumerating a doc and
        // renderObserved() throwing on it — a LogicException on legitimate
        // input, not a caught wiring bug.
        return [
            'html' => $html,
            'status' => $status,
            'calls' => $observed['calls'],
            'unobservable' => $unobservable,
            'null_content' => $observed['nullContent'],
        ];
    }

    /**
     * Parses the fixture's own Twig source with Twig's own lexer/parser
     * (`$this->twig->tokenize()` / `->parse()`) — NOT a regex — and walks the
     * resulting AST for `{% include '@component/<x>/<x>.twig' %}` (and the
     * `@page` equivalent). Actually capturing what such an include renders is
     * out of scope (see {@see renderObserved()}'s docblock) — this only
     * declares that an unobservable call exists, naming whatever
     * component/page id the include path names.
     *
     * Traverses INTO included templates, recursively: an include that does
     * NOT itself name a `@component/…`/`@page/…` self-consistent path (a
     * plain partial, e.g. `_row.twig`) is resolved and scanned in turn, so an
     * include buried inside an included partial (include-of-an-include) is
     * still found — a regex over the top-level source alone could never see
     * it. Cycle-guarded via `$visited` (absolute paths already scanned) so a
     * partial that includes itself, directly or via a longer cycle, cannot
     * loop forever.
     *
     * A non-constant include expression (`{% include some_var %}`,
     * `{% include 'prefix-' ~ name %}`) cannot be resolved statically — that
     * IS a blind spot, and per this API's contract a blind spot must be
     * DECLARED, never silently dropped. Such entries carry `component: null`
     * / `kind: null` plus a `reason` explaining why, rather than being
     * omitted from the result.
     *
     * @param 'component'|'page'|'doc' $kind
     * @param array{kind: string, slug: string, variant: string|null} $fixture
     * @return list<array{component: string|null, kind: 'component'|'page'|null, fixture: array{kind: string, slug: string, variant: string|null}, source: string, reason?: string}>
     */
    private function detectUnobservableIncludes(string $kind, string $slug, ?string $variant, array $fixture): array
    {
        $file = $this->resolveFixtureFile($kind, $slug, $variant);
        if ($file === null || !is_file($file)) {
            return [];
        }

        $visited = [];

        return $this->scanFileForUnobservableIncludes($file, $fixture, $visited);
    }

    /**
     * @param array{kind: string, slug: string, variant: string|null} $fixture
     * @param array<string, true> $visited Absolute paths already scanned in this call tree — cycle guard, passed by reference.
     * @return list<array{component: string|null, kind: 'component'|'page'|null, fixture: array{kind: string, slug: string, variant: string|null}, source: string, reason?: string}>
     */
    private function scanFileForUnobservableIncludes(string $file, array $fixture, array &$visited): array
    {
        $real = realpath($file) ?: $file;
        if (isset($visited[$real])) {
            return [];
        }
        $visited[$real] = true;

        $content = (string) file_get_contents($file);

        try {
            $module = $this->twig->parse($this->twig->tokenize(
                new \Twig\Source($content, $this->relativeTemplatePath($file), $file),
            ));
        } catch (\Twig\Error\Error) {
            // Can't parse this file's includes statically — the render path
            // (Styleguide::renderNamespaced()) will surface the same syntax
            // error through its own, already-tested 500 path. Nothing safe
            // to say about includes inside an unparseable file.
            return [];
        }

        $found = [];
        $this->walkNodeForIncludes($module, $file, $fixture, $found, $visited);

        return $found;
    }

    /**
     * @param array{kind: string, slug: string, variant: string|null} $fixture
     * @param list<array{component: string|null, kind: 'component'|'page'|null, fixture: array{kind: string, slug: string, variant: string|null}, source: string, reason?: string}> $found
     * @param array<string, true> $visited
     */
    private function walkNodeForIncludes(
        \Twig\Node\Node $node,
        string $currentFile,
        array $fixture,
        array &$found,
        array &$visited,
    ): void {
        if ($node instanceof \Twig\Node\IncludeNode) {
            $exprNode = $node->getNode('expr');

            if ($exprNode instanceof \Twig\Node\Expression\ConstantExpression) {
                $target = (string) $exprNode->getAttribute('value');

                // Group 1: `component`/`page`. Group 2: the id —
                // backreferenced via `\2` so only a SELF-consistent path
                // (`@component/<x>/<x>.twig`, the convention every
                // component_*/page_* call already relies on) is matched; an
                // include naming two different segments is a different
                // shape entirely and not a component_*/page_*-equivalent
                // call.
                if (preg_match('/^@(component|page)\/([a-zA-Z0-9_-]+)\/\2\.twig$/', $target, $m) === 1) {
                    $found[] = [
                        'component' => $m[2],
                        'kind' => $m[1],
                        'fixture' => $fixture,
                        'source' => $this->relativeTemplatePath($currentFile),
                    ];
                    // Deliberately NOT recursing into the included
                    // component's own template here — that template's own
                    // fixture (if it has one) is scanned separately via
                    // inventory(); this walk only cares about includes
                    // reachable from THIS fixture's own markup.
                } else {
                    // Not a component/page-equivalent include — e.g. a
                    // plain partial (`_row.twig`). Resolve it and recurse:
                    // the partial may itself include a component
                    // (include-of-an-include), which only shows up by
                    // actually walking into it.
                    $resolved = $this->resolveIncludeTarget($target, $currentFile);
                    if ($resolved !== null) {
                        foreach ($this->scanFileForUnobservableIncludes($resolved, $fixture, $visited) as $nested) {
                            $found[] = $nested;
                        }
                    }
                    // Unresolvable partial path (named but not found on
                    // disk): nothing to traverse into, and this is not
                    // itself a component/page-equivalent include, so no
                    // blind spot to declare for THIS node — Twig's own
                    // render path will raise the "template not found" error
                    // if this branch is actually reached at render time.
                }
            } else {
                // Non-constant (dynamic) include target — cannot be resolved
                // statically. Declared, not dropped: see this method's
                // docblock for why a silent omission here would be exactly
                // the "confidently wrong report" this API exists to avoid.
                $found[] = [
                    'component' => null,
                    'kind' => null,
                    'fixture' => $fixture,
                    'source' => $this->relativeTemplatePath($currentFile),
                    'reason' => 'dynamic include target — cannot be resolved statically',
                ];
            }
        }

        // Node::getIterator() (\IteratorAggregate<int|string, Node>) always
        // yields Node instances — no instanceof guard needed, and PHPStan
        // correctly flags one as always-true.
        foreach ($node as $child) {
            $this->walkNodeForIncludes($child, $currentFile, $fixture, $found, $visited);
        }
    }

    /**
     * Resolves an include target string to an absolute filesystem path, for
     * the recursive traversal in {@see walkNodeForIncludes()}. Two shapes:
     * a namespaced path (`@component/…`, `@page/…`, `@doc/…`) resolves
     * directly under `templates_path`; anything else is treated as relative
     * to the INCLUDING file's own directory, mirroring how a plain
     * (non-namespaced) `{% include %}` resolves in this package's own
     * `FilesystemLoader` setup (see {@see registerConventionalNamespaces()}).
     */
    private function resolveIncludeTarget(string $target, string $currentFile): ?string
    {
        if (preg_match('#^@(component|page|doc)/(.+)$#', $target, $m) === 1) {
            // Roots in order: the first one holding the file wins, as in Twig.
            foreach ($this->roots->all() as $root) {
                $candidate = rtrim($root, '/') . '/' . $m[1] . '/' . $m[2];
                if (is_file($candidate)) {
                    return $candidate;
                }
            }

            return null;
        }

        $candidate = dirname($currentFile) . '/' . $target;

        return is_file($candidate) ? $candidate : null;
    }

    /**
     * Mirrors `Renderer::renderInner()`'s own candidate resolution order
     * (variant sibling → default `styleguide.twig` → the component's own
     * `<slug>.twig`) so the file this method scans for `{% include %}` is
     * exactly the one that would actually render — duplicated rather than
     * reused because `Renderer::renderInner()` is `@internal`/private and
     * resolves against a `FilesystemLoader` path, not a plain filesystem
     * path this regex scan needs.
     */
    private function resolveFixtureFile(string $kind, string $slug, ?string $variant): ?string
    {
        // The owning root's folder only: no fixture comes from a second root.
        $root = $this->roots->isSingle() ? $this->roots->first() : $this->roots->ownerRoot($kind, $slug);
        if ($root === null) {
            return null;
        }
        $dir = rtrim($root, '/') . '/' . $kind . '/' . $slug;

        $candidates = [];
        if ($variant !== null && preg_match('/^[a-z0-9-]+$/', $variant) === 1) {
            $candidates[] = $dir . '/styleguide.' . $variant . '.twig';
        }
        $candidates[] = $dir . '/styleguide.twig';
        $candidates[] = $dir . '/' . $slug . '.twig';

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function relativeTemplatePath(string $absolutePath): string
    {
        if (!$this->roots->isSingle()) {
            return $this->roots->relative($absolutePath);
        }
        $base = rtrim($this->roots->first(), '/') . '/';

        return str_starts_with($absolutePath, $base) ? substr($absolutePath, strlen($base)) : $absolutePath;
    }

    /**
     * @internal For `styleguide doctor`. The `components.sections` resolver and
     *           the components of `templates_path` as they stand BEFORE
     *           `components.include` filters them; null without the key.
     *
     * @return array{sections: ComponentSections, components: list<array<string, mixed>>}|null
     */
    public function sectionsReport(): ?array
    {
        if ($this->componentSections === null) {
            return null;
        }

        return [
            'sections' => $this->componentSections,
            'components' => array_values((new ComponentParser($this->roots))->parseAll('component')),
        ];
    }

    /**
     * @internal Resolved paths, for `styleguide doctor` only.
     *
     * Doctor has to check that every configured path actually exists, and the
     * resolution rules — relative to the YAML's own directory, an empty string
     * opting out, the conventional namespaces derived from `static_path` — live
     * in `fromYaml()` and `registerConventionalNamespaces()`. Restating them in
     * the CLI would let the diagnostic and the runtime disagree, which is the
     * one thing a diagnostic must never do.
     *
     * `dist` is the root the SPA and its assets are served from. It is not a
     * consumer-settable key (`dist_path` is a run-truth key for tests), so
     * doctor cannot read it from the YAML.
     *
     * `helpers` is read off the built environment rather than off
     * {@see Twig\StyleguideTwigExtension}, because that extension is not the
     * whole story: `registerBundledExtensions()` also adds `create_attribute()`,
     * `|typography`, `dump()` and the Intl/String extras when their packages
     * are installed. A review caught doctor claiming to list "every helper"
     * while naming only the styleguide's own — so a consumer with its own
     * `create_attribute()` was never warned.
     *
     * `shadowed` lists the bundled helpers a host definition replaced, as
     * `name()` or `|name`. The host's version renders. Empty when the package
     * built the environment and `twig_extensions` is not set. On a locked
     * environment it also names a host `addFunction()` / `addFilter()`
     * ({@see lockedHostOverrides()}).
     *
     * @return array{dist: string, paths: array<string, string>, helpers: list<string>, shadowed: list<string>}
     */
    public function diagnostics(): array
    {
        $paths = [];
        foreach (['templates_path', 'static_path', 'translations_path', 'typography_config'] as $key) {
            $value = $this->config[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $paths[$key] = $value;
            } elseif ($key === 'templates_path' && is_array($value)) {
                foreach ($value as $index => $root) {
                    if (is_string($root) && $root !== '') {
                        $paths['templates_path[' . $index . ']'] = $root;
                    }
                }
            }
        }
        $namespaces = is_array($this->config['namespaces'] ?? null) ? $this->config['namespaces'] : [];
        foreach ($namespaces as $name => $path) {
            if (is_string($name) && $name !== '' && is_string($path) && $path !== '') {
                $paths['namespaces.' . $name] = $path;
            }
        }

        // Twig's own language — `range()`, `max()`, `|join` and the rest —
        // is subtracted by NAME rather than by skipping its extensions,
        // because the helpers that matter most are not on an extension at
        // all: in library mode the package adds them one at a time, which
        // puts them on Twig's staging extension, and `getExtensions()` does
        // not list that. Reading the environment and subtracting is the only
        // way to see both halves.
        $language = [];
        foreach ([new CoreExtension(), new EscaperExtension(), new OptimizerExtension()] as $extension) {
            foreach ($extension->getFunctions() as $function) {
                $language[$function->getName() . '()'] = true;
            }
            foreach ($extension->getFilters() as $filter) {
                $language['|' . $filter->getName()] = true;
            }
        }

        $helpers = [];
        foreach ($this->twig->getFunctions() as $function) {
            $helpers[$function->getName() . '()'] = true;
        }
        foreach ($this->twig->getFilters() as $filter) {
            $helpers['|' . $filter->getName()] = true;
        }

        $helpers = array_keys(array_diff_key($helpers, $language));
        sort($helpers);

        $shadowed = array_values(array_unique([...$this->shadowedHelpers, ...$this->lockedHostOverrides()]));
        sort($shadowed);

        return ['dist' => $this->distRoot, 'paths' => $paths, 'helpers' => $helpers, 'shadowed' => $shadowed];
    }

    /**
     * Bundled helpers a host `addFunction()` / `addFilter()` replaced on a
     * locked environment, as `name()` or `|name` (#297).
     *
     * On a locked environment the package registers nothing, so every name is
     * refused, and a host name looks the same as the closed set during
     * construction. Twig initialises the functions and filters added one at a
     * time after every extension, so the host's version renders. Only the
     * EFFECTIVE callable shows it, and reading that initialises the
     * environment. {@see diagnostics()} has already done so, so it costs
     * nothing here.
     *
     * Runs only when the package registered nothing. With one registration
     * accepted, {@see registerBundledHelpers()} already sorted the refusals.
     * A definition counts as the package's when it matches one of
     * {@see StyleguideTwigExtension} or of an extra on the environment
     * (`|format_date` of an `IntlExtension` registered after it is not a host
     * definition).
     *
     * @return list<string>
     */
    private function lockedHostOverrides(): array
    {
        if ($this->acceptedRegistrations > 0 || $this->refusedRegistrations === []) {
            return [];
        }

        $own = new StyleguideTwigExtension($this->config);
        $packageSide = [$own];
        foreach ($this->twig->getExtensions() as $class => $extension) {
            if ($extension instanceof StyleguideTwigExtension || in_array($class, self::PACKAGE_SIDE_EXTRAS, true)) {
                $packageSide[] = $extension;
            }
        }

        $known = ['functions' => [], 'filters' => []];
        foreach ($packageSide as $extension) {
            foreach ($extension->getFunctions() as $function) {
                $known['functions'][$function->getName()][] = self::callableFingerprint($function->getCallable());
            }
            foreach ($extension->getFilters() as $filter) {
                $known['filters'][$filter->getName()][] = self::callableFingerprint($filter->getCallable());
            }
        }

        $overrides = [];
        foreach ($own->getFunctions() as $function) {
            $name = $function->getName();
            $effective = $this->twig->getFunction($name)?->getCallable();
            if ($effective !== null && !in_array(self::callableFingerprint($effective), $known['functions'][$name], true)) {
                $overrides[] = $name . '()';
            }
        }
        foreach ($own->getFilters() as $filter) {
            $name = $filter->getName();
            $effective = $this->twig->getFilter($name)?->getCallable();
            if ($effective !== null && !in_array(self::callableFingerprint($effective), $known['filters'][$name], true)) {
                $overrides[] = '|' . $name;
            }
        }

        return $overrides;
    }

    /**
     * A value that is equal for two definitions of one callable.
     *
     * Each `getFilters()` call builds a new closure (`|cachebust`), so a
     * closure compares by where it is written, not by identity.
     */
    private static function callableFingerprint(mixed $callable): string
    {
        if ($callable instanceof \Closure) {
            $reflection = new \ReflectionFunction($callable);

            return 'closure:' . $reflection->getFileName() . ':' . $reflection->getStartLine();
        }
        if (is_array($callable)) {
            $target = is_object($callable[0] ?? null) ? get_class($callable[0]) : (string) ($callable[0] ?? '');

            return 'method:' . $target . '::' . (string) ($callable[1] ?? '');
        }

        return is_string($callable) ? 'function:' . $callable : 'other:' . get_debug_type($callable);
    }

    /**
     * @api Fixture inventory. Lists every renderable component/page/doc
     *      fixture the project's `templates_path` contains, in stable order
     *      — needed for a consumer's determinism assertion (two calls in the
     *      same process must return identical order).
     *
     * Reuses {@see ComponentParser::parseAll()} rather than re-globbing the
     * filesystem — variant naming (`styleguide.<variant>.twig`, the
     * underscore-prefixed-directory partial exclusion, `doc/`) is package
     * doctrine owned by `ComponentParser`, and restating it here would drift
     * the moment that doctrine grows a new shape.
     *
     * One row per fixture: an entry with `has_default_variant` true emits a
     * `variant: null` row (the component/page/doc's own default demo); each
     * entry in `variants` emits one row per named variant.
     *
     * **No `ownFixture` field.** An earlier revision of this method carried
     * one, hardcoded to `true` on every row — dropped rather than fixed,
     * because it cannot be made meaningful from inside this method. This
     * method only enumerates fixtures that exist as real `kind/slug[/variant]`
     * demo files on disk, so every row it can possibly produce already is
     * that kind/slug's own fixture by construction; there is no false case
     * to report. The distinction the field's name promised — "rendered, but
     * NOT by its own fixture" (e.g. a component with no fixture of its own
     * that a trace's `calls` reveal gets rendered somewhere nested, inside a
     * page) — lives on a different axis entirely: it can only be computed by
     * cross-referencing `renderObserved()`'s `calls` across one or more
     * fixtures against this method's own output (a component id appearing in
     * `calls` that never appears as a `slug` here). `inventory()` never looks
     * at what renders what, so it has no data to compute that distinction
     * from, and forcing a synthetic row for it would require inventing
     * entries for slugs that have no fixture file at all — breaking the "one
     * row per real fixture" contract this method exists to keep. A field
     * that can only ever read `true` is worse than no field: a consumer would
     * be tempted to branch on it. If a future consumer needs that
     * cross-reference, it belongs in a helper that takes an `inventory()`
     * result AND one or more `renderObserved()` traces as input — not in
     * this method's row shape.
     *
     * @return list<array{kind: 'component'|'page'|'doc', slug: string, variant: string|null}>
     */
    /**
     * @api Public contract. `list<array{id: string, hasTemplate: bool}>`
     *      shape and `component` scope are SemVer-protected.
     *
     * Enumerates every `component/<id>/` directory REGARDLESS of whether it
     * ever renders — the gap `inventory()` (above) cannot close: that method
     * only lists fixtures that already render, so a directory with no
     * `styleguide*.twig` (a `never-rendered` component, still a real one) or
     * with no `<id>.twig` template at all (not a real component candidate —
     * a stray definition-only directory, or a working directory like
     * `<id>/js/`) is equally invisible to it. A consumer that needs to know
     * about ALL of a project's component directories — not just the ones
     * with a demonstrated fixture — previously had no choice but to `glob()`
     * the templates tree itself, which is exactly the kind of filesystem
     * knowledge this package exists to own on the consumer's behalf.
     *
     * Delegates to `ComponentParser::listDirectories('component')` — the
     * SAME "does `<id>/<id>.twig` exist" check `parse()`/`parseAll()` use
     * before they'll even attempt to read a directory's metadata — so this
     * method can never disagree with the catalogue's own notion of what a
     * component directory is. Deliberately ONE enumeration answering both
     * "what directories exist" and "does this one have a template", rather
     * than two overlapping methods a caller would have to cross-reference by
     * id themselves.
     *
     * @return list<array{id: string, hasTemplate: bool}>
     */
    public function componentDirectories(): array
    {
        return $this->parser->listDirectories('component');
    }

    /**
     * @api Fixture inventory. Lists every renderable component/page/doc
     *      fixture the project's `templates_path` contains, in stable order
     *      — needed for a consumer's determinism assertion (two calls in the
     *      same process must return identical order).
     *
     * Reuses {@see ComponentParser::parseAll()} rather than re-globbing the
     * filesystem — variant naming (`styleguide.<variant>.twig`, the
     * underscore-prefixed-directory partial exclusion, `doc/`) is package
     * doctrine owned by `ComponentParser`, and restating it here would drift
     * the moment that doctrine grows a new shape.
     *
     * One row per fixture: an entry with `has_default_variant` true emits a
     * `variant: null` row (the component/page/doc's own default demo); each
     * entry in `variants` emits one row per named variant.
     *
     * **No `ownFixture` field.** An earlier revision of this method carried
     * one, hardcoded to `true` on every row — dropped rather than fixed,
     * because it cannot be made meaningful from inside this method. This
     * method only enumerates fixtures that exist as real `kind/slug[/variant]`
     * demo files on disk, so every row it can possibly produce already is
     * that kind/slug's own fixture by construction; there is no false case
     * to report. The distinction the field's name promised — "rendered, but
     * NOT by its own fixture" (e.g. a component with no fixture of its own
     * that a trace's `calls` reveal gets rendered somewhere nested, inside a
     * page) — lives on a different axis entirely: it can only be computed by
     * cross-referencing `renderObserved()`'s `calls` across one or more
     * fixtures against this method's own output (a component id appearing in
     * `calls` that never appears as a `slug` here). `inventory()` never looks
     * at what renders what, so it has no data to compute that distinction
     * from, and forcing a synthetic row for it would require inventing
     * entries for slugs that have no fixture file at all — breaking the "one
     * row per real fixture" contract this method exists to keep. A field
     * that can only ever read `true` is worse than no field: a consumer would
     * be tempted to branch on it. If a future consumer needs that
     * cross-reference, it belongs in a helper that takes an `inventory()`
     * result AND one or more `renderObserved()` traces as input — not in
     * this method's row shape.
     *
     * @return list<array{kind: 'component'|'page'|'doc', slug: string, variant: string|null}>
     */
    public function inventory(): array
    {
        $rows = [];
        foreach (['component', 'page', 'doc'] as $kind) {
            foreach ($this->parser->parseAll($kind) as $entry) {
                if ($entry['has_default_variant']) {
                    $rows[] = ['kind' => $kind, 'slug' => $entry['id'], 'variant' => null];
                }
                foreach ($entry['variants'] as $variant) {
                    $rows[] = ['kind' => $kind, 'slug' => $entry['id'], 'variant' => $variant['id']];
                }
            }
        }

        return $rows;
    }

    /**
     * @internal Read by {@see MaintenanceRenderer}: the mode decides what a
     *           committed outage screen says.
     */
    public function escapesOutput(): bool
    {
        return $this->config['autoescape'];
    }

    /**
     * Render one template on the configured environment.
     *
     * The narrow primitive behind offline renders — output written to a file
     * instead of an HTTP response, by a CLI command rather than a request.
     * `renderObserved()` cannot serve them: it renders a catalogue entry and
     * records a call trace, while an offline render needs an arbitrary
     * template (a document shell around a page) and no trace at all.
     *
     * The environment is the fully wired one: `component_*`/`page_*`,
     * `create_attribute()`, `placeholder()`, and — when `translations_path`
     * is configured — the real `.mo`-backed `__()`/`_x()`/`_n()`/`_nx()`
     * resolving against `default_locale`.
     *
     * @param array<string, mixed> $context
     */
    public function renderTemplate(string $name, array $context = []): string
    {
        return $this->twig->render($name, $context + (array) $this->config['twig_context']);
    }

    /**
     * Whether a template name resolves on the configured environment.
     *
     * Callers use it to prefer a project template over a packaged default
     * without catching a loader exception as flow control.
     */
    public function hasTemplate(string $name): bool
    {
        return $this->twig->getLoader()->exists($name);
    }

    /**
     * @internal Read by {@see MaintenanceRenderer}: the templates folder, the
     *           strongest one of a list.
     */
    public function firstTemplatesPath(): string
    {
        return $this->roots->first();
    }

    /**
     * @internal Read by {@see MaintenanceRenderer}: the source behind a name,
     *           or null when there is none. It walks the loaders in the order
     *           of Twig but reads the folders itself, because a folder loader
     *           remembers a miss and a later render would not see a new file.
     */
    public function templateSource(string $name): ?string
    {
        [$namespace, $file] = str_starts_with($name, '@')
            ? explode('/', substr($name, 1), 2)
            : [FilesystemLoader::MAIN_NAMESPACE, $name];

        $read = static function (LoaderInterface $loader) use (&$read, $name, $namespace, $file): ?string {
            if ($loader instanceof ChainLoader) {
                foreach ($loader->getLoaders() as $inner) {
                    if (null !== $source = $read($inner)) {
                        return $source;
                    }
                }

                return null;
            }
            if ($loader instanceof FilesystemLoader) {
                foreach ($loader->getPaths($namespace) as $path) {
                    if (is_file($path . '/' . $file)) {
                        return (string) file_get_contents($path . '/' . $file);
                    }
                }

                return null;
            }

            return $loader->exists($name) ? $loader->getSourceContext($name)->getCode() : null;
        };

        return $read($this->twig->getLoader());
    }

    /**
     * @internal Read by {@see MaintenanceRenderer} too: the folders of a Twig
     *           namespace in the order Twig searches them. Empty for a loader
     *           that reads no folders.
     *
     * @return list<string>
     */
    public function templateDirectories(string $namespace): array
    {
        $collect = static function (LoaderInterface $loader) use (&$collect, $namespace): array {
            return match (true) {
                $loader instanceof FilesystemLoader => $loader->getPaths($namespace),
                $loader instanceof ChainLoader => array_merge([], ...array_map($collect, array_values($loader->getLoaders()))),
                default => [],
            };
        };

        return array_values($collect($this->twig->getLoader()));
    }

    /**
     * @internal Read by {@see MaintenanceRenderer}.
     */
    public function defaultLocale(): string
    {
        return (string) $this->config['default_locale'];
    }

    /**
     * @internal Read by {@see MaintenanceRenderer}: the `.mo` file that
     *           `translations_path` has for a locale, empty when it has none.
     *           Null without a configured folder.
     */
    public function catalogueFile(string $locale): ?string
    {
        try {
            return $this->translationCatalog === null ? null : $this->translationCatalog->fileFor($locale) ?? '';
        } catch (\RuntimeException) {
            // An ambiguous code. A screen that translates something fails in its
            // render; one that translates nothing must keep working.
            return '';
        }
    }

    /**
     * Dispatch the current request to the appropriate handler.
     *
     * Returns silently when the URI doesn't belong to /styleguide/* — the project's
     * own router continues to handle the request.
     */
    public function run(): void
    {
        try {
            $result = $this->handle(Http\Request::fromGlobals());
        } catch (CorruptBuildException $e) {
            // Front-controller behaviour, unchanged: this one failure reaches
            // the consumer's error handler with the status already chosen,
            // rather than whatever that handler would default to. It belongs
            // here and not in handle(), which writes nothing.
            //
            // ONLY this exception. A review caught an earlier `catch
            // (\Throwable)` here: it reproduced the 500 for the corrupt build
            // and invented one for every other throw — from asset serving,
            // rendering, an API endpoint — erasing a status the consumer may
            // have set deliberately. Those propagate untouched, as before.
            http_response_code(500);

            throw $e;
        }

        if ($result === null) {
            return;
        }

        $result->emit();

        // After dispatching a styleguide route, halt the project's downstream router.
        exit;
    }

    /**
     * @api Handle a request and RETURN its response, writing nothing and
     *      ending nothing.
     *
     * `null` means the URI does not belong to the styleguide, and the caller
     * should carry on with its own routing — the same decision `run()` used to
     * make by returning early.
     *
     * This is the seam the package was missing. `run()` reads superglobals,
     * writes the response and calls `exit`, which is right for a front
     * controller and unusable from a host application: a Symfony controller has
     * to RETURN a response, and it cannot have the process ended underneath it.
     * `run()` is now a thin adapter over this — build the request from globals,
     * emit, exit — so its behaviour is unchanged and there is one implementation
     * rather than two.
     *
     * It also ends the package's own workaround. `tests/SpaConfigTest` drives a
     * real subprocess purely to survive that `exit`; it can call this instead.
     */
    public function handle(Http\Request $request): ?Http\Result
    {
        $route = Router::parse($request->uri, $request->cookies, $this->mountPath);

        if ($route === null) {
            return null;
        }

        $previousBase = $this->publicBase;
        $this->publicBase = rtrim($request->basePath, '/') . $this->mountPath;
        try {
            return $this->handleRoute($route, $request);
        } finally {
            $this->publicBase = $previousBase;
        }
    }

    /**
     * @param array{type:string,slug?:string,kind?:string,endpoint?:string,path?:string,theme?:string,variant?:string,locale?:string} $route
     */
    private function handleRoute(array $route, Http\Request $request): Http\Result
    {
        // Iframe-embedded request → render endpoint (no SPA shell). See
        // {@see Router::synthesizeEmbeddedRoute()} for the rationale + decision
        // table. Centralising the swap there keeps the dispatch here simple
        // and lets the synthesis logic be tested in isolation. The cookies carry
        // the `sg-iframe-theme` fallback for in-iframe navigations that lost
        // the SPA's `?theme=` query param (the clicked link's href never had one).
        $route = Router::synthesizeEmbeddedRoute($route, $request->secFetchDest, $request->cookies);

        return $this->dispatch($route, $request);
    }

    /**
     * Extracted from `run()`'s tail so it's reachable via reflection in tests
     * without triggering the unconditional `exit` above — `run()` itself
     * can't be called in-process by PHPUnit (see SpaConfigTest's class doc
     * comment for why that suite drives a real subprocess instead).
     *
     * @param array<string, mixed> $route
     */
    private function dispatch(array $route, Http\Request $request): Http\Result
    {
        if (!$this->isAuthorized($route)) {
            return Http\Result::text('403 Forbidden', 403, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        // `auth` and the include filters judge the slug as it was sent, and Twig
        // reads `..\component\x` as another entry. Their yes does not count for
        // it. The API endpoints check the slug themselves.
        $isAmbiguous = $route['type'] !== 'api' && isset($route['slug']) && !PathGuard::isPlainName((string) $route['slug']);

        // The same for a slug in another letter case than the folder, which a file
        // system may open all the same. On one that does not, it is no entry.
        // dispatchApi() asks the same once it knows that the endpoint is on.
        if ($isAmbiguous || ($route['type'] === 'render' && $this->isOtherSpelling($route)) || $this->isHiddenEntryRoute($route)) {
            // `components.include` and `pages.include`: an entry outside the list
            // is not in this catalogue. The check is on the request only; a
            // listed component that calls a hidden one still renders it.
            return $route['type'] === 'api'
                ? Http\Result::text(
                    (string) json_encode(['error' => 'Not in this catalogue']),
                    404,
                    ['Content-Type' => 'application/json; charset=utf-8'],
                )
                : Http\Result::text('Not in this catalogue', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return match ($route['type']) {
            'asset' => $this->assetServer->serve($route['path'] ?? '', $request->ifNoneMatch),
            'render' => $this->dispatchRender($route),
            'api' => $this->dispatchApi($route),
            default => $this->dispatchSpa($route),
        };
    }

    /**
     * True when a request for content names an entry in another spelling than
     * its folder, see {@see PathGuard::isOtherSpelling()}.
     *
     * @param array<string, mixed> $route
     */
    private function isOtherSpelling(array $route): bool
    {
        $kind = (string) ($route['kind'] ?? '');
        $slug = (string) ($route['slug'] ?? '');
        if (!in_array($kind, ['component', 'page', 'doc'], true) || !PathGuard::isPlainName($slug)) {
            return false;
        }
        // Only the root that owns the entry counts. A weaker one may hold the
        // same entry in another letter case, and a stronger one an empty folder.
        if (!$this->roots->isSingle()) {
            $root = $this->roots->ownerRoot($kind, $slug);

            return $root !== null && PathGuard::isOtherSpelling($root . '/' . $kind, $slug);
        }
        $first = rtrim($this->roots->first(), '/');
        // The files endpoint reads the one root. The others ask the loader, which
        // can have more folders under `@project`: from `namespaces`, or a host's.
        if (($route['endpoint'] ?? null) === 'files') {
            return PathGuard::isOtherSpelling($first . '/' . $kind, $slug);
        }

        return $this->isOtherSpellingForLoader($first, $kind, $slug, isset($route['variant']) ? (string) $route['variant'] : null);
    }

    /**
     * Judges the folder of the file that {@see Renderer::render()} opens for a
     * single root: the same names in the same order.
     */
    private function isOtherSpellingForLoader(string $first, string $kind, string $slug, ?string $variant): bool
    {
        $directories = $this->templateDirectories('project');
        $loader = $this->twig->getLoader();
        foreach (Renderer::entryFiles($slug, $variant) as $file) {
            // The folder as the loader spells it, not the path that it returns:
            // that one has its links followed, and a link has a name of its own.
            foreach ($directories as $directory) {
                if (is_file($directory . '/' . $kind . '/' . $slug . '/' . $file)) {
                    return PathGuard::isOtherSpelling($directory . '/' . $kind, $slug);
                }
            }
            // A loader that does not tell its folders: the path is all there is.
            $name = '@project/' . $kind . '/' . $slug . '/' . $file;
            if ($loader->exists($name)) {
                $path = $loader->getSourceContext($name)->getPath();

                return $path !== '' && PathGuard::isOtherSpelling(dirname($path, 2), $slug);
            }
        }

        return PathGuard::isOtherSpelling($first . '/' . $kind, $slug);
    }

    /**
     * True when a request names a component or a page that `components.include`
     * or `pages.include` leaves out: the render route, the SPA deep link and the
     * per-entry API routes.
     *
     * @param array<string, mixed> $route
     */
    private function isHiddenEntryRoute(array $route): bool
    {
        if ($this->componentFilter === null && $this->pageFilter === null) {
            return false;
        }
        $type = (string) $route['type'];
        $slug = (string) ($route['slug'] ?? '');
        $kind = match ($type) {
            'render', 'api' => (string) ($route['kind'] ?? ''),
            'component', 'page' => $type,
            default => '',
        };
        $filter = match ($kind) {
            'component' => $this->componentFilter,
            'page' => $this->pageFilter,
            default => null,
        };

        return $filter !== null && $slug !== '' && !$filter->allows($slug);
    }

    /**
     * Runs the `auth` config callable (if any) against the parsed route.
     * Absent `auth` (the default, `null`) means "allow everything" — fully
     * backward compatible with pre-Task-6 behaviour. A non-null, non-callable
     * value can no longer reach here — the constructor rejects it at boot.
     *
     * @param array<string, mixed> $route
     */
    private function isAuthorized(array $route): bool
    {
        $auth = $this->config['auth'] ?? null;
        if (!is_callable($auth)) {
            return true;
        }
        /** @var callable(array<string,mixed>):bool $auth */
        try {
            return (bool) $auth($route);
        } catch (\Throwable $e) {
            // Fail closed: a throwing auth callable must never leak its stack
            // trace to an unauthenticated caller. With `display_errors=On`
            // (a common misconfiguration on shared hosting) an uncaught
            // exception here would render as an HTML error page carrying
            // file paths and, depending on the callable, secrets pulled from
            // the environment it inspected before throwing — straight to
            // whoever sent the request that triggered it. Denying the
            // request and logging server-side keeps that detail off the
            // wire while still leaving a breadcrumb for whoever wrote the
            // callable to go fix it.
            error_log(sprintf(
                '[parisek/styleguide] auth callable threw %s: %s — denying request',
                $e::class,
                $e->getMessage(),
            ));
            return false;
        }
    }

    /**
     * @param array<string, mixed> $route
     */
    private function dispatchSpa(array $route): Http\Result
    {
        $indexPath = $this->distRoot . '/index.html';
        if (!is_file($indexPath)) {
            // No Content-Type, as before. Adding one would change the response,
            // and this seam is for moving the writing, not retouching it.
            return Http\Result::text(
                "Styleguide build missing — run 'npm run build' in vendor/parisek/styleguide/frontend/",
                500,
            );
        }

        $html = (string) file_get_contents($indexPath);
        $locale = (string) $this->config['default_locale'];
        $project = (array) ($this->yamlConfig['project'] ?? []);
        $projectName = (string) ($project['name'] ?? 'Styleguide');
        $favicon = (string) ($project['favicon'] ?? '');
        // Rebase the SPA-shell favicon onto the consumer asset base (templateUrl)
        // — same resolution the iframe assets get in Renderer, so a short
        // `/images/touch/favicon.svg` resolves under the theme on WordPress /
        // Drupal instead of 404-ing at the domain root. No-op when standalone
        // (empty base) or already absolute-under-base. See Renderer::resolveAssetUrl().
        $assetBase = (string) (($this->config['twig_context']['templateUrl'] ?? '') ?: '');
        if ($favicon !== '') {
            $favicon = Renderer::resolveAssetUrl($favicon, $assetBase);
        }

        $config = [
            'locale' => $locale,
            'projectName' => $projectName,
            'favicon' => $favicon,
            'title' => sprintf('Styleguide — %s', $projectName),
            'baseUrl' => $this->publicBase(),
            // Gates the sidebar "Icons" entry (#87) — a yaml-shape check
            // only (not IconsCatalog::build(), which reads every icon file
            // from disk; too heavy for every SPA shell load).
            'hasIcons' => !empty($this->yamlConfig['icons']['groups']),
            // Every discovered `.mo` catalogue code (e.g. "cs_CZ") — the
            // exact identifiers `TranslationCatalog::availableLocales()`
            // exposes and the render route's own `?locale=` accepts, so the
            // SPA switcher and the server never disagree on what a "locale"
            // string looks like. Empty when `translations_path` isn't
            // configured — the switcher then has nothing to offer, matching
            // today's behaviour of no catalogue ever being selectable. The
            // source locale (`source_locale`) is included without a file.
            'locales' => $this->translationCatalog?->availableLocales() ?? [],
        ];
        // Only when on, so the payload of a catalogue that never enables it
        // is the same as before the key existed. The SPA shows the "Code"
        // toggle from this flag; the API enforces it on its own.
        if ($this->showSource()) {
            $config['showSource'] = true;
            // The views the Code panel offers (`source_views`).
            $config['sourceViews'] = $this->sourceViews;
            // Highlighting is on by default, so only the opt-out travels.
            if (!$this->highlightSource) {
                $config['highlightSource'] = false;
            }
            // Where a template file lives in the repository, for the Code
            // panel's links. Behind the same gate: a public catalogue does
            // not point at its repository.
            if ($this->sourceUrl !== null) {
                $config['sourceUrl'] = $this->sourceUrl;
            }
        }
        // Same rule: only when configured. The SPA's width menu lists these
        // widths first, as the project's own.
        if ($this->compareWidths !== null) {
            $config['compareWidths'] = $this->compareWidths;
        }
        // Same rule again: the sidebar groups pages by category only when
        // asked.
        if ($this->pagesGroupBy !== null) {
            $config['pagesGroupBy'] = $this->pagesGroupBy;
        }
        // And for the component sections: sorted by `kind` only when asked,
        // so a catalogue without the key keeps its sections as they were.
        if ($this->componentsGroupBy !== null) {
            $config['componentsGroupBy'] = $this->componentsGroupBy;
        }
        // `components.sections` replaces `group_by`: the resolved list, in
        // sidebar order. Each component names its section in /api/components.
        if ($this->componentSections !== null) {
            $config['componentsSections'] = $this->componentSections->payload();
        }
        // Only for the grid: a catalogue that lands on Foundations (the
        // default, or written out) sends the same payload as before.
        if ($this->landing === 'grid') {
            $config['landing'] = 'grid';
        }
        // The pages a project switched off: gone from the sidebar, and their
        // routes show the landing instead. Absent when none is off.
        if ($this->disabledPages !== []) {
            $config['disabledPages'] = $this->disabledPages;
        }
        $configJson = json_encode(
            $config,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG,
        );

        // Single injection point replaces the six preg_replace calls (html lang,
        // favicon link, favicon img, body data-attrs, sidebar project name, title)
        // the SPA used to need server-side values for. json_encode's default
        // escaping handles quotes and backslashes but leaves the angle
        // brackets alone, so a consumer-controlled field (e.g. `project.name`
        // in styleguide.yaml) containing a literal script-close tag would
        // otherwise terminate this <script> element early and let the rest of
        // the value execute as markup/script — an XSS via a value the
        // package doesn't control. JSON_HEX_TAG escapes angle brackets to
        // their < / > forms, which JSON.parse() decodes back to the
        // original characters, so every legitimate value round-trips
        // unchanged while the breakout is closed.
        //
        // A callback, not a replacement string: preg_replace() reads a
        // dollar sign and a backslash in the latter as its own syntax, and the
        // values are the project's.
        $html = (string) preg_replace_callback(
            CorruptBuildException::INJECTION_POINT_PATTERN,
            static fn(): string => '<script id="sg-config" type="application/json">' . $configJson . '</script>',
            $html,
            1,
            $count,
        );
        if ($count !== 1) {
            // Throws rather than returning a result — a corrupt build is not a
            // response, it is a broken installation. The 500 that used to be
            // set here now lives in run(), because handle() promises to write
            // nothing and a framework caller must not have its response code
            // mutated by an exception it is going to catch.
            throw new CorruptBuildException(
                'dist/index.html is missing the #sg-config injection point — rebuild the frontend '
                . '(cd frontend && npm run build) or check dist/ for corruption.',
            );
        }

        // The build is mount-agnostic: Vite emits the entry assets as
        // `./styleguide.<hash>.js`. Resolved against the shell's own URL they
        // break at `/styleguide` without a trailing slash, so the served shell
        // gets them absolute, under this mount's asset route.
        $html = self::absolutiseEntryAssets($html, $this->publicBase() . '/assets/');

        return Http\Result::text($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-cache, must-revalidate',
        ]);
    }

    /**
     * @param array<string, mixed> $route
     */
    private function dispatchRender(array $route): Http\Result
    {
        // Save and restore, not just reset. A consumer's Twig callback can
        // re-enter handle() on this same instance — the package already treats
        // that shape as supported, which is why Renderer and RenderObserver
        // both stack rather than assign. Resetting alone left the INNER
        // request's locale active when the outer template resumed, so its
        // remaining translations rendered in the wrong language. Found by
        // review; sequential calls were isolated, nested ones were not.
        $previousLocale = $this->requestLocale;

        try {
            // Every render starts from default_locale. `?locale=` narrows it below,
            // for this render only — and before handle() existed, "for this render
            // only" was enforced by run() ending the process. A reusable object has
            // no such luck: without this line a request carrying ?locale=cs_CZ left
            // the instance Czech, and the next render without a locale silently
            // inherited it. Found by review, not by the tests, because every locale
            // test builds a fresh Styleguide.
            $this->requestLocale = (string) $this->config['default_locale'];

            $config = [
                'project' => $this->yamlConfig['project'] ?? [],
                'iframe' => $this->resolveIframeEntry($this->yamlConfig['iframe'] ?? []),
                'base_url' => $this->publicBase(),
                // The foundations body reads from `styleguide.colors`, `styleguide.logo`,
                // `styleguide.typography`, `styleguide.labels` — surface the whole yaml
                // map so component/page templates that look up styleguide.* also work.
                'styleguide' => $this->yamlConfig,
            ];
            // `?locale=` overrides the request's translation/langcode locale for
            // this render only — absent, unresolvable, or ambiguous falls back
            // to `default_locale`, i.e. exactly today's behaviour with no
            // exception (design doc § URL and SPA). Resolution/ambiguity is
            // TranslationCatalog's job even when the requested code doesn't
            // resolve to a real catalogue file — an unresolvable code still
            // degrades to default_locale rather than 404ing, matching the
            // gettext-fallback philosophy the reader itself uses.
            $requestedLocale = is_string($route['locale'] ?? null) ? $route['locale'] : null;
            if ($requestedLocale !== null) {
                if ($this->translationCatalog !== null) {
                    try {
                        $resolved = $this->translationCatalog->resolveLocaleCode($requestedLocale);
                    } catch (\RuntimeException $e) {
                        // Ambiguous two-letter code (e.g. "pt" against pt_BR/pt_PT) —
                        // fail loudly rather than silently rendering a wrong locale,
                        // per the design doc. A render request is the one place this
                        // can surface to a human, since entries()/lookup() alone
                        // would otherwise swallow it into "no such catalogue".
                        return Http\Result::text(
                            $e->getMessage(),
                            400,
                            ['Content-Type' => 'text/plain; charset=utf-8'],
                        );
                    }
                    if ($resolved !== null) {
                        $this->requestLocale = $resolved;
                    }
                } else {
                    // No catalogue configured — there's nothing to resolve
                    // against or disagree with, so the (already syntactically
                    // whitelisted, see Router::whitelistLocale()) requested code
                    // drives `<html lang>`/`langcode` directly. Translation
                    // itself stays inert (identity stubs), matching the
                    // "no translations_path -> no behaviour change beyond this"
                    // contract.
                    $this->requestLocale = $requestedLocale;
                }
            }
            $langcode = substr($this->requestLocale, 0, 2) ?: 'en';

            if (in_array($route['kind'], ['component', 'page', 'doc'], true)) {
                // Resolve human-readable component name from parsed metadata, if available.
                $meta = $this->parser->parse($route['kind'], $route['slug']);
                if ($meta !== null && !empty($meta['name'])) {
                    $config['component_name'] = $meta['name'];
                }
                // Per-entry <body> class (component/page/doc) — forwarded to
                // render-cell where it merges after the global `iframe.body_class`.
                if ($meta !== null && !empty($meta['body_class'])) {
                    $config['body_class'] = $meta['body_class'];
                }
                // Render mode is forwarded only for components — pages and docs
                // render their own full layout and don't go through render-cell's
                // inset wrapper.
                if ($meta !== null && $route['kind'] === 'component') {
                    $config['render'] = $meta['render'] ?? 'inset';
                }
                // File-convention variant (v0.9.0) — Router::parse() has already
                // syntactically whitelisted this; Renderer re-validates existence
                // against the actual styleguide.<variant>.twig files and falls
                // back to the default variant for anything that doesn't resolve.
                if (isset($route['variant']) && is_string($route['variant'])) {
                    $config['variant'] = $route['variant'];
                }
            } elseif ($route['kind'] === 'foundations') {
                $config['component_name'] = (string) ($this->yamlConfig['project']['name'] ?? 'Foundations');
                // foundations.twig uses Tailwind utility classes the consumer's
                // own `iframe.css` doesn't generate (the consumer scans only its
                // own templates/, not vendor/). The package ships a dedicated
                // dist/foundations.[hash].css built from frontend/foundations.css
                // that scans the foundations template, and render-cell.twig
                // links it alongside iframe.css for foundations renders.
                $cssUrl = $this->resolveFoundationsCssUrl();
                if ($cssUrl !== null) {
                    $config['foundations_css_url'] = $cssUrl;
                }
                $jsUrl = $this->resolveFoundationsJsUrl();
                if ($jsUrl !== null) {
                    $config['foundations_js_url'] = $jsUrl;
                }
                // Foundations consumes the normalized palette shape (legacy
                // `shades:` map and free-form `swatches:` list both accepted —
                // see ColorPalettes). Only the foundations render is remapped;
                // component/page/doc renders keep the raw yaml `colors` so
                // consumer templates reading styleguide.colors are untouched.
                $normalizedColors = ColorPalettes::normalize($this->yamlConfig['colors'] ?? null);
                // Both audits below resolve consumer-authored paths against
                // `static_path` on disk. Some of those paths are necessarily
                // real browser URLs (every `site.webmanifest` icon `src` — the
                // browser fetches the manifest), so they carry this base and
                // have to be stripped back before the filesystem sees them.
                $assetBase = (string) (($this->config['twig_context']['templateUrl'] ?? '') ?: '');
                $sections = [
                    'colors' => $normalizedColors,
                    'colors_contrast' => ColorPalettes::contrastMatrix($normalizedColors),
                    // Server-side favicon audit (#73) — existence, real pixel
                    // dimensions, manifest validation. Null when the yaml block
                    // is absent entirely (FaviconAudit::run() still returns its
                    // full shape with every entry 'unconfigured'/null, but the
                    // template gates the whole section on `styleguide.favicon`
                    // being present, matching every other optional section here).
                    'favicon_audit' => FaviconAudit::run(
                        (string) ($this->config['static_path'] ?? ''),
                        (array) ($this->yamlConfig['favicon'] ?? []),
                        $assetBase,
                    ),
                ];
                // Server-side Open Graph image audit (#74) — existence, real
                // pixel dimensions, aspect ratio, file size. Not gated on the
                // yaml key being present (empty-state prompt when unconfigured),
                // since an OG image is expected on every project and must not
                // silently vanish from the audit surface. The one opt-out is
                // an explicit `og_image: false`: that consumer does not want
                // the section at all, so the audit does not even run and
                // `og_image_audit` stays unset, which the template treats
                // exactly like every other absent optional section.
                if (($this->yamlConfig['og_image'] ?? null) !== false) {
                    $sections['og_image_audit'] = OgImageAudit::run(
                        (string) ($this->config['static_path'] ?? ''),
                        $this->yamlConfig['og_image'] ?? null,
                        $assetBase,
                    );
                }
                $config['styleguide'] = array_merge($this->yamlConfig, $sections);
            } elseif ($route['kind'] === 'icons') {
                // Standalone icon-catalog page (#87) — a first-level DOKUMENTACE
                // entry, sibling of foundations. Shares the package-shipped
                // foundations CSS bundle (frontend/foundations.css @source-scans
                // templates/icons.twig too), so no separate bundle is needed.
                $config['component_name'] = (string) (
                    ((array) ($this->yamlConfig['labels'] ?? []))['icons'] ?? 'Icons'
                );
                $cssUrl = $this->resolveFoundationsCssUrl();
                if ($cssUrl !== null) {
                    $config['foundations_css_url'] = $cssUrl;
                }
                $config['styleguide'] = array_merge($this->yamlConfig, [
                    // Server-side icon catalog — inline-ready sanitized SVG
                    // markup per yaml `icons:` entry. Null when the block is
                    // absent/empty; the template renders its empty state then
                    // (the sidebar entry itself is gated on `hasIcons`).
                    'icons_catalog' => IconsCatalog::build(
                        (string) ($this->config['static_path'] ?? ''),
                        $this->yamlConfig['icons'] ?? null,
                    ),
                ]);
            }

            $theme = Router::whitelistTheme($route['theme'] ?? null);
            $result = $this->renderer->render(
                kind: $route['kind'],
                slug: $route['slug'],
                config: $config,
                langcode: $langcode,
                // Router::parse() / synthesizeEmbeddedRoute() always set this for
                // `render`-type routes, but re-whitelist defensively — $route is a
                // loosely-typed array<string,mixed>, not a value object.
                theme: $theme,
            );

            // Canvas mode: links to other entries open their render, still in
            // canvas, in the same locale and theme. See CanvasLinks.
            if (($route['canvas'] ?? false) === true && $result->body !== null) {
                $carry = [];
                if ($requestedLocale !== null) {
                    $carry['locale'] = $requestedLocale;
                }
                if ($theme === 'dark') {
                    $carry['theme'] = 'dark';
                }
                $result = $result->withBody(CanvasLinks::rewrite($result->body, $this->publicBase(), $carry));
            }

            return $result;
        } finally {
            $this->requestLocale = $previousLocale;
        }
    }

    /**
     * Locate the hashed dist/foundations.*.css file produced by the package's
     * Vite build. Returns the public URL under /styleguide/assets/, or null
     * when the bundle is missing (e.g. consumer hasn't run npm install/build
     * after pulling a package version that introduced this file).
     */
    private function resolveFoundationsCssUrl(): ?string
    {
        $matches = glob($this->distRoot . '/foundations.*.css');
        if ($matches === false || count($matches) === 0) {
            return null;
        }
        if (count($matches) > 1) {
            // A stale hashed file from a previous build that `emptyOutDir`
            // should have removed (interrupted build, manual file copy, a
            // consumer vendoring dist/ oddly). Pick the newest by mtime so a
            // rebuild's fresh CSS wins over debris instead of depending on
            // glob()'s filesystem-order — and leave a breadcrumb, since
            // silently serving a stale bundle is a confusing bug to chase
            // without one.
            usort($matches, static fn(string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));
            error_log(sprintf(
                '[parisek/styleguide] multiple dist/foundations.*.css found (%s) — using newest: %s',
                implode(', ', array_map('basename', $matches)),
                basename($matches[0]),
            ));
        }
        return $this->publicBase() . '/assets/' . basename($matches[0]);
    }

    /**
     * The start of every catalogue URL this instance produces: the host's
     * base path plus the mount during a request, the mount alone outside one.
     */
    private function publicBase(): string
    {
        return $this->publicBase ?? $this->mountPath;
    }

    /**
     * `src="./x"` and `href="./x"` in the built shell become `<assetsUrl>x`.
     * Only the `./` form Vite emits for a relative base; an absolute URL, a
     * protocol-relative one, `../` or an empty `href` (the favicon slot) is
     * left alone. A build from before the relative base carries absolute
     * `/styleguide/assets/` URLs and passes through unchanged.
     *
     * @internal public for tests
     */
    public static function absolutiseEntryAssets(string $html, string $assetsUrl): string
    {
        return (string) preg_replace_callback(
            '~(\s(?:src|href)=")\./(?!/)~',
            static fn(array $match): string => $match[1] . $assetsUrl,
            $html,
        );
    }

    /**
     * Locate the hashed dist/foundations.*.js file produced by the package's
     * Vite build. Returns the public URL under /styleguide/assets/, or null
     * when the bundle is missing (e.g. consumer hasn't run npm install/build
     * after pulling a package version that introduced this file).
     */
    private function resolveFoundationsJsUrl(): ?string
    {
        $matches = glob($this->distRoot . '/foundations.*.js');
        if ($matches === false || count($matches) === 0) {
            return null;
        }
        if (count($matches) > 1) {
            // A stale hashed file from a previous build that `emptyOutDir`
            // should have removed (interrupted build, manual file copy, a
            // consumer vendoring dist/ oddly). Pick the newest by mtime so a
            // rebuild's fresh JS wins over debris instead of depending on
            // glob()'s filesystem-order — and leave a breadcrumb, since
            // silently serving a stale bundle is a confusing bug to chase
            // without one.
            usort($matches, static fn(string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));
            error_log(sprintf(
                '[parisek/styleguide] multiple dist/foundations.*.js found (%s) — using newest: %s',
                implode(', ', array_map('basename', $matches)),
                basename($matches[0]),
            ));
        }
        return $this->publicBase() . '/assets/' . basename($matches[0]);
    }

    /**
     * The smallest and largest width the SPA's Custom width accepts
     * (`CUSTOM_WIDTH_MIN`/`MAX` in frontend/src/lib/viewportMath.js). A
     * compare width is held to the same range: a width the Custom input
     * refuses is not one a preview can be rendered at either.
     */
    private const COMPARE_WIDTH_MIN = 100;
    private const COMPARE_WIDTH_MAX = 4000;

    /**
     * `viewports.compare` in styleguide.yaml: the project's 2–4 integer
     * widths. A width listed twice is merged, not refused: 1.24.0 accepted
     * `[320, 320]`, and a minor release must not break that config. The SPA
     * holds the widths as a set anyway, so the result can be one width. The SPA's width menu lists them first and compares
     * them in one click, narrowest first whatever the order written. `null`
     * when absent: the menu then lists the presets only.
     *
     * A malformed `compare` throws at construction, like a malformed
     * `bootstrap` key: dropping it quietly would leave the author looking for
     * a project group that never appears. A `viewports` that is not a map is left
     * alone instead: top-level keys the package does not own pass through to
     * the templates, so a project may already use the name for itself.
     *
     * @return list<int>|null
     */
    private static function compareWidths(mixed $viewports): ?array
    {
        if (!is_array($viewports) || array_is_list($viewports)) {
            return null;
        }
        $compare = $viewports['compare'] ?? null;
        if ($compare === null) {
            return null;
        }

        $valid = is_array($compare)
            && array_is_list($compare)
            && count($compare) >= 2
            && count($compare) <= 4;
        foreach ($valid ? $compare : [] as $width) {
            if (!is_int($width) || $width < self::COMPARE_WIDTH_MIN || $width > self::COMPARE_WIDTH_MAX) {
                $valid = false;
            }
        }
        if (!$valid) {
            throw new \InvalidArgumentException(sprintf(
                'styleguide.yaml: `viewports.compare` must be a list of 2 to 4 integer widths between %d and %d, '
                    . 'e.g. [320, 768, 1440]',
                self::COMPARE_WIDTH_MIN,
                self::COMPARE_WIDTH_MAX,
            ));
        }

        /** @var list<int> $compare */
        return array_values(array_unique($compare));
    }

    /**
     * `pages.group_by` in styleguide.yaml: how the sidebar groups the page
     * entries. `category` is the one value today; `null` (absent) keeps the
     * flat list. Same rules as `viewports.compare`: an unknown value throws
     * at construction, a `pages` that is not a map is left to the project.
     */
    private static function pagesGroupBy(mixed $pages): ?string
    {
        if (!is_array($pages) || array_is_list($pages)) {
            return null;
        }
        $groupBy = $pages['group_by'] ?? null;
        if ($groupBy === null) {
            return null;
        }
        if ($groupBy !== 'category') {
            throw new \InvalidArgumentException(
                'styleguide.yaml: `pages.group_by` accepts only "category" (or leave it out for a flat list)',
            );
        }

        return $groupBy;
    }

    /** The Code panel's views, in the order the panel shows them. */
    public const SOURCE_VIEWS = ['data', 'twig', 'html', 'css', 'js'];

    /** The views a catalogue gets without `source_views`: everything but the template. */
    public const DEFAULT_SOURCE_VIEWS = ['data', 'html', 'css', 'js'];

    /**
     * `source_views` in styleguide.yaml: which views the Code panel offers,
     * and so which of its endpoints answer. `data` is the fixture (the call
     * with sample data), `twig` the entry's own template, `html` what the
     * fixture renders, `css` and `js` the entry's own stylesheets and
     * scripts. Absent: all but `twig`. The template is the implementation,
     * where the rest is sample data or what a browser receives anyway, so
     * publishing it is a decision a project writes down. Everything here
     * takes effect only while `show_source` is on.
     *
     * A non-empty list of those names, or it throws at construction. The
     * panel keeps its own order whatever order the list is written in.
     *
     * @return list<string>
     */
    private static function sourceViews(mixed $value): array
    {
        if ($value === null) {
            return self::DEFAULT_SOURCE_VIEWS;
        }
        if (!is_array($value) || !array_is_list($value) || $value === []
            || array_diff($value, self::SOURCE_VIEWS) !== []) {
            throw new \InvalidArgumentException(sprintf(
                'styleguide.yaml: `source_views` must be a non-empty list of %s',
                implode(', ', self::SOURCE_VIEWS),
            ));
        }

        return array_values(array_intersect(self::SOURCE_VIEWS, $value));
    }

    /**
     * `source_url` in styleguide.yaml: the web address of a template file in
     * the project's repository, with `{path}` where the path relative to
     * `templates_path` goes, e.g.
     * `https://github.com/acme/site/blob/main/templates/{path}`. The Code
     * panel links the fixture and the component template through it. One
     * line per project covers every file; a deployed copy has no `.git` to
     * read it from. An http(s) address with `{path}`, or it throws at
     * construction.
     */
    private static function sourceUrl(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('#^https?://[^\s]+$#', $value) !== 1 || !str_contains($value, '{path}')) {
            throw new \InvalidArgumentException(
                'styleguide.yaml: `source_url` must be an http(s) address containing {path}',
            );
        }

        return $value;
    }

    /**
     * `highlight_source` in styleguide.yaml: whether the Code panel
     * highlights the fixture source. On when absent; `false` shows plain
     * text and the browser never loads the highlighter. Anything other than
     * a boolean throws at construction, like the other presentation keys.
     */
    private static function highlightSource(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_bool($value)) {
            throw new \InvalidArgumentException(
                'styleguide.yaml: `highlight_source` accepts only true or false (or leave it out: on)',
            );
        }

        return $value;
    }

    /**
     * `components.group_by` in styleguide.yaml: what decides a component's
     * sidebar section. `kind` sorts by the `kind` metadata key (block,
     * section, element, part, utility), and `category` becomes the group
     * inside a section. `null` (absent) keeps the legacy rule, which reads
     * the section from `category`. Same rules as `pages.group_by`: an
     * unknown value throws at construction, a `components` that is not a
     * map is left to the project.
     */
    private static function componentsGroupBy(mixed $components): ?string
    {
        if (!is_array($components) || array_is_list($components)) {
            return null;
        }
        $groupBy = $components['group_by'] ?? null;
        if ($groupBy === null) {
            return null;
        }
        if ($groupBy !== 'kind') {
            throw new \InvalidArgumentException(
                'styleguide.yaml: `components.group_by` accepts only "kind" (or leave it out for the sections by category)',
            );
        }

        return $groupBy;
    }

    /**
     * `overview.default` in styleguide.yaml: what the bare mount
     * (`/styleguide/`) shows. `grid` lands on the overview grid of live
     * previews; `foundations` (or absent) keeps Foundations. Same rules as
     * `pages.group_by`: an unknown value throws at construction, an
     * `overview` that is not a map is left to the project.
     */
    private static function landing(mixed $overview): string
    {
        if (!is_array($overview) || array_is_list($overview)) {
            return 'foundations';
        }
        $default = $overview['default'] ?? null;
        if ($default === null) {
            return 'foundations';
        }
        if ($default !== 'grid' && $default !== 'foundations') {
            throw new \InvalidArgumentException(
                'styleguide.yaml: `overview.default` accepts "grid" or "foundations" (or leave it out for Foundations)',
            );
        }

        return $default;
    }

    /**
     * `builtin_pages` in styleguide.yaml: which of the package's own pages a
     * project switches off, as `{ <page>: false }`. A catalogue that has no
     * use for a page (a fields overview nobody reads, an index the grid
     * already covers) should not show it. Every page stays on unless named
     * with `false`, so a catalogue without the key is unchanged. A list, an
     * unknown page or a non-boolean throws at construction: a typo must not
     * leave a page on silently.
     *
     * @return list<string>
     */
    private static function disabledPages(mixed $builtinPages): array
    {
        if ($builtinPages === null) {
            return [];
        }
        if (!is_array($builtinPages) || ($builtinPages !== [] && array_is_list($builtinPages))) {
            throw new \InvalidArgumentException(
                'styleguide.yaml: `builtin_pages` is a map of page => true|false, e.g. { fields: false }',
            );
        }
        $disabled = [];
        foreach ($builtinPages as $page => $on) {
            if (!in_array($page, self::BUILTIN_PAGES, true) || !is_bool($on)) {
                throw new \InvalidArgumentException(sprintf(
                    'styleguide.yaml: `builtin_pages` accepts %s, each true or false',
                    implode(', ', self::BUILTIN_PAGES),
                ));
            }
            if (!$on) {
                $disabled[] = $page;
            }
        }

        return array_values(array_intersect(self::BUILTIN_PAGES, $disabled));
    }

    /**
     * The landing once `builtin_pages` has had its say. A written
     * `overview.default` must name a page that is on. Without one, a
     * catalogue that switched Foundations off lands on the grid. When
     * neither can be the landing there is nothing to show at the mount.
     *
     * @param list<string> $disabled
     */
    private static function landingAmong(string $landing, array $disabled, bool $written): string
    {
        if (!in_array($landing, $disabled, true)) {
            return $landing;
        }
        if (!$written && !in_array('grid', $disabled, true)) {
            return 'grid';
        }
        throw new \InvalidArgumentException(sprintf(
            'styleguide.yaml: `builtin_pages` switches off "%s", which is the landing; keep it on or set `overview.default` to a page that is on',
            $landing,
        ));
    }

    /**
     * Whether the catalogue shows the fixture source of a variant tile.
     *
     * `show_source:` in styleguide.yaml decides when it is a boolean. When
     * the key is absent, the source is shown only behind the `auth`
     * callable: a catalogue with no gate of its own is assumed public, and a
     * public catalogue must not publish its templates by default. Any other
     * value (a string, a number) turns it off — a typo fails closed.
     *
     * A host that guards the catalogue itself (the Symfony bundle, where
     * `auth` cannot be set, or a web-server login) writes `show_source: true`.
     */
    private function showSource(): bool
    {
        if (!array_key_exists('show_source', $this->yamlConfig) || $this->yamlConfig['show_source'] === null) {
            return is_callable($this->config['auth'] ?? null);
        }

        return $this->yamlConfig['show_source'] === true;
    }

    /**
     * @param array<string, mixed> $route
     */
    private function dispatchApi(array $route): Http\Result
    {
        // With `show_source` off these routes do not exist: no source reaches
        // the browser, and the answer does not say that it could. The same
        // for a view `source_views` leaves out.
        $views = $this->showSource() ? $this->sourceViews : [];
        $isOn = match ($route['endpoint']) {
            'source' => in_array('data', $views, true),
            'markup' => in_array('html', $views, true),
            'files' => array_intersect(['twig', 'css', 'js'], $views) !== [],
            default => false,
        };
        if ($isOn && $this->isOtherSpelling($route)) {
            return Http\Result::text(
                (string) json_encode(['error' => 'Not in this catalogue']),
                404,
                ['Content-Type' => 'application/json; charset=utf-8'],
            );
        }
        if ($isOn && $route['endpoint'] === 'source') {
            return (new Api\SourceEndpoint($this->twig->getLoader(), $this->roots))->handle(
                (string) ($route['kind'] ?? ''),
                (string) ($route['slug'] ?? ''),
                isset($route['variant']) ? (string) $route['variant'] : null,
            );
        }
        if ($isOn && $route['endpoint'] === 'markup') {
            return (new Api\MarkupEndpoint($this->renderer))->handle(
                (string) ($route['kind'] ?? ''),
                (string) ($route['slug'] ?? ''),
                isset($route['variant']) ? (string) $route['variant'] : null,
            );
        }
        if ($isOn && $route['endpoint'] === 'files') {
            return (new Api\FilesEndpoint($this->roots, $views))->handle(
                (string) ($route['kind'] ?? ''),
                (string) ($route['slug'] ?? ''),
            );
        }

        $endpoint = match ($route['endpoint']) {
            'components' => new Api\ComponentsEndpoint($this->parser, $this->componentSections),
            'docs' => new Api\DocsEndpoint($this->parser),
            'fields' => new Api\FieldsEndpoint($this->parser),
            'pages' => new Api\PagesEndpoint($this->parser),
            'health' => new Api\HealthEndpoint($this->parser),
            default => null,
        };

        if ($endpoint === null) {
            // Note the asymmetry, carried over deliberately: the 404 sends
            // Content-Type but NOT Cache-Control, where the catalogue endpoints send
            // both. Result::json() would add the second header and change the
            // response, so this one is built by hand.
            return Http\Result::text(
                (string) json_encode(['error' => 'Unknown API endpoint: ' . $route['endpoint']]),
                404,
                ['Content-Type' => 'application/json; charset=utf-8'],
            );
        }

        return $endpoint->handle();
    }
}
