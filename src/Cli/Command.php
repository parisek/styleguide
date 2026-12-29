<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Cli;

use Parisek\Styleguide\Bridge\Symfony\FrontController;
use Parisek\Styleguide\ComponentFilter;
use Parisek\Styleguide\ComponentParser;
use Parisek\Styleguide\ComponentSections;
use Parisek\Styleguide\MaintenanceRenderer;
use Parisek\Styleguide\Renderer;
use Parisek\Styleguide\Styleguide;
use Symfony\Component\Yaml\Yaml;

/**
 * CLI surface for the styleguide component catalogue.
 *
 * Thin wrapper around ComponentParser that exposes list/show subcommands so
 * AI assistants and tooling can read the catalogue without booting the SPA.
 */
final class Command
{
    private const ALLOWED_TYPES = ['component', 'page', 'doc'];

    /**
     * @param array<int,string> $argv  Arguments excluding program name.
     * @param resource $stdout
     * @param resource $stderr
     */
    public function run(array $argv, $stdout, $stderr): int
    {
        if ($argv === [] || $argv[0] === '--help' || $argv[0] === '-h') {
            fwrite($stdout, $this->helpText());
            return $argv === [] ? 1 : 0;
        }

        $command = $argv[0];
        [$flags, $positional] = $this->parseFlags(array_slice($argv, 1));

        if (isset($flags['help'])) {
            fwrite($stdout, $this->helpText());
            return 0;
        }

        if ($command === 'lint') {
            return $this->runLint($flags, $stdout, $stderr);
        }

        if ($command === 'maintenance:render') {
            return $this->runMaintenanceRender($flags, $stdout, $stderr);
        }

        if ($command === 'doctor') {
            return $this->runDoctor($flags, $stdout, $stderr);
        }

        if ($command === 'front-controller:init') {
            return $this->runFrontControllerInit($flags, $stdout, $stderr);
        }

        $rawType = $flags['type'] ?? 'component';
        if (!is_string($rawType) || !in_array($rawType, self::ALLOWED_TYPES, true)) {
            fwrite($stderr, "Invalid --type. Allowed: component, page, doc.\n");
            return 1;
        }
        $type = $rawType;

        if ($command !== 'list' && $command !== 'show') {
            fwrite($stderr, sprintf("Unknown command: %s\nRun: styleguide --help\n", $command));
            return 1;
        }

        if ($command === 'show' && $positional === []) {
            fwrite($stderr, sprintf("Missing %s id. Usage: styleguide show <id>\n", $type));
            return 1;
        }

        $templates = $this->resolveTemplatesPath($flags['templates'] ?? null);
        if ($templates === null) {
            fwrite($stderr, "templates/ directory not found. Use --templates=<path>.\n");
            return 1;
        }

        $parser = new ComponentParser($templates);
        // `components.include` and `pages.include` in the styleguide.yaml found
        // by --config or by convention: list and show see the same entries as
        // the catalogue, and every `usage` names only listed entries. No
        // styleguide.yaml, or no key: nothing changes. A bad key is an error
        // for the type that is listed; for another type it is ignored.
        $configPath = $this->resolveConfigPath($flags['config'] ?? null);
        if ($configPath !== null) {
            try {
                $data = (array) Yaml::parseFile($configPath);
            } catch (\Throwable) {
                $data = []; // `doctor` reports a broken file; list stays as it was
            }
            foreach (['component', 'page'] as $kind) {
                $filter = null;
                try {
                    $filter = ComponentFilter::fromConfig($data[$kind . 's'] ?? null, $kind);
                    $filter?->assertAllExist($parser->listDirectories($kind));
                } catch (\InvalidArgumentException $e) {
                    if ($type === $kind) {
                        fwrite($stderr, sprintf("%s: %s\n", $configPath, $e->getMessage()));
                        return 1;
                    }
                    $filter = null;
                }
                $kind === 'component' ? $parser->restrictComponents($filter) : $parser->restrictPages($filter);
            }
        }
        $pretty = isset($flags['pretty']);

        // `components.sections`: the same resolver as the catalogue, so `list`
        // and `show` name the section of a component and the entry that took it.
        $sections = null;
        if ($type === 'component' && $configPath !== null) {
            try {
                $sections = ComponentSections::fromConfig(((array) Yaml::parseFile($configPath))['components'] ?? null);
            } catch (\Throwable $e) {
                // `show` promises the section fields and `--sections` asks for
                // them: a broken block is an error there. Plain `list` keeps
                // its shape and leaves the report to `doctor`.
                if (isset($flags['sections']) || $command === 'show') {
                    fwrite($stderr, sprintf("%s: %s\n", $configPath, $e->getMessage()));
                    return 1;
                }
            }
        }
        if (isset($flags['sections']) && $sections === null) {
            fwrite($stderr, $type !== 'component'
                ? "--sections applies to components only.\n"
                : "No `components.sections` in styleguide.yaml. Use --config=<path>.\n");
            return 1;
        }

        if ($command === 'list') {
            $data = $parser->parseAll($type);
            if ($sections !== null && isset($flags['sections'])) {
                $data = array_map(fn(array $item): array => $this->withSection($item, $sections), $data);
            }
            return $this->writeJson($data, $pretty, $stdout, $stderr);
        }

        $id = $positional[0];
        $data = $parser->parse($type, $id);
        if ($data === null) {
            $label = ucfirst($type);
            fwrite($stderr, sprintf("%s \"%s\" not found.\n", $label, $id));
            return 1;
        }
        if ($sections !== null) {
            $data = $this->withSection($data, $sections);
        }
        return $this->writeJson($data, $pretty, $stdout, $stderr);
    }

