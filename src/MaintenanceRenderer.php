<?php

declare(strict_types=1);

namespace Parisek\Styleguide;

/**
 * Renders the outage screen into one self-contained HTML document.
 *
 * A CMS shows a fallback screen exactly when it cannot render one. WordPress
 * reads `.maintenance` in `wp_maintenance()` before plugins and theme load,
 * and reaches `wp-content/db-error.php` with no database at all; Drupal has
 * its own equivalents. In every such state the theme, the template engine and
 * the translation catalogue are unavailable, so the screen has to exist as a
 * finished file before the outage starts.
 *
 * That constraint is what shapes this class:
 *
 * - the stylesheet is inlined, because a `<link>` would resolve through a web
 *   server that may be the thing that is down;
 * - `@font-face` rules are stripped, because a request guaranteed to fail
 *   delays the first paint of the one screen that must appear at once;
 * - the caller writes the result to disk once and commits it.
 *
 * The project supplies the screen (`page/maintenance/maintenance.twig`) and,
 * optionally, the document around it. Everything mechanical lives here.
 */
final class MaintenanceRenderer
{
    /**
     * Where the rendered file lands, relative to `templates_path`.
     *
     * Next to the component it renders, not in a build directory: the
     * artefact is committed and reviewed like any other file of that
     * component, and whoever edits the template sees the stale output in the
     * same listing.
     */
    public const OUTPUT_RELATIVE = 'component/maintenance/maintenance.html';

    /**
     * The screen itself, supplied by the project.
     *
     * Checked before rendering, because a missing page does not throw:
     * `page_*()` logs and substitutes an alert block, which would produce a
     * file that looks rendered and shows an error banner during the one
     * outage it exists for.
     */
    public const PAGE_TEMPLATE = '@page/maintenance/maintenance.twig';

    /**
     * Document shell shipped with this package. Renders `page_maintenance()`
     * inside a minimal HTML document and neutralises the brand webfont.
     */
    public const PACKAGE_TEMPLATE = 'maintenance-document.twig';

    /**
     * Project override. A file at `<templates_path>/maintenance-document.twig`
     * wins over the packaged shell — the escape hatch for a project whose
     * outage screen needs markup the default cannot express.
     */
    public const PROJECT_TEMPLATE = '@project/maintenance-document.twig';

    /**
     * Optional project template with the text of the tab title.
     */
    private const TITLE_TEMPLATE = '@project/maintenance-title.twig';

    /**
     * Bumped when a change to this class alters the rendered output.
     *
     * The fingerprint below is built from the project's own files; a package
     * upgrade that changes the shell or the CSS handling would otherwise leave
     * every committed screen looking current while rendering differently. That
     * exact miss happened once (1.13.0 moved the shell's layout inline), which
     * is why the version is part of the input rather than an afterthought.
     */
    public const RENDERER_VERSION = 2;

    /**
     * How the fingerprint is written into the rendered file, and found again.
     */
    public const FINGERPRINT_MARKER = '@screen-fingerprint';

    public function __construct(private Styleguide $styleguide, private string $templatesPath = '') {}

    /**
     * Fingerprint of everything that decides what the screen SAYS.
     *
     * Deliberately not a hash of the output: the output also carries the
     * project's compiled stylesheet, so a fingerprint over it would go stale
     * on every unrelated CSS change and turn a staleness check into a chore
     * every pull request has to pay. What it covers is the screen's content
     * and structure — the templates, the catalogue, the shell, this class's
     * own output version.
     *
     * The trade is explicit and worth stating where a reader will meet it: a
     * design-token change that alters the screen's colour or type does NOT
     * invalidate the fingerprint. Re-render after touching tokens.
     */
    public function fingerprint(string $locale = ''): string
    {
        $parts = [ 'renderer:' . self::RENDERER_VERSION ];
        // Only when on, so a screen committed without the key stays current.
        if ($this->styleguide->escapesOutput()) {
            $parts[] = 'autoescape:on';
        }

        foreach ($this->fingerprintInputs($locale) as $label => $hash) {
            $parts[] = $label . ':' . $hash;
        }

        return substr(hash('sha256', implode("\n", $parts)), 0, 32);
    }

