<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Cli;

use Parisek\Styleguide\Bridge\Symfony\FrontController;
use Parisek\Styleguide\CorruptBuildException;
use Parisek\Styleguide\MountPath;
use Parisek\Styleguide\Styleguide;
use Parisek\Styleguide\UnobservableRenderException;
use Twig\Error\LoaderError;

/**
 * Diagnoses one project's styleguide configuration.
 *
 * Deliberately narrow: it reports what `fromYaml()` accepts and the runtime
 * then fails on, or silently ignores. Everything `fromYaml()` already refuses
 * — a missing required key, a key of the wrong type, a run-truth key in the
 * YAML — is reported here as the one finding it is, with the library's own
 * message, rather than re-validated a second time. Two validators of the same
 * YAML would drift, and the one a consumer actually meets is `fromYaml()`.
 *
 * What is left is the set of failures nothing catches today:
 *
 * - A path that resolves but does not exist. `registerConventionalNamespaces()`
 *   skips a namespace whose directory is absent, so a typo in
 *   `namespaces.foo` never errors — templates under `@foo` just stop
 *   resolving, and the message a developer sees is "template not found".
 * - A built `dist/` that has gone stale. A missing `#sg-config` injection
 *   point throws `CorruptBuildException`, but only on a live request; an
 *   asset the shell references and the build no longer contains fails in the
 *   browser, where PHP never learns about it.
 * - `base_url`. A mount other than the default, which the web server has to
 *   route; an invalid one is already the `config` error.
 * - The helper names the package puts on a Twig environment, which a consumer
 *   with its own `component_*` needs before Twig locks its extension set.
 *
 * Every check answers a question a developer would otherwise answer by
 * deploying.
 */
final class Doctor
{
    /**
     * @param bool|null $frameworkBundleAvailable null = detect; set by tests
     */
    public function __construct(private readonly ?bool $frameworkBundleAvailable = null) {}

    /**
     * @return list<DoctorFinding>
     */
    public function run(string $configPath): array
    {
        try {
            $styleguide = Styleguide::fromYaml($configPath);
        } catch (\Throwable $e) {
            // Nothing further is checkable: every other check needs the
            // resolved configuration this call would have produced. Reported
            // with the library's own message so the text a consumer reads
            // here is the text they would have met at runtime.
            return [new DoctorFinding(
                LintSeverity::Error,
                'config',
                $e->getMessage(),
                // A loader error at this point is always templates_path: it is
                // the only directory handed to Twig before anything renders,
                // and Twig's own message names the path without naming the key
                // the reader has to edit.
                $e instanceof LoaderError
                    ? 'That is bootstrap.templates_path. Relative paths resolve against the directory '
                        . 'holding styleguide.yaml, not the working directory.'
                    : 'Fix styleguide.yaml and run doctor again — the remaining checks need a loadable '
                        . 'config.',
            )];
        }

        return $this->runFor($styleguide, $configPath);
    }

    /**
     * The checks, against a `Styleguide` that is already built.
     *
     * Separate from {@see run()} so a test can point the dist checks at a
     * throwaway directory. `dist_path` is a run-truth key — `fromYaml()`
     * refuses it — so there is no way to reach those two branches through a
     * YAML file, and an untestable check is one that quietly stops working.
     *
     * @return list<DoctorFinding>
     */
    public function runFor(Styleguide $styleguide, string $configPath): array
    {
        $diagnostics = $styleguide->diagnostics();

        return [
            ...$this->checkPaths($diagnostics['paths']),
            ...$this->checkDist($diagnostics['dist']),
            ...$this->checkBaseUrl($configPath),
            ...$this->checkFrontController($configPath),
            ...$this->checkRender($styleguide),
            ...$this->checkSections($styleguide),
            ...$this->reportShadowed($diagnostics['shadowed']),
            ...$this->reportHelpers($diagnostics['helpers']),
        ];
    }