    /**
     * @param array<string,mixed> $item a parsed component
     * @return array<string,mixed> the component with `section` (the id, as in /api/components),
     *         `section_entry` (the zero-based index in `components.sections`, null for the
     *         implicit section), `section_tier` and `section_hidden`
     */
    private function withSection(array $item, ComponentSections $sections): array
    {
        $resolved = $sections->resolve($item);
        $item['section'] = $resolved['id'];
        $item['section_entry'] = $resolved['index'];
        $item['section_tier'] = $resolved['index'] === null ? 'implicit' : ComponentSections::tierName($resolved['tier']);
        $item['section_hidden'] = $resolved['hidden'];

        return $item;
    }

    /**
     * @param array<string,string|true> $flags
     * @param resource $stdout
     * @param resource $stderr
     */
    private function runLint(array $flags, $stdout, $stderr): int
    {
        $rawType = $flags['type'] ?? null;
        if ($rawType !== null && (!is_string($rawType) || !in_array($rawType, self::ALLOWED_TYPES, true))) {
            fwrite($stderr, "Invalid --type. Allowed: component, page, doc.\n");
            return 2;
        }

        $rawFormat = $flags['format'] ?? 'text';
        if (!is_string($rawFormat) || !in_array($rawFormat, ['text', 'json'], true)) {
            fwrite($stderr, "Invalid --format. Allowed: text, json.\n");
            return 2;
        }

        $templates = $this->resolveTemplatesPath($flags['templates'] ?? null);
        if ($templates === null) {
            fwrite($stderr, "templates/ directory not found. Use --templates=<path>.\n");
            return 2;
        }

        try {
            $ignores = $this->resolveIgnores($templates, $flags['ignore'] ?? null);
        } catch (\RuntimeException $e) {
            // Exit 2 (usage/internal), never 1: a malformed ignore file is not
            // "the templates have findings", and conflating the two would make
            // a typo here look like a lint regression in the tree.
            fwrite($stderr, $e->getMessage() . "\n");
            return 2;
        }

        $types = $rawType === null ? null : [$rawType];
        $linter = new Linter($templates, $ignores);
        $renderFindings = null;
        if (!isset($flags['no-render'])) {
            try {
                $renderFindings = $this->nullContentFindings($flags['config'] ?? null, $types, $stderr);
            } catch (\InvalidArgumentException $e) {
                fwrite($stderr, $e->getMessage() . "\n");
                return 2;
            } catch (\LogicException $e) {
                // The environment cannot record a trace: a run that went on
                // would report a clean `null-content` it never checked.
                fwrite($stderr, $e->getMessage() . "\n");
                return 2;
            }
        }
        $findings = $linter->run($types, $renderFindings);
        $suppressed = $linter->suppressedFindings();

        if ($rawFormat === 'json') {
            $payload = array_map(static fn(LintFinding $finding): array => $finding->toArray(), $findings);
            // A JSON-encode failure here is an internal error, not "findings
            // present" — map it to lint's own exit code 2, distinct from
            // writeJson()'s generic list/show 0/1 contract.
            if ($this->writeJson($payload, isset($flags['pretty']), $stdout, $stderr) !== 0) {
                return 2;
            }
        } else {
            foreach ($findings as $finding) {
                fwrite($stdout, sprintf(
                    "%s  %s  %s\n",
                    strtoupper($finding->severity->value),
                    $finding->file,
                    $finding->message,
                ));
            }
        }

        // Always announced, and on STDERR so it reaches a human without
        // disturbing either output contract (`--format=json` emits a bare
        // array; the text format is one finding per line). Silent suppression
        // is how a lint gate quietly stops meaning anything.
        if ($suppressed !== []) {
            fwrite($stderr, sprintf("%d finding(s) suppressed by the ignore list.\n", count($suppressed)));
        }

        foreach ($findings as $finding) {
            if ($finding->severity->failsBuild()) {
                return 1;
            }
        }
        return 0;
    }

