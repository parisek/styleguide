<?php

declare(strict_types=1);

namespace Parisek\Styleguide;

use Symfony\Component\Yaml\Yaml;

/**
 * @api Resolves a `styleguide_data()` reference to its parsed sidecar data,
 *      with or without a catalogue render.
 *
 * Inside the catalogue, `styleguide_data()` resolves through this class
 * against the fixture `Renderer` is rendering. A host that renders the same
 * fixtures itself (a page fixture served as a live page) calls
 * {@see resolve()} from its own `styleguide_data` function, names the
 * calling entry and passes its own render context. Both paths share the
 * grammar (ADR-0003), the checks, the `placeholder:` nodes, the `src:` /
 * `url:` rebasing and the error messages, so a fixture reads the same data
 * in both.
 *
 * The host registers only its own function, never the package's runtime or
 * `StyleguideTwigExtension`: the runtime answers only inside a `Renderer`
 * render, and the extension brings helpers the host may define itself.
 *
 * ```php
 * $data = new SidecarData($templatesPath);
 * $twig->addFunction(new TwigFunction('styleguide_data',
 *     fn (?string $ref = null) => $data->resolve($ref, 'page/' . $pageId, [
 *         'templateUrl' => $templateUrl,
 *         'homeUrl' => $homeUrl,
 *     ])));
 * ```
 */
final class SidecarData
{
    /**
     * Kinds a reference may name: the three `Router` routes to. A closed set,
     * so a reference can never widen the filesystem surface the resolver
     * reaches (see {@see parseDataReference()}).
     */
    private const DATA_SOURCE_KINDS = ['component', 'page', 'doc'];

    private TemplateRoots $roots;

    /**
     * @param string|list<string>|TemplateRoots $templatesPath The project's
     *        `templates_path`: one absolute directory, or the ordered list of
     *        roots (ADR-0008). `TemplateRoots` is for the package's own use.
     */
    public function __construct(string|array|TemplateRoots $templatesPath)
    {
        $this->roots = TemplateRoots::from($templatesPath);
    }

    /**
     * Resolve `$ref` as `styleguide_data($ref)` would inside the fixture
     * `$caller`.
     *
     * `$caller` names the calling entry as `<kind>/<slug>` (`page/home`). The
     * bare form and a one-segment set name resolve against it, so they need
     * it. A `<kind>/<slug>[/<set>]` reference does not.
     *
     * `$context` is the render context of the host: `templateUrl` rebases a
     * relative `src:`, `homeUrl` a relative `url:`, exactly as in the
     * catalogue. Pass the values of the current request.
     *
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException When the reference needs a caller and none is
     *         given, when `$caller` is malformed, and everything
     *         {@see resolveFor()} throws.
     * @throws \InvalidArgumentException For the reserved set name `default`.
     */
    public function resolve(?string $ref = null, ?string $caller = null, array $context = []): array
    {
        if ($caller === null) {
            if ($ref === null || $ref === '' || !str_contains($ref, '/')) {
                throw new \RuntimeException(sprintf(
                    'styleguide_data(): the reference "%s" resolves against the calling entry — '
                    . 'pass the caller as "<kind>/<slug>", or use a "<kind>/<slug>[/<name>]" reference',
                    (string) $ref,
                ));
            }
            // An explicit reference ignores the caller; any valid pair will do.
            return $this->resolveFor($ref, 'component', 'none', $context);
        }

        $parts = explode('/', $caller);
        if (
            count($parts) !== 2
            || !in_array($parts[0], self::DATA_SOURCE_KINDS, true)
            || preg_match('/^[a-z0-9-]+$/D', $parts[1]) !== 1
        ) {
            throw new \RuntimeException(sprintf(
                'styleguide_data(): invalid caller "%s" — expected "<kind>/<slug>", kind one of %s, '
                . 'slug matching ^[a-z0-9-]+$',
                $caller,
                implode(' / ', self::DATA_SOURCE_KINDS),
            ));
        }

        return $this->resolveFor($ref, $parts[0], $parts[1], $context);
    }