    /**
     * `components.sections`: an entry that never takes a component, an exact
     * duplicate, an entry another one shadows, and how many components sit in
     * hidden sections. An entry that matches nothing is a notice, because a
     * shared base may name components that a project does not ship.
     *
     * @return list<DoctorFinding>
     */
    private function checkSections(Styleguide $styleguide): array
    {
        $report = $styleguide->sectionsReport();
        if ($report === null) {
            return [];
        }
        $sections = $report['sections'];
        $findings = [];
        foreach ($sections->diagnose($report['components']) as $finding) {
            $entry = $sections->describe($finding['entry']);
            $other = $finding['other'] === null ? null : $sections->describe($finding['other']);
            $findings[] = match ($finding['type']) {
                'duplicate' => new DoctorFinding(
                    LintSeverity::Warning,
                    'sections',
                    sprintf('%s repeats %s and can never take a component.', $entry, (string) $other),
                    'Remove one of the two entries.',
                ),
                'shadowed' => new DoctorFinding(
                    LintSeverity::Warning,
                    'sections',
                    sprintf(
                        '%s takes no component: every component it matches goes to %s.',
                        $entry,
                        $other ?? 'another entry',
                    ),
                    'Remove the entry, or move it so that it wins. A component entry beats kind and category; '
                        . 'the earlier entry wins inside a tier.',
                ),
                default => new DoctorFinding(
                    LintSeverity::Notice,
                    'sections',
                    sprintf('%s takes no component in templates_path.', $entry),
                    'Remove the entry if it is a typo. A shared base may keep an entry for components that '
                        . 'this project does not ship.',
                ),
            };
        }

        $hidden = [];
        foreach ($report['components'] as $component) {
            if ($sections->resolve($component)['hidden']) {
                $hidden[] = (string) ($component['id'] ?? '');
            }
        }
        if ($hidden !== []) {
            $findings[] = new DoctorFinding(
                LintSeverity::Notice,
                'sections',
                sprintf(
                    '%d component%s sit%s in hidden sections: %s',
                    count($hidden),
                    count($hidden) === 1 ? '' : 's',
                    count($hidden) === 1 ? 's' : '',
                    implode(', ', array_slice($hidden, 0, 10)) . (count($hidden) > 10 ? ', …' : ''),
                ),
                'They stay out of the sidebar, the grid, the board and the search, and still render by URL. '
                    . '`styleguide list --sections` shows each component and its section.',
            );
        }

        return $findings;
    }

    /**
     * A front controller beside styleguide.yaml that serves the catalogue
     * through Bridge\Symfony\FrontController needs symfony/framework-bundle,
     * which the package only suggests. Without it every request answers a
     * plain-text 500 — found here instead of on the first page load.
     *
     * @return list<DoctorFinding>
     */
    private function checkFrontController(string $configPath): array
    {
        $index = dirname($configPath) . '/index.php';
        $source = is_file($index) ? (string) @file_get_contents($index) : '';

        if (!self::referencesFrontController($source)) {
            return [];
        }

        $available = $this->frameworkBundleAvailable
            ?? class_exists(\Symfony\Bundle\FrameworkBundle\FrameworkBundle::class);

        if ($available) {
            return [];
        }

        return [new DoctorFinding(
            LintSeverity::Error,
            'front-controller',
            sprintf('%s serves the catalogue through Bridge\\Symfony\\FrontController, and symfony/framework-bundle is not installed.', $index),
            'Run `composer require symfony/framework-bundle`. The package only suggests it, because '
                . 'Styleguide::run() needs no Symfony.',
        )];
    }