    /**
     * The `null-content` rule: renders every fixture of the project in
     * `styleguide.yaml`.
     *
     * Returns `null` when the rule could not run, and says so on STDERR. It
     * does not fail the run: `lint` worked from `--templates` alone before this
     * rule existed, and a project with no `styleguide.yaml` in reach, or one
     * that does not load (`doctor` reports that), must not start exiting
     * non-zero for it. The skip is announced for the same reason suppressions
     * are: a check that did not run must not look like one that passed.
     *
     * @param list<string>|null $types
     * @param resource $stderr
     * @return list<LintFinding>|null
     * @throws \LogicException When the Twig environment cannot be observed.
     */
    private function nullContentFindings(string|bool|null $configOverride, ?array $types, $stderr): ?array
    {
        // An explicit --config that is not a file is a usage error. Falling
        // back to ./styleguide.yaml would render a different project than the
        // one named, or skip the rule without a word.
        if ($configOverride !== null && (!is_string($configOverride) || !is_file($configOverride))) {
            throw new \InvalidArgumentException(sprintf('--config file not found: %s', is_string($configOverride) ? $configOverride : '(no value)'));
        }
        $configPath = $this->resolveConfigPath($configOverride);
        if ($configPath === null) {
            fwrite($stderr, "null-content skipped: no styleguide.yaml found. Use --config=<path>, or --no-render to silence this.\n");
            return null;
        }

        try {
            $styleguide = Styleguide::fromYaml($configPath);
        } catch (\Exception $e) {
            // Exceptions are configuration errors (bad YAML, a missing path).
            // A bug in the package or a project extension is an \Error
            // (TypeError and the like): not a skip, it reaches the user.
            fwrite($stderr, sprintf("null-content skipped: %s does not load (%s). Run `styleguide doctor`.\n", $configPath, $e->getMessage()));
            return null;
        }

        return (new NullContentCheck())->run($styleguide, $types);
    }