    /**
     * Parse `styleguide_data()`'s single reference argument into a
     * `[kind, slug, setName]` triple.
     *
     * The reference is a PATH, and its segment count is what distinguishes the
     * four shapes — no keyword argument, no positional second parameter whose
     * meaning depends on the first:
     *
     *   null                        own default set
     *   'gallery'                   own named set          (unchanged behaviour)
     *   'component/header'          another fixture's default set
     *   'component/header/dark'     another fixture's named set
     *
     * Segment counts cannot collide, because `/` is not a legal character in
     * either an id or a set name — the `^[a-z0-9-]+$` rule that already governs
     * `styleguide.<variant>.twig` ids forbids it. So a one-segment reference is
     * unambiguously a set name in the current directory, which is why every call
     * written before cross-fixture references existed keeps its exact meaning.
     *
     * Validation is whitelist-only rather than a traversal filter. The result is
     * concatenated into a filesystem path, and a blacklist ("reject `..`") is the
     * shape of that check that keeps being bypassed — encoded separators,
     * absolute paths, a bare `.`. Requiring every segment to match a closed
     * pattern leaves nothing to bypass; the `D` modifier is load-bearing, since
     * PCRE's default `$` also matches before a trailing newline.
     *
     * @return array{0: string, 1: string, 2: string|null}
     *
     * @throws \RuntimeException When the reference is malformed or names an unknown kind.
     */
    private function parseDataReference(?string $ref, string $callerKind, string $callerSlug): array
    {
        if ($ref === null) {
            /** @var array{0: string, 1: string, 2: string|null} */
            return [$callerKind, $callerSlug, null];
        }

        // `''` resolved to the current default set before references existed, and
        // a consumer calling `styleguide_data(someEmptyVariable)` must not start
        // throwing. Kept as an alias of the no-argument form rather than
        // rejected, because the compatibility promise is the point of the
        // segment-count grammar.
        if ($ref === '') {
            /** @var array{0: string, 1: string, 2: string|null} */
            return [$callerKind, $callerSlug, null];
        }

        $parts = explode('/', $ref);

        // A trailing separator would otherwise make `component/header/` a
        // three-segment reference whose empty set name skips the id check and
        // silently falls through to the DEFAULT set — the shape saying one thing
        // and the behaviour doing another. Every segment carries an id, so an
        // empty one is malformed regardless of position.
        foreach ($parts as $part) {
            if ($part === '') {
                throw new \RuntimeException(sprintf(
                    'styleguide_data(): invalid reference "%s" — empty segment; every segment must '
                    . 'match ^[a-z0-9-]+$',
                    $ref,
                ));
            }
        }

        if (count($parts) === 1) {
            // No separator — a set name in the currently-rendering directory.
            /** @var array{0: string, 1: string, 2: string|null} */
            return [$callerKind, $callerSlug, $parts[0]];
        }

        if (count($parts) > 3) {
            throw new \RuntimeException(sprintf(
                'styleguide_data(): invalid reference "%s" — expected "<name>", "<kind>/<slug>" '
                . 'or "<kind>/<slug>/<name>"',
                $ref,
            ));
        }

        [$kind, $slug] = $parts;
        $name = $parts[2] ?? null;

        if (!in_array($kind, self::DATA_SOURCE_KINDS, true)) {
            throw new \RuntimeException(sprintf(
                'styleguide_data(): invalid kind "%s" in reference "%s" — must be one of %s',
                $kind,
                $ref,
                implode(' / ', self::DATA_SOURCE_KINDS),
            ));
        }

        if (preg_match('/^[a-z0-9-]+$/D', $slug) !== 1) {
            throw new \RuntimeException(sprintf(
                'styleguide_data(): invalid slug "%s" in reference "%s" — must match ^[a-z0-9-]+$ '
                . '(same id rule as styleguide.<variant>.twig variant ids)',
                $slug,
                $ref,
            ));
        }

        return [$kind, $slug, $name];
    }