    /**
     * Hashes the fingerprint is built from, keyed by a stable label.
     *
     * Everything is looked up where the render finds it, in the folders of the
     * loader and in the configured catalogue folder: a path built here a second
     * time misses a redirected namespace, and a changed screen would read as
     * current.
     *
     * Sorted by label, so the order can never depend on the filesystem's.
     *
     * @return array<string, string>
     */
    private function fingerprintInputs(string $locale): array
    {
        $root   = rtrim('' !== $this->templatesPath ? $this->templatesPath : $this->styleguide->firstTemplatesPath(), '/');
        $hashes = [];
        $read   = [];

        foreach (['component', 'page'] as $namespace) {
            // A host loader can serve a template without a folder.
            $main = $this->styleguide->templateSource('@' . $namespace . '/maintenance/maintenance.twig');
            if (null !== $main) {
                $hashes[$namespace . '/maintenance/maintenance.twig'] = hash('sha256', $main);
            }
            // Strongest folder first, as Twig searches them.
            foreach ($this->styleguide->templateDirectories($namespace) as $dir) {
                $read += self::folderFiles($dir, $namespace);
            }
        }
        foreach ($read as $label => $path) {
            $hashes[$label] ??= self::hashOf($path);
        }
        foreach ($this->styleguide->templateDirectories('project') as $dir) {
            $read += self::shellFiles($dir);
        }

        $hashes['shell'] = hash('sha256', $this->styleguide->templateSource(self::PROJECT_TEMPLATE)
            ?? (string) $this->styleguide->templateSource(self::PACKAGE_TEMPLATE));

        // Only when there is one, so a screen without it stays current. With a
        // project shell too: that shell may include the packaged one, and a
        // needless "stale" is safer than a wrong "current".
        $title = $this->styleguide->templateSource(self::TITLE_TEMPLATE);
        if (null !== $title) {
            $hashes['title'] = hash('sha256', $title);
        }

        // The conventional files count too when the render reads another file in
        // their place: a template can still include them by path. The label
        // differs, so they cannot stand in for a configured file that is gone.
        $conventional = self::folderFiles($root . '/component', 'component')
            + self::folderFiles($root . '/page', 'page')
            + self::shellFiles($root);
        foreach ($conventional as $label => $path) {
            $hash = self::hashOf($path);
            $same = isset($read[$label]) && realpath($read[$label]) === realpath($path);
            if (!$same || $hashes[$label] !== $hash) {
                $hashes['conventional/' . $label] = $hash;
            }
        }

        // Without a configured folder the host translates: the conventional
        // one is the best guess there is. Beside a configured one a host can
        // still read it, so it counts like the files above.
        $locale     = '' !== $locale ? $locale : $this->styleguide->defaultLocale();
        $usual      = $root . '/../translations/' . $locale . '.mo';
        $configured = $this->styleguide->catalogueFile($locale);
        $hashes['catalogue'] = self::hashOf($configured ?? $usual);
        if (null !== $configured && is_file($usual) && realpath($configured) !== realpath($usual)) {
            $hashes['conventional/catalogue'] = self::hashOf($usual);
        }

        ksort($hashes);

        return $hashes;
    }

    /**
     * @return array<string, string> label => path
     */
    private static function folderFiles(string $dir, string $namespace): array
    {
        // Not glob(): it would read brackets in a folder name as a pattern.
        $folder = $dir . '/maintenance';
        $files  = [];
        foreach (is_dir($folder) ? (scandir($folder) ?: []) : [] as $file) {
            // The rendered .html lives in one of these directories and is the
            // thing being checked — hashing it into its own fingerprint would
            // make every file agree with itself.
            if (preg_match('/^[^.].*\.(twig|yaml|yml)$/', $file) === 1) {
                $files[$namespace . '/maintenance/' . $file] = $folder . '/' . $file;
            }
        }

        return $files;
    }

    /**
     * @return array<string, string> label => path
     */
    private static function shellFiles(string $dir): array
    {
        return array_filter([
            'shell' => $dir . '/maintenance-document.twig',
            'title' => $dir . '/maintenance-title.twig',
        ], is_file(...));
    }

    private static function hashOf(string $path): string
    {
        return is_file($path) ? (string) hash_file('sha256', $path) : 'absent';
    }

    /**
     * Reads the fingerprint out of a rendered file, or null when absent.
     */
    public static function fingerprintOf(string $html): ?string
    {
        return preg_match('/' . preg_quote(self::FINGERPRINT_MARKER, '/') . ' ([0-9a-f]{32})/', $html, $m) === 1
            ? $m[1]
            : null;
    }

    /**
     * @param string $css Stylesheet source to inline, already read from disk.
     * @param string $langcode Two-letter code for the document's `lang` attribute.
     */
    public function render(string $css, string $langcode, string $locale = ''): string
    {
        if (!$this->styleguide->hasTemplate(self::PAGE_TEMPLATE)) {
            throw new \RuntimeException(sprintf(
                'The project has no %s — the outage screen has nothing to render.',
                self::PAGE_TEMPLATE,
            ));
        }

        $html = $this->styleguide->renderTemplate($this->template(), [
            'stylesheet' => self::selfContain($css),
            'langcode' => $langcode,
        ]);

        // Appended after </html> rather than inserted into the shell: a
        // comment before the doctype puts old browsers into quirks mode, and
        // a project overriding the shell must not have to remember to carry
        // the marker.
        return rtrim($html, "\n") . sprintf(
            "\n<!-- %s %s -->\n",
            self::FINGERPRINT_MARKER,
            $this->fingerprint($locale),
        );
    }

    /**
     * Which shell this render uses — the project's, when it has one.
     */
    public function template(): string
    {
        return $this->styleguide->hasTemplate(self::PROJECT_TEMPLATE)
            ? self::PROJECT_TEMPLATE
            : self::PACKAGE_TEMPLATE;
    }

    /**
     * Makes a stylesheet safe to inline into a page served during an outage.
     *
     * A page with no server behind it must issue no request at all, so what
     * {@see self::stripFontFaces()} and {@see self::stripExternalUrls()}
     * remove goes.
     *
     * The stylesheet lands in a `<style>` element, which ends at the first
     * `</style`, in a string or a comment as well. A backslash before the slash
     * is the same text to CSS and no end tag to HTML.
     */
    public static function selfContain(string $css): string
    {
        return str_ireplace('</style', '<\\/style', CssInliner::strip($css, ['font-face', 'import'], true));
    }

    /**
     * Removes every `@font-face` rule from a stylesheet.
     *
     * Each names a file the document cannot fetch, and a request guaranteed
     * to fail delays the first paint of the one screen that must appear at
     * once.
     */
    public static function stripFontFaces(string $css): string
    {
        return CssInliner::strip($css, ['font-face'], false);
    }

    /**
     * Removes every address outside the stylesheet.
     *
     * A `url()` becomes `none`, which is valid wherever an image is. An
     * `image-set()` with an external address becomes `none` as a whole: with
     * `none` inside, it is not valid. An `@import` goes in every form, since
     * even a `data:` stylesheet may load more. A `data:` URI is left alone: it
     * is the payload, not a request.
     */
    public static function stripExternalUrls(string $css): string
    {
        return CssInliner::strip($css, ['import'], true);
    }
}