    /**
     * Report what this project's configuration will do at runtime.
     *
     * Same exit-code contract as `lint`: 0 clean, 1 findings that fail a
     * build, 2 usage. `LintSeverity::failsBuild()` decides which is which, so
     * a notice — the helper-name listing — never fails CI on its own.
     *
     * @param array<string,string|true> $flags
     * @param resource $stdout
     * @param resource $stderr
     */
    private function runDoctor(array $flags, $stdout, $stderr): int
    {
        $rawFormat = $flags['format'] ?? 'text';
        if (!is_string($rawFormat) || !in_array($rawFormat, ['text', 'json'], true)) {
            fwrite($stderr, "Invalid --format. Allowed: text, json.\n");
            return 2;
        }

        $configPath = $this->resolveConfigPath($flags['config'] ?? null);
        if ($configPath === null) {
            fwrite($stderr, "styleguide.yaml not found. Use --config=<path>.\n");
            return 2;
        }

        $findings = (new Doctor())->run($configPath);

        if ($rawFormat === 'json') {
            $payload = array_map(static fn(DoctorFinding $finding): array => $finding->toArray(), $findings);
            // Same split as runLint(): an encode failure is this command's own
            // exit 2, not "findings present".
            if ($this->writeJson($payload, isset($flags['pretty']), $stdout, $stderr) !== 0) {
                return 2;
            }
        } else {
            fwrite($stdout, sprintf("Checked %s\n\n", $configPath));
            foreach ($findings as $finding) {
                fwrite($stdout, sprintf(
                    "%-7s %-10s %s\n",
                    strtoupper($finding->severity->value),
                    $finding->check,
                    $finding->message,
                ));
                if ($finding->remedy !== '') {
                    // Indented under its finding rather than on the same line:
                    // a remedy is a sentence or two, and a reader scanning for
                    // what is wrong should be able to skip them.
                    fwrite($stdout, sprintf("        %-10s %s\n", '', $finding->remedy));
                }
            }
        }

        foreach ($findings as $finding) {
            if ($finding->severity->failsBuild()) {
                return 1;
            }
        }
        return 0;
    }