    /**
     * The `styleguide_data()` implementation for a known calling entry.
     *
     * Resolves ONE OF POTENTIALLY SEVERAL sidecar files sitting next to the
     * calling component/page/doc (`$callerKind` / `$callerSlug`; inside the
     * catalogue, the fixture `Renderer` is rendering):
     *
     *  - No argument (or `null`) → the DEFAULT set, `styleguide.data.yaml`.
     *  - `$name` given → the NAMED set `styleguide.data-<name>.yaml`, where
     *    `<name>` must match `^[a-z0-9-]+$` — the SAME id rule
     *    `Router::whitelistVariant()` / `Renderer::renderInner()` already use
     *    for `styleguide.<variant>.twig` variant ids, deliberately reused so
     *    the two flat-suffix-naming families (variant `.twig` siblings and
     *    named `.yaml` data sets) stay consistent.
     *
     * The single `$ref` argument is a PATH, and its segment count selects the
     * shape ({@see parseDataReference()} for the grammar and its validation):
     *
     *   styleguide_data()                        own default set
     *   styleguide_data('gallery')               own named set — unchanged
     *   styleguide_data('component/header')      another fixture's default set
     *   styleguide_data('component/header/dark') another fixture's named set
     *
     * The cross-fixture shapes exist because a fixture's data used to be
     * unshareable, which left `{% include %}` as the only tool — and an include
     * cannot export variables to its caller, so the partial ends up holding
     * every consumer's data as well as rendering it. One downstream project's
     * reached 1147 lines that way, while the component owning that data held
     * none of it.
     *
     * One argument rather than two, deliberately. A second parameter would have
     * to mean "the set" in one call and "the source" in another depending on
     * what the first one looked like; a path says both at once, in the order a
     * reader already expects from the directory layout it mirrors.
     *
     * Two resolution steps run over the parsed YAML, in order:
     *  1. {@see resolvePlaceholders()} — recursively replaces every
     *     `{ placeholder: {...} }` node with the real `Placeholder::generate()`
     *     output (the same shape the Twig `placeholder()` function itself
     *     returns).
     *  2. {@see resolvePaths()} — recursively rebases `src:` / `url:` string
     *     values onto `templateUrl` / `homeUrl` (same rules as
     *     {@see resolveAssetUrl()} already applies to iframe assets / logo
     *     entries).
     *
     * @throws \InvalidArgumentException
     *   When `$name` is the literal string `'default'` — that name is
     *   RESERVED for the no-arg form. Rejected before any filesystem access
     *   (including before the general `^[a-z0-9-]+$` check, though `'default'`
     *   would also pass that regex) so a stray `styleguide.data-default.yaml`
     *   sitting on disk is never loaded by an explicit
     *   `styleguide_data('default')` call — the no-arg form is the only way
     *   to reach the default set.
     * @throws \RuntimeException
     *   When the reference is malformed or names an unknown kind; when
     *   several roots hold no entry `<kind>/<slug>`; when `$name` doesn't match `^[a-z0-9-]+$`;
     *   when the resolved sidecar file doesn't exist on disk — in that case
     *   the message also enumerates whatever `styleguide.data*.yaml` sets
     *   ARE present in the directory (a typo aid), via
     *   {@see describeAvailableDataSets()}, using a path RELATIVE to
     *   `templates_path` (the absolute path is logged via `error_log()`
     *   instead, so it never leaks into rendered 500-page markup); or when
     *   the parsed YAML's top-level node is a bare scalar (a shape that
     *   can't sensibly stand in for the "data" mapping/list the rest of this
     *   pipeline expects). Fixtures are dev-time only, so failing loudly here
     *   — rather than silently returning `[]` — surfaces a typo'd/missing/
     *   malformed-shape sidecar immediately.
     * @throws \Symfony\Component\Yaml\Exception\ParseException
     *   Propagated UNCHANGED from `Yaml::parseFile()` on malformed YAML —
     *   deliberately not wrapped/caught, matching the existing (also
     *   uncaught) contract of `Styleguide::__construct()`'s own
     *   `Yaml::parseFile($config['config_yaml'])` call for the top-level
     *   `styleguide.yaml`. The package doesn't grow a resilience layer here
     *   that it doesn't already have for that file. No `object`/custom-tag
     *   flags are passed to `Yaml::parseFile()`, so `!php/object`-tagged
     *   nodes are never instantiated into real PHP objects (they resolve to
     *   `null`) and arbitrary custom tags (`!mytag …`) throw this same
     *   `ParseException` rather than silently constructing anything.
     *
     * @return array<string, mixed>
     *
     * @param array<string, mixed> $context The render context: `templateUrl`
     *        rebases `src:`, `homeUrl` rebases `url:`.
     *
     * @internal Called by `Renderer` with the fixture it is rendering. A host
     *           calls {@see resolve()}.
     */
    public function resolveFor(?string $ref, string $callerKind, string $callerSlug, array $context = []): array
    {
        [$kind, $slug, $name] = $this->parseDataReference($ref, $callerKind, $callerSlug);

        if ($name === 'default') {
            throw new \InvalidArgumentException(
                'styleguide_data(): "default" is a reserved data set name — '
                . 'use styleguide_data() for the default set, not styleguide_data(\'default\')',
            );
        }

        if ($name !== null && $name !== '' && preg_match('/^[a-z0-9-]+$/D', $name) !== 1) {
            throw new \RuntimeException(sprintf(
                'styleguide_data(): invalid data set name "%s" — must match ^[a-z0-9-]+$ '
                . '(same id rule as styleguide.<variant>.twig variant ids)',
                $name,
            ));
        }

        // The entry's own root: with several roots the sidecar is read from the
        // owner of `<kind>/<slug>/` and from nowhere else.
        $ownerIndex = 0;
        if (!$this->roots->isSingle()) {
            $ownerIndex = $this->roots->ownerIndex($kind, $slug);
            if ($ownerIndex === null) {
                throw new \RuntimeException(sprintf(
                    'styleguide_data(): no template root holds an entry %s/%s',
                    $kind,
                    $slug,
                ));
            }
        }
        $ownerRoot = $this->roots->all()[$ownerIndex];
        $dir = rtrim($ownerRoot, '/') . '/' . $kind . '/' . $slug;

        // Belt-and-braces containment. The whitelist above already makes a
        // traversal segment inexpressible, so this only fires when the path is
        // pulled out of the tree by something the string cannot describe — a
        // symlinked component directory pointing outside `templates_path`.
        // `$from` reaches this method from a project's own Twig template rather
        // than from a request, so that is a consistency guarantee rather than a
        // trust boundary; the package nonetheless resolves every other
        // filesystem read through PathGuard, and an exception here would be a
        // silent one.

        $filename = ($name === null || $name === '') ? 'styleguide.data.yaml' : sprintf('styleguide.data-%s.yaml', $name);
        $file = $dir . '/' . $filename;
        // Path relative to templates_path — used in the exception messages
        // below so an absolute filesystem path never reaches rendered
        // 500-page markup; the absolute path is still logged server-side.
        $relativeFile = $kind . '/' . $slug . '/' . $filename;

        // Containment is checked on the resolved FILE, not on its directory: the
        // sidecar itself can be a symlink pointing out of the tree, and a
        // directory-only check walks straight past that. The lexical whitelist
        // above already makes a traversal segment inexpressible, so this only
        // fires on the one escape a string cannot describe.
        //
        // The reference reaches this method from a project's own Twig template
        // rather than from a request, so this is consistency with how the
        // package resolves every other filesystem read, not a trust boundary.
        if (PathGuard::pathEscapesRoot($ownerRoot, $kind . '/' . $slug . '/' . $filename)) {
            error_log(sprintf('styleguide_data(): sidecar resolves outside templates_path: %s', $file));
            throw new \RuntimeException(sprintf(
                'styleguide_data(): %s resolves outside templates_path',
                $relativeFile,
            ));
        }

        if (!is_file($file)) {
            error_log(sprintf('styleguide_data(): sidecar file not found: %s', $file));
            throw new \RuntimeException(sprintf(
                'styleguide_data(): sidecar file not found: %s (%s)',
                $relativeFile,
                self::describeAvailableDataSets($dir),
            ));
        }

        $parsed = Yaml::parseFile($file);
        if ($parsed === null) {
            // Empty file, a bare `null`/`~` document, an empty map (`{}`),
            // or an empty list (`[]`) — all treated as "no data" rather than
            // an error; a component whose demo doesn't need any data yet
            // shouldn't be forced to author a placeholder mapping.
            $data = [];
        } elseif (is_array($parsed)) {
            $data = $parsed;
        } else {
            // A bare scalar top-level node (`"hello"`, `42`, `true`, …) can't
            // stand in for the mapping/list this pipeline expects — fail
            // loudly with a message naming the actual shape found, rather
            // than silently coercing to `[]` and masking an authoring
            // mistake (e.g. a stray unindented value at the top of the file).
            error_log(sprintf(
                'styleguide_data(): sidecar top-level node is not a mapping/list: %s (found %s)',
                $file,
                get_debug_type($parsed),
            ));
            throw new \RuntimeException(sprintf(
                'styleguide_data(): expected a YAML mapping or list at the top level of %s, found a bare %s '
                . 'value instead — sidecar files must contain a mapping or list',
                $relativeFile,
                get_debug_type($parsed),
            ));
        }

        $data = self::resolvePlaceholders($data);
        $data = self::resolvePaths($data, $context);

        return $data;
    }