    /**
     * True when PHP code — not a comment or a string — names
     * Bridge\Symfony\FrontController by its full name, as a `use` (aliased
     * or not) or inline.
     */
    private static function referencesFrontController(string $source): bool
    {
        if ($source === '') {
            return false;
        }

        $groupPrefix = null;
        $lastName = null;

        foreach (token_get_all($source) as $token) {
            if (!\is_array($token)) {
                // `use Prefix\{A, B\C}`: names inside the braces are relative
                // to the name before them.
                if ($token === '{' && $lastName !== null) {
                    $groupPrefix = $lastName;
                } elseif ($token === '}') {
                    $groupPrefix = null;
                }
                $lastName = null;
                continue;
            }

            if ($token[0] === \T_NS_SEPARATOR || $token[0] === \T_WHITESPACE) {
                continue;
            }

            if (!\in_array($token[0], [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true)) {
                $lastName = null;
                continue;
            }

            $name = ltrim($token[1], '\\');
            $lastName = $name;

            // The fully qualified name, in a `use` (aliased or not, grouped or
            // not) or inline. An unrelated class that happens to be called
            // FrontController is not the bridge.
            if ($name === FrontController::class
                || ($groupPrefix !== null && $groupPrefix . '\\' . $name === FrontController::class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $paths
     * @return list<DoctorFinding>
     */
    private function checkPaths(array $paths): array
    {
        $findings = [];
        foreach ($paths as $key => $path) {
            // typography_config names a file; every other key names a
            // directory. Checking the wrong one would pass a directory named
            // like the config file, which is the sort of near-miss a
            // diagnostic exists to catch.
            $exists = $key === 'typography_config' ? is_file($path) : is_dir($path);
            if ($exists) {
                continue;
            }

            $findings[] = new DoctorFinding(
                LintSeverity::Error,
                'paths',
                sprintf("bootstrap.%s points at '%s', which does not exist.", $key, $path),
                str_starts_with($key, 'namespaces.')
                    ? 'A namespace whose directory is absent is skipped silently, so templates using it '
                        . 'fail with "template not found" instead. Fix the path or drop the namespace.'
                    : 'Relative paths resolve against the directory holding styleguide.yaml, not the '
                        . 'working directory.',
            );
        }

        return $findings;
    }

    /**
     * @return list<DoctorFinding>
     */
    private function checkDist(string $distRoot): array
    {
        $index = $distRoot . '/index.html';
        if (!is_file($index)) {
            return [new DoctorFinding(
                LintSeverity::Error,
                'dist',
                sprintf("The built SPA is missing: no index.html in '%s'.", $distRoot),
                'Run the frontend build, or install the package from a release rather than a git '
                    . 'archive that excludes dist/.',
            )];
        }

        $html = (string) file_get_contents($index);
        $findings = [];

        if (preg_match(CorruptBuildException::INJECTION_POINT_PATTERN, $html) !== 1) {
            // The CorruptBuildException condition, tested against that
            // exception's own pattern. Worth its own check because the
            // exception only ever fires on a live request, which means a
            // broken deploy is discovered by a visitor — and worth sharing
            // the pattern because a review found the two disagreeing: a
            // build whose script tag had lost its `type` attribute passed
            // the diagnostic and then threw on the first request.
            $findings[] = new DoctorFinding(
                LintSeverity::Error,
                'dist',
                'dist/index.html has lost its #sg-config injection point.',
                'Rebuild the frontend. Without it the SPA cannot be handed its configuration and '
                    . 'every catalogue request answers 500.',
            );
        }

        foreach ($this->referencedAssets($html) as $asset) {
            if (is_file($distRoot . '/' . $asset)) {
                continue;
            }
            // PHP never learns about this one: the shell is served, the
            // browser asks for the asset, and the page is blank.
            $findings[] = new DoctorFinding(
                LintSeverity::Error,
                'dist',
                sprintf(
                    "dist/index.html references '%s', and the build does not contain it.",
                    $asset,
                ),
                'The built shell and its assets are out of step. Rebuild the frontend and commit dist/ '
                    . 'as one change.',
            );
        }

        return $findings;
    }

    /**
     * Asset paths the built shell requests, relative to the dist root.
     *
     * Only the package's own `/styleguide/assets/…` references. An absolute
     * URL or a path outside the prefix belongs to the host application, and
     * doctor knows nothing about where that is served from.
     *
     * The `assets/` segment is stripped: it is part of the route, not of the
     * layout on disk. `/styleguide/assets/styleguide.js` is served from
     * `dist/styleguide.js`, because the router hands AssetServer the path
     * BELOW that segment and AssetServer resolves it against the dist root.
     * Keeping the segment made every asset look missing — the first thing
     * running this command against the real dist/ reported.
     *
     * @return list<string>
     */
    private function referencedAssets(string $html): array
    {
        // `./x` is what the relative build emits; `<default mount>/assets/x`
        // is what a build from before it baked in. Both name a file in dist/.
        preg_match_all('~(?:src|href)="(?:\./|' . preg_quote(MountPath::DEFAULT, '~') . '/assets/)([^"]+)"~', $html, $matches);

        /** @var list<string> $assets */
        $assets = array_values(array_unique($matches[1]));

        return $assets;
    }

    /**
     * @return list<DoctorFinding>
     */
    private function checkBaseUrl(string $configPath): array
    {
        try {
            $data = (array) \Symfony\Component\Yaml\Yaml::parseFile($configPath);
        } catch (\Throwable) {
            // Unreachable in practice: fromYaml() parsed this file already.
            return [];
        }

        $bootstrap = is_array($data['bootstrap'] ?? null) ? $data['bootstrap'] : [];
        if (!array_key_exists('base_url', $bootstrap)) {
            return [];
        }

        // An invalid value never reaches here: the constructor refuses it and
        // run() reports that as the `config` error, in the runtime's words.
        $mount = MountPath::normalise($bootstrap['base_url']);

        if ($mount === MountPath::DEFAULT) {
            return [];
        }

        // Worth knowing, not wrong: the catalogue moves, and nothing inside
        // PHP can check the web server sends that path to the front
        // controller.
        return [new DoctorFinding(
            LintSeverity::Notice,
            'base_url',
            sprintf("The catalogue is served at '%s', not at %s.", $mount, MountPath::DEFAULT),
            sprintf('The web server must send %s and everything under it to the front controller.', $mount),
        )];
    }

    /**
     * @return list<DoctorFinding>
     */
    private function checkRender(Styleguide $styleguide): array
    {
        $inventory = $styleguide->inventory();
        if ($inventory === []) {
            return [new DoctorFinding(
                LintSeverity::Warning,
                'render',
                'The catalogue is empty: templates_path holds no component, page or doc fixture.',
                'A fixture is a `<kind>/<slug>/styleguide.twig` next to the template. Without one the '
                    . 'catalogue loads and shows nothing.',
            )];
        }

        $first = $inventory[0];
        try {
            $styleguide->renderObserved($first['kind'], $first['slug'], $first['variant']);
        } catch (UnobservableRenderException $e) {
            // The host owns part of the render path on purpose (a host
            // `addFunction('component_*')`, a concrete `component_<id>`). The
            // configuration renders; only the trace cannot be trusted.
            return [new DoctorFinding(
                LintSeverity::Notice,
                'render',
                'The render was not checked: ' . $e->getMessage(),
                'Intended when the host renders components itself. `renderObserved()`, the `null-content` '
                    . 'lint rule and the render check cannot run on this environment.',
            )];
        } catch (\Throwable $e) {
            // One render, not all of them, and NOT a check on the fixture's
            // Twig. `renderObserved()` tolerates an unknown helper by design
            // — that is what `Styleguide::invokeTwigFunction()`'s fallback is
            // for — so a broken template comes back as rendered output, not
            // as a throw. `styleguide lint` is what walks fixtures.
            //
            // What reaches this branch is configuration that only fails once
            // something renders: a translations catalogue or typography
            // config that loads and then cannot be used. Rare, which is why
            // there is no test standing over it; left in because the
            // alternative is doctor itself dying with a stack trace.
            return [new DoctorFinding(
                LintSeverity::Error,
                'render',
                sprintf(
                    "Rendering %s '%s'%s failed: %s",
                    $first['kind'],
                    $first['slug'],
                    $first['variant'] === null ? '' : sprintf(" variant '%s'", $first['variant']),
                    $e->getMessage(),
                ),
                'The configuration loads but cannot render. Run `styleguide lint` for the whole tree.',
            )];
        }

        return [];
    }

    /**
     * One finding per bundled helper that a host definition shadows. The
     * host's version renders, as in production, and a project can mean it, so
     * the finding does not fail a build: a notice, as the helper listing is.
     * A `Warning` fails a build (LintSeverity::failsBuild()).
     *
     * The CLI builds the catalogue from `styleguide.yaml`, which cannot carry
     * `twig_extensions`, so `styleguide doctor` on the command line does not
     * see a host extension. {@see runFor()} on a `Styleguide` the host built
     * does.
     *
     * @param list<string> $names `name()` or `|name`
     * @return list<DoctorFinding>
     */
    private function reportShadowed(array $names): array
    {
        $findings = [];
        foreach ($names as $name) {
            $findings[] = new DoctorFinding(
                LintSeverity::Notice,
                'twig',
                sprintf('The host defines %s, so it replaces the styleguide helper of the same name. Components render with the host\'s version.', $name),
                'Intended when production calls the same host helper. Otherwise rename the host helper, or '
                    . 'leave it out of the environment the catalogue uses.',
            );
        }

        return $findings;
    }

    /**
     * @param list<string> $names
     * @return list<DoctorFinding>
     */
    private function reportHelpers(array $names): array
    {
        return [new DoctorFinding(
            LintSeverity::Notice,
            'twig',
            sprintf('%d helpers are registered on the Twig environment: %s', count($names), implode(', ', $names)),
            'A host helper with the name of a styleguide helper wins when it is on the environment before '
                . 'the styleguide is built (an extension, `addFunction()` or `addFilter()`). A host that '
                . 'registers StyleguideTwigExtension itself must add its own extension after it. The extras '
                . '(`create_attribute()`, `|typography`, Intl, String, `dump()`) are whole extensions and win '
                . 'over a host extension\'s helper of the same name, not over `addFunction()` / `addFilter()`. Nothing may read from the '
                . 'environment first — Twig locks its extension set on the first read. See README § *If '
                . 'your environment is already initialised*.',
        )];
    }
}