    /**
     * Render the outage screen to one self-contained HTML file.
     *
     * Everything the render needs is already declared in `styleguide.yaml`:
     * `bootstrap:` locates the templates, the static root and the `.mo`
     * catalogues, and `iframe.css` names the stylesheet a rendered page needs.
     * Reading them here rather than adding flags keeps one source of truth —
     * the file the styleguide itself boots from.
     *
     * @param array<string,string|true> $flags
     * @param resource $stdout
     * @param resource $stderr
     */
    private function runMaintenanceRender(array $flags, $stdout, $stderr): int
    {
        $configPath = $this->resolveConfigPath($flags['config'] ?? null);
        if ($configPath === null) {
            fwrite($stderr, "styleguide.yaml not found. Use --config=<path>.\n");
            return 2;
        }

        try {
            $data = (array) Yaml::parseFile($configPath);
        } catch (\Throwable $e) {
            fwrite($stderr, sprintf("%s is not valid YAML: %s\n", $configPath, $e->getMessage()));
            return 2;
        }

        $bootstrap = is_array($data['bootstrap'] ?? null) ? $data['bootstrap'] : [];
        $project = is_array($data['project'] ?? null) ? $data['project'] : [];
        $iframe = is_array($data['iframe'] ?? null) ? $data['iframe'] : [];

        // A CLI render has no request to take a locale from, so it renders one
        // language: the flag, else the configured default. The drop-in serving
        // the file cannot know a visitor's language either — one file, one
        // language, by design.
        $locale = $flags['locale'] ?? $bootstrap['default_locale'] ?? $project['locale'] ?? 'en';
        if (!is_string($locale) || $locale === '') {
            fwrite($stderr, "--locale must be a locale code, e.g. cs_CZ.\n");
            return 2;
        }

        $baseDir = dirname($configPath);
        $staticPath = isset($bootstrap['static_path']) && is_string($bootstrap['static_path'])
            ? $this->resolvePath((string) $bootstrap['static_path'], $baseDir)
            : $baseDir;

        $cssSource = $flags['css'] ?? Renderer::normaliseStylesheets($iframe['css'] ?? [])[0] ?? null;
        if (!is_string($cssSource) || $cssSource === '') {
            fwrite($stderr, "No stylesheet to inline — set iframe.css in styleguide.yaml or pass --css=<path>.\n");
            return 2;
        }
        $cssFile = $this->resolvePath(ltrim($cssSource, '/'), $staticPath);
        if (!isset($flags['check']) && !is_file($cssFile)) {
            fwrite($stderr, sprintf("Stylesheet not found at %s — build the CSS first.\n", $cssFile));
            return 2;
        }

        // The outage document is written into ONE templates folder. A list of
        // roots has no single answer, so it is refused: falling back to
        // `<config dir>/templates` would write the file into a folder nobody named.
        if (is_array($bootstrap['templates_path'] ?? null)) {
            fwrite($stderr, "maintenance:render needs a single bootstrap.templates_path string, not a list of roots.\n");
            return 2;
        }
        $outTemplates = isset($bootstrap['templates_path']) && is_string($bootstrap['templates_path'])
            ? $this->resolvePath((string) $bootstrap['templates_path'], $baseDir)
            : $baseDir . '/templates';
        $out = $flags['out'] ?? $outTemplates . '/' . MaintenanceRenderer::OUTPUT_RELATIVE;
        if (!is_string($out) || $out === '') {
            fwrite($stderr, "--out must be a file path.\n");
            return 2;
        }

        $templatesPath = isset($bootstrap['templates_path']) && is_string($bootstrap['templates_path'])
            ? $this->resolvePath((string) $bootstrap['templates_path'], $baseDir)
            : $baseDir . '/templates';

        try {
            $styleguide = Styleguide::fromYaml($configPath, ['default_locale' => $locale]);
            $renderer = new MaintenanceRenderer($styleguide, $templatesPath);

            if (isset($flags['check'])) {
                return $this->checkOutage($renderer, $out, $locale, $stdout, $stderr);
            }

            $html = $renderer->render((string) file_get_contents($cssFile), substr($locale, 0, 2) ?: 'en', $locale);
        } catch (\Throwable $e) {
            // A failed offline render is a build error, not a broken page:
            // report it and write nothing, so a stale but working file on disk
            // survives rather than being replaced by an error document.
            fwrite($stderr, sprintf("Render failed: %s\n", $e->getMessage()));
            return 1;
        }

        // The default target sits in component/maintenance/, a directory the
        // project has no reason to own yet — only page/maintenance/ carries a
        // template it writes itself. Creating it is what makes the default path
        // work on a project that never rendered the screen before. The test
        // scaffold used to create it by hand, which hid the gap.
        $outDir = dirname($out);
        if (!is_dir($outDir) && !@mkdir($outDir, 0755, true) && !is_dir($outDir)) {
            fwrite($stderr, sprintf("Could not create %s.\n", $outDir));
            return 1;
        }

        // Write beside the target, then rename. A rename is atomic on the
        // same filesystem, so a full disk or a crash mid-write leaves the
        // previous artefact intact — the contract this command documents.
        // file_put_contents() straight onto $out would truncate it first and
        // could then report a short write as success.
        //
        // Mode x creates a new file or fails, so a link that waits under the
        // name is not written through, and a random name is not shared by two
        // renders. From there on only the handle counts, never the path: whoever
        // can write to the folder could swap the file for a link, and a chmod()
        // would open what that points to. So no tempnam(), which needs one.
        $temp = $outDir . '/.' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = @fopen($temp, 'xb');
        $written = $handle === false ? false : @fwrite($handle, $html);
        if ($handle === false || !fclose($handle) || $written !== strlen($html)) {
            if ($handle !== false) {
                @unlink($temp);
            }
            fwrite($stderr, sprintf("Could not write %s.\n", $out));
            return 1;
        }
        if (!@rename($temp, $out)) {
            @unlink($temp);
            fwrite($stderr, sprintf("Could not replace %s.\n", $out));
            return 1;
        }

        fwrite($stdout, sprintf(
            "%s written — %s, %d kB, shell %s.\n",
            $out,
            $locale,
            (int) round(strlen($html) / 1024),
            $renderer->template(),
        ));
        return 0;
    }