    /**
     * Builds the "(did you mean one of: …)"-shaped fragment for the
     * missing-sidecar `RuntimeException` message — enumerates whichever
     * `styleguide.data*.yaml` sets actually exist in `$dir`, so a typo'd
     * name (or a missing default when only named sets exist) points
     * straight at what IS available instead of leaving the developer to
     * `ls` the directory themselves.
     */
    private static function describeAvailableDataSets(string $dir): string
    {
        $sets = self::listAvailableDataSets($dir);

        return $sets === []
            ? 'no styleguide.data*.yaml files found in this directory'
            : 'available data sets in this directory: ' . implode(', ', $sets);
    }

    /**
     * Lists the data-set names present in `$dir`, exactly as they'd be
     * passed to `styleguide_data()`: the bare `styleguide.data.yaml` sidecar
     * (if present) is reported as `'default'`; each
     * `styleguide.data-<name>.yaml` sibling is reported as `<name>`.
     * Alphabetically sorted for deterministic, readable error messages.
     *
     * @return list<string>
     */
    private static function listAvailableDataSets(string $dir): array
    {
        $sets = [];
        if (is_file($dir . '/styleguide.data.yaml')) {
            $sets[] = 'default';
        }
        foreach (glob($dir . '/styleguide.data-*.yaml') ?: [] as $path) {
            if (preg_match('/^styleguide\.data-([a-z0-9-]+)\.yaml$/', basename($path), $m) === 1) {
                $sets[] = $m[1];
            }
        }
        sort($sets);

        return $sets;
    }