    /**
     * `--check`: is the committed screen still current?
     *
     * Compares the fingerprint written into the file against the fingerprint
     * of the inputs as they stand now. Cheap on purpose — it reads a handful
     * of templates and one catalogue, so it can run in CI with no Node, no
     * built stylesheet and no browser.
     *
     * @param resource $stdout
     * @param resource $stderr
     */
    private function checkOutage(
        MaintenanceRenderer $renderer,
        string $out,
        string $locale,
        $stdout,
        $stderr,
    ): int {
        if (!is_file($out)) {
            fwrite($stderr, sprintf("%s does not exist — run `maintenance:render`.\n", $out));
            return 1;
        }

        $found = MaintenanceRenderer::fingerprintOf((string) file_get_contents($out));

        if (null === $found) {
            // Rendered by a version that predates fingerprinting. Treat it as
            // stale rather than as passing: "cannot tell" and "fine" are
            // different answers, and only one of them is safe here.
            fwrite($stderr, sprintf("%s carries no fingerprint — re-render it once to start checking.\n", $out));
            return 1;
        }

        $expected = $renderer->fingerprint($locale);

        if ($found !== $expected) {
            fwrite($stderr, sprintf(
                "%s is stale: templates or translations changed since it was rendered.\n"
                . "  in the file: %s\n  expected:    %s\nRun `maintenance:render` and commit the result.\n",
                $out,
                $found,
                $expected,
            ));
            return 1;
        }

        fwrite($stdout, sprintf("%s is current (%s).\n", $out, $found));
        return 0;
    }

    /**
     * Writes the shipped front controller as `<dir>/index.php`.
     *
     * The directory defaults to the one holding the project's styleguide.yaml,
     * found the same way doctor finds it. An existing index.php that differs is
     * left alone without --force: it may be the project's own front
     * controller, or a subclassed kernel.
     *
     * @param array<string,string|bool> $flags
     * @param resource $stdout
     * @param resource $stderr
     */
    private function runFrontControllerInit(array $flags, $stdout, $stderr): int
    {
        // Explicit flags are authoritative: a mistyped --config must not fall
        // back to ./styleguide.yaml and write into a different directory.
        if (array_key_exists('dir', $flags)) {
            $dir = $flags['dir'];
            if (!is_string($dir) || $dir === '') {
                fwrite($stderr, "--dir needs a value: --dir=<static dir>.\n");
                return 2;
            }
        } elseif (array_key_exists('config', $flags)) {
            $config = $flags['config'];
            if (!is_string($config) || !is_file($config)) {
                fwrite($stderr, sprintf("--config: no such file: %s\n", is_string($config) ? $config : '(empty)'));
                return 2;
            }
            $dir = dirname($config);
        } else {
            $configPath = $this->resolveConfigPath(null);
            if ($configPath === null) {
                fwrite($stderr, "styleguide.yaml not found. Use --dir=<static dir> or --config=<path>.\n");
                return 2;
            }
            $dir = dirname($configPath);
        }

        // Joined without trimming the directory: rtrim() would turn `/` into
        // an empty string and `C:\` into the drive-relative `C:`.
        $join = static fn(string $name): string => $dir
            . (str_ends_with($dir, '/') || str_ends_with($dir, '\\') ? '' : '/') . $name;

        if (!is_dir($dir)) {
            fwrite($stderr, sprintf("Not a directory: %s\n", $dir));
            return 2;
        }
        if (!is_file($join('styleguide.yaml'))) {
            fwrite($stderr, sprintf(
                "No styleguide.yaml in %s. The front controller reads it from its own directory.\n",
                $dir,
            ));
            return 2;
        }

        $stub = FrontController::stubPath();
        $contents = @file_get_contents($stub);
        if ($contents === false) {
            fwrite($stderr, sprintf("Cannot read the shipped front controller at %s.\n", $stub));
            return 2;
        }

        $target = $join('index.php');
        if (is_link($target)) {
            // Writing through a link would change its target, maybe outside
            // this directory; a broken link is not even is_file().
            fwrite($stderr, sprintf("%s is a symlink. Nothing written; replace it by hand.\n", $target));
            return 1;
        }
        if (is_file($target)) {
            if (file_get_contents($target) === $contents) {
                fwrite($stdout, sprintf("%s is already the shipped front controller.\n", $target));
                return 0;
            }
            if (!isset($flags['force'])) {
                fwrite($stderr, sprintf(
                    "%s exists and differs from the shipped front controller. Nothing written.\n"
                    . "Compare it with %s, then rerun with --force to replace it.\n",
                    $target,
                    $stub,
                ));
                return 1;
            }
        }

        // Written beside the target and renamed over it, so an interrupted or
        // short write never leaves a truncated front controller behind.
        // As in maintenance:render: a new file under a random name, and no chmod()
        // on a path that somebody could swap. So the mode comes from the umask:
        // that of the old file, or one that a web server under another user reads.
        $temporary = $dir . '/.' . bin2hex(random_bytes(8)) . '.tmp';
        $mode = is_file($target) ? (int) fileperms($target) & 0o777 : 0o644;
        $umask = umask(0o777 & ~$mode);
        $handle = @fopen($temporary, 'xb');
        umask($umask);
        $written = $handle === false ? false : @fwrite($handle, $contents);
        if ($handle === false
            || !fclose($handle)
            || $written !== \strlen($contents)
            || !@rename($temporary, $target)) {
            if ($handle !== false) {
                @unlink($temporary);
            }
            fwrite($stderr, sprintf("Cannot write %s.\n", $target));
            return 2;
        }

        fwrite($stdout, sprintf("Wrote %s.\n", $target));
        if (!class_exists(\Symfony\Bundle\FrameworkBundle\FrameworkBundle::class)) {
            fwrite($stdout, "Next: composer require symfony/framework-bundle — the front controller needs it.\n");
        }

        return 0;
    }

    private function resolveConfigPath(string|bool|null $override): ?string
    {
        $cwd = getcwd();
        $candidates = [];
        if (is_string($override) && $override !== '') {
            $candidates[] = $override;
        }
        if ($cwd !== false) {
            $candidates[] = $cwd . '/styleguide.yaml';
            $candidates[] = $cwd . '/static/styleguide.yaml';
        }
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        return null;
    }

    private function resolvePath(string $path, string $baseDir): string
    {
        return str_starts_with($path, '/') ? $path : $baseDir . '/' . $path;
    }

    /**
     * Explicit `--ignore=<path>` first, then the conventional
     * `<templates>/.styleguide-lintignore.yaml`.
     *
     * The convention lives INSIDE the templates root because that is the only
     * path this command is guaranteed to know (`--templates` / the
     * `STYLEGUIDE_TEMPLATES` env var / `./templates`); anchoring it to a
     * "project root" would mean guessing where that is. The file travels with
     * the tree it describes, and the scanner only ever reads `*.twig`, so it is
     * inert to everything else.
     *
     * A path passed explicitly must exist — a typo'd `--ignore` silently
     * ignoring nothing is the failure mode this whole feature exists to avoid.
     * The conventional location is optional by design.
     *
     * @return list<LintIgnore>
     */
    private function resolveIgnores(string $templates, string|bool|null $override): array
    {
        if (is_string($override) && $override !== '') {
            if (!is_file($override)) {
                throw new \RuntimeException(sprintf('lint ignore file not found: %s', $override));
            }
            return LintIgnore::fromFile($override);
        }

        $conventional = rtrim($templates, '/') . '/.styleguide-lintignore.yaml';
        if (is_file($conventional)) {
            return LintIgnore::fromFile($conventional);
        }

        return [];
    }