    /**
     * Recursively resolves `{ placeholder: {...} }` mapping nodes anywhere in
     * a `styleguide.data.yaml` tree into the SAME shape the Twig
     * `placeholder()` function itself returns ({@see Placeholder::generate()}
     * — a one-element list). So:
     *
     *   image:
     *     placeholder:
     *       subject: people
     *       seed: 42
     *
     * resolves to exactly what `image: placeholder({subject: 'people', seed:
     * 42})` would have produced inline in a `.twig` fixture.
     *
     * A node matches only when `placeholder` is its SOLE key — deliberately
     * narrow so a legitimate map that happens to have a sibling key literally
     * named `placeholder` (holding an unrelated shape) isn't misdetected.
     * Runs top-down (checks the current node before recursing into it), so a
     * matched node's own opts (`subject`, `seed`, …) are never themselves
     * walked for further placeholder/path resolution — correct, since those
     * are `Placeholder::generate()` parameters, not further data.
     *
     * Before calling {@see Placeholder::generate()}, `ratio:` is accepted as
     * a YAML-only alias for `aspect:` (see {@see applyRatioAlias()}) — the
     * README/API.md examples write `ratio: "16:9"`, but `Placeholder::
     * generate()` itself only ever reads `aspect`. The alias is resolved
     * HERE (the sidecar path), not inside `Placeholder::generate()` — a
     * direct `placeholder({ratio: …})` call from a `.twig` fixture is
     * unaffected, `ratio:` only has meaning inside a YAML sidecar.
     */
    private static function resolvePlaceholders(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }
        if (count($data) === 1 && array_key_exists('placeholder', $data) && is_array($data['placeholder'])) {
            return Placeholder::generate(self::applyRatioAlias($data['placeholder']));
        }
        $out = [];
        foreach ($data as $key => $value) {
            $out[$key] = self::resolvePlaceholders($value);
        }
        return $out;
    }

    /**
     * Maps a YAML sidecar's `ratio:` key onto `Placeholder::generate()`'s
     * own `aspect:` option before the call.
     *
     * `ratio:` is written `"W:H"` (colon-separated, e.g. `"16:9"`) in every
     * README/API.md example, while `aspect:` (the option `Placeholder::
     * generate()` actually reads) expects a `"W/H"` (slash-separated, e.g.
     * `"3/2"`) string — so the alias also normalises the separator, not just
     * the key name. Without that normalisation `Placeholder::
     * resolveDimensions()`'s `explode('/', $aspect)` would never split a
     * colon-separated value and silently fall back to a bogus 16:1-shaped
     * ratio for an input like `"16:9"`.
     *
     * `aspect:`, when explicitly present alongside `ratio:`, always wins —
     * `ratio:` is dropped either way so it never reaches `Placeholder::
     * generate()`'s own `$opts` (and therefore never shows up in the
     * returned image array's `_placeholderOpts` diagnostic either).
     *
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private static function applyRatioAlias(array $opts): array
    {
        if (!array_key_exists('ratio', $opts)) {
            return $opts;
        }
        $ratio = $opts['ratio'];
        unset($opts['ratio']);

        if (!array_key_exists('aspect', $opts) && is_string($ratio)) {
            $opts['aspect'] = str_replace(':', '/', $ratio);
        }

        return $opts;
    }

    /**
     * Recursively rebases `src:` / `url:` string values anywhere in a
     * `styleguide.data.yaml` tree, mirroring the exact rules
     * {@see resolveAssetUrl()} already applies to `iframe.css` /
     * `project.favicon` / `styleguide.logo[*].src`:
     *
     *  - `src:` → rebased onto `$context['templateUrl']` (the
     *    consumer's asset base). Absent/empty `templateUrl` → no-op
     *    (standalone layout, byte-for-byte the historical behaviour).
     *  - `url:` → rebased onto `$context['homeUrl']` ONLY when that
     *    key is present in the render context as a non-empty string;
     *    otherwise the value is left untouched (never throws).
     *  - Absolute values (scheme incl. `data:`, `/`, `//`) always pass
     *    through unchanged — enforced by `resolveAssetUrl()` itself.
     *
     * @param array<string, mixed> $context
     */
    private static function resolvePaths(mixed $data, array $context): mixed
    {
        if (!is_array($data)) {
            return $data;
        }
        $out = [];
        foreach ($data as $key => $value) {
            if ($key === 'src' && is_string($value)) {
                $assetBase = (string) ($context['templateUrl'] ?? '');
                $out[$key] = Renderer::resolveAssetUrl($value, $assetBase);
            } elseif ($key === 'url' && is_string($value)) {
                $homeUrl = $context['homeUrl'] ?? null;
                $out[$key] = (is_string($homeUrl) && $homeUrl !== '')
                    ? Renderer::resolveAssetUrl($value, $homeUrl)
                    : $value;
            } else {
                $out[$key] = self::resolvePaths($value, $context);
            }
        }
        return $out;
    }
}