    private function helpText(): string
    {
        return <<<TXT
        Usage: styleguide <command> [options]

        Commands:
          list                List all components (or pages/docs with --type=page|doc) as JSON.
          show <id>           Show full metadata for a single component, page, or doc.
          maintenance:render  Render the outage screen to one self-contained HTML file
                              (inlined CSS, no webfont, no script) for a CMS drop-in
                              to serve while the site is down.
          doctor              Report what this project's styleguide.yaml will do at
                              runtime: a configured path that does not exist, a stale
                              or unbuilt dist/, a catalogue moved off /styleguide, a
                              catalogue that cannot render. Non-zero exit for CI.
          front-controller:init
                              Write the shipped front controller (index.php) beside
                              styleguide.yaml. Serves the catalogue through
                              Bridge\\Symfony\\FrontController. Refuses to replace a
                              different index.php without --force.
          lint                Report metadata quality issues: unindexed templates, dead
                              `styleguide:` content, broken `usage:` refs, unknown `render:`
                              values, empty descriptions, and `component_*()` calls that get
                              null content when a fixture is rendered. Non-zero exit for CI.

        Options:
          --type=component|page|doc  Select the catalogue type (default: component;
                                     lint scans all three when omitted).
          --format=text|json     lint and doctor only — output format (default: text).
          --templates=<path>     Override the templates/ directory location.
                                 Default: \$STYLEGUIDE_TEMPLATES, then ./templates.
          --ignore=<path>        lint only — ignore file. Default:
                                 <templates>/.styleguide-lintignore.yaml when present.
          --no-render            lint only — do not render the fixtures. Skips the
                                 `null-content` rule, which boots styleguide.yaml and
                                 renders every fixture (about 12 ms each).
          --pretty               Indent JSON output (use for terminals).
          --sections             list only, components — add `section`, `section_entry`,
                                 `section_tier` and `section_hidden` to each item, from
                                 `components.sections` (`show` adds them without the flag).
          --dir=<path>           front-controller:init only — where to write index.php
                                 (default: the directory of styleguide.yaml).
          --force                front-controller:init only — replace a different index.php.
          --config=<path>        list, show, lint, maintenance:render, doctor and front-controller:init —
                                 styleguide.yaml
                                 location.
                                 Default: ./styleguide.yaml, then ./static/styleguide.yaml.
          --locale=<code>        maintenance:render only — catalogue to render
                                 (default: bootstrap.default_locale, then project.locale).
          --css=<path>           maintenance:render only — stylesheet to inline
                                 (default: iframe.css from styleguide.yaml).
          --out=<path>           maintenance:render only — output file (default:
                                 <templates_path>/component/maintenance/maintenance.html).
          --check                maintenance:render only — report whether the rendered
                                 file still matches the templates and translations it
                                 came from. Writes nothing. Non-zero when stale.
          -h, --help             Show this help.

        Examples:
          vendor/bin/styleguide list
          vendor/bin/styleguide list --type=page --pretty
          vendor/bin/styleguide show button
          vendor/bin/styleguide lint
          vendor/bin/styleguide lint --type=component --format=json
          vendor/bin/styleguide doctor
          vendor/bin/styleguide doctor --format=json --pretty
          vendor/bin/styleguide maintenance:render
          vendor/bin/styleguide front-controller:init
          vendor/bin/styleguide maintenance:render --locale=en_US --css=/dist/css/style.min.css

        TXT;
    }

    /**
     * @param array<int,string> $args
     * @return array{0:array<string,string|true>, 1:array<int,string>}
     */
    private function parseFlags(array $args): array
    {
        $flags = [];
        $positional = [];
        foreach ($args as $arg) {
            if ($arg === '-h') {
                $flags['help'] = true;
                continue;
            }
            if (str_starts_with($arg, '--')) {
                $body = substr($arg, 2);
                if (str_contains($body, '=')) {
                    [$name, $value] = explode('=', $body, 2);
                    $flags[$name] = $value;
                } else {
                    $flags[$body] = true;
                }
                continue;
            }
            $positional[] = $arg;
        }
        return [$flags, $positional];
    }

    private function resolveTemplatesPath(string|bool|null $override): ?string
    {
        $envValue = getenv('STYLEGUIDE_TEMPLATES');
        $cwd = getcwd();
        $candidates = [];
        if (is_string($override) && $override !== '') {
            $candidates[] = $override;
        }
        if ($envValue !== false && $envValue !== '') {
            $candidates[] = $envValue;
        }
        if ($cwd !== false) {
            $candidates[] = $cwd . '/templates';
            if (str_ends_with($cwd, '/templates')) {
                $candidates[] = $cwd;
            }
        }
        foreach ($candidates as $path) {
            if (is_dir($path)) {
                return $path;
            }
        }
        return null;
    }

    /**
     * @param array<int|string,mixed> $data
     * @param resource $stdout
     * @param resource $stderr
     */
    private function writeJson(array $data, bool $pretty, $stdout, $stderr): int
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }
        try {
            $encoded = json_encode($data, $flags);
        } catch (\JsonException $e) {
            fwrite($stderr, sprintf("Failed to encode JSON: %s\n", $e->getMessage()));
            return 1;
        }
        fwrite($stdout, $encoded . "\n");
        return 0;
    }
}
