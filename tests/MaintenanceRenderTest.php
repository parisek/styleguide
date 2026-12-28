<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests;

use Parisek\Styleguide\Cli\Command;
use Parisek\Styleguide\MaintenanceRenderer;
use Parisek\Styleguide\Styleguide;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Covers the offline outage render: `MaintenanceRenderer` and the
 * `maintenance:render` CLI command.
 *
 * The output is served by a CMS drop-in while the CMS is down, so the
 * assertions are about self-containment — an inlined stylesheet, no surviving
 * `@font-face`, and a file that is left untouched when the render fails.
 */
final class MaintenanceRenderTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/styleguide-maintenance-' . uniqid();
        $this->scaffold();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    /**
     * A minimal project: one page, one stylesheet, one config file.
     *
     * The output directory (`templates/component/maintenance/`) is deliberately
     * NOT created here. A project owns the page template and nothing else, so
     * creating it made every test render into a case the command never meets in
     * the wild — and hid that the command could not create it either.
     */
    private function scaffold(): void
    {
        mkdir($this->tempDir . '/templates/page/maintenance', 0777, true);
        mkdir($this->tempDir . '/dist/css', 0777, true);

        file_put_contents(
            $this->tempDir . '/templates/page/maintenance/maintenance.twig',
            "<p class=\"outage\">Closed for repairs</p>\n",
        );
        file_put_contents(
            $this->tempDir . '/dist/css/style.css',
            "@font-face{font-family:Poppins;src:url(/fonts/poppins.woff2)}.outage{color:red}\n",
        );
        file_put_contents($this->tempDir . '/styleguide.yaml', <<<YAML
        bootstrap:
          templates_path: templates
          static_path: .
          default_locale: en_US
        project:
          name: Test project
        iframe:
          css: /dist/css/style.css
        YAML);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    /**
     * @param array<int,string> $argv
     * @return array{0:int, 1:string, 2:string}
     */
    private function runCli(array $argv): array
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $exit = (new Command())->run($argv, $stdout, $stderr);

        rewind($stdout);
        rewind($stderr);
        return [$exit, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
    }

    #[Test]
    public function font_face_rules_are_stripped(): void
    {
        $css = '@font-face { font-family: X; src: url(/x.woff2) } .a{color:red}';

        self::assertSame(' .a{color:red}', MaintenanceRenderer::stripFontFaces($css));
    }

    #[Test]
    public function font_face_stripping_is_case_insensitive(): void
    {
        // A browser reads @FONT-FACE as the same at-rule. A case-sensitive
        // match let one through into a shipped artefact.
        $css = '@FONT-FACE{font-family:X;src:url(/x.woff2)}.a{color:red}';

        self::assertSame('.a{color:red}', MaintenanceRenderer::stripFontFaces($css));
    }

    #[Test]
    public function a_brace_inside_a_font_face_value_does_not_end_the_rule(): void
    {
        // Matching to the first closing brace cuts here and leaves the tail
        // of the rule behind as stray CSS.
        $css = '@font-face{src:url("data:font/woff2;base64,fake}fake")}.a{color:red}';

        self::assertSame('.a{color:red}', MaintenanceRenderer::stripFontFaces($css));
    }

    #[Test]
    public function the_name_inside_a_comment_is_not_an_at_rule(): void
    {
        // Searching the raw text matched here, and the scan for the rule body
        // then took the next opening brace it found — which belongs to .a, so
        // a valid rule was deleted and the comment left behind. The default
        // --css inlines the unminified stylesheet, comments and all.
        $css = '/* @font-face rules live below */.a{color:red}';

        self::assertSame($css, MaintenanceRenderer::stripFontFaces($css));
    }

    #[Test]
    public function the_name_inside_a_quoted_value_is_not_an_at_rule(): void
    {
        $css = '.a{content:"@font-face"}.b{color:red}';

        self::assertSame($css, MaintenanceRenderer::stripFontFaces($css));
    }

    #[Test]
    public function a_real_rule_after_a_decoy_comment_is_still_stripped(): void
    {
        $css = '/* @font-face */@font-face{src:url(/x.woff2)}.a{color:red}';

        self::assertSame('/* @font-face */.a{color:red}', MaintenanceRenderer::stripFontFaces($css));
    }

    #[Test]
    public function an_escaped_quote_in_a_selector_does_not_open_a_string(): void
    {
        // Tailwind compiles `content-[""]` into a selector whose quotes are
        // CSS identifier escapes, not delimiters. Reading one as a delimiter
        // opened a string that ran to the end of the file, so every later
        // @font-face went unseen: a real build shipped with the rule still in
        // it while every fixture here passed. Taken from that build.
        $css = '.before\\:content-\\[\\"\\"\\]{--tw-content:""}'
            . '@font-face{src:url(/x.woff2)}.a{color:red}';

        $out = MaintenanceRenderer::stripFontFaces($css);

        self::assertStringNotContainsString('@font-face', $out);
        self::assertStringContainsString('.a{color:red}', $out);
        self::assertStringContainsString('.before\\:content-\\[\\"\\"\\]', $out);
    }

    #[Test]
    public function an_escaped_brace_inside_a_font_face_value_does_not_end_it_early(): void
    {
        $css = '@font-face{font-family:"\\}";src:url(/x.woff2)}.a{color:red}';

        self::assertSame('.a{color:red}', MaintenanceRenderer::stripFontFaces($css));
    }

    #[Test]
    public function external_urls_become_none_and_data_uris_survive(): void
    {
        $css = '.spinner{background:url(../images/loading.gif)}'
            . '.tick{background:url("data:image/svg+xml,%3csvg/%3e")}';

        $out = MaintenanceRenderer::stripExternalUrls($css);

        self::assertSame(
            '.spinner{background:none}.tick{background:url("data:image/svg+xml,%3csvg/%3e")}',
            $out,
        );
    }

    #[Test]
    public function the_rendered_document_requests_nothing(): void
    {
        // The whole point of the file: served by a drop-in with no server
        // behind it, every request it issues is a request that fails.
        $styleguide = Styleguide::fromYaml($this->tempDir . '/styleguide.yaml');

        $html = (new MaintenanceRenderer($styleguide))->render(
            '@font-face{src:url(/f.woff2)}.a{background:url(/images/loading.gif)}',
            'en',
        );

        self::assertSame(0, preg_match('/url\((?!\s*["\']?data:)/i', $html));
    }

    #[Test]
    public function render_inlines_the_stylesheet_around_the_project_page(): void
    {
        $styleguide = Styleguide::fromYaml($this->tempDir . '/styleguide.yaml');

        $html = (new MaintenanceRenderer($styleguide))->render('.outage{color:red}', 'en');

        self::assertStringContainsString('<html lang="en">', $html);
        self::assertStringContainsString('Closed for repairs', $html);
        self::assertStringContainsString('.outage{color:red}', $html);
        // Self-containment: nothing to fetch while the site is down.
        self::assertStringNotContainsString('<link', $html);
        self::assertStringNotContainsString('<script', $html);
    }

    #[Test]
    public function a_project_template_wins_over_the_packaged_shell(): void
    {
        $styleguide = Styleguide::fromYaml($this->tempDir . '/styleguide.yaml');
        $renderer = new MaintenanceRenderer($styleguide);
        self::assertSame(MaintenanceRenderer::PACKAGE_TEMPLATE, $renderer->template());

        file_put_contents(
            $this->tempDir . '/templates/maintenance-document.twig',
            "<!doctype html><html><body>own shell</body></html>\n",
        );
        $ownShell = new MaintenanceRenderer(Styleguide::fromYaml($this->tempDir . '/styleguide.yaml'));

        self::assertSame(MaintenanceRenderer::PROJECT_TEMPLATE, $ownShell->template());
        self::assertStringContainsString('own shell', $ownShell->render('', 'en'));
    }

    #[Test]
    public function the_fingerprint_follows_the_escaping_mode(): void
    {
        $yaml = $this->tempDir . '/styleguide.yaml';
        $off = (new MaintenanceRenderer(Styleguide::fromYaml($yaml)))->fingerprint('en');
        file_put_contents($yaml, str_replace("bootstrap:\n", "bootstrap:\n  autoescape: true\n", (string) file_get_contents($yaml)));

        self::assertNotSame($off, (new MaintenanceRenderer(Styleguide::fromYaml($yaml)))->fingerprint('en'));
    }

    #[Test]
    public function cli_writes_the_file_and_reports_what_it_wrote(): void
    {
        $out = $this->tempDir . '/templates/' . MaintenanceRenderer::OUTPUT_RELATIVE;

        [$exit, $stdout, $stderr] = $this->runCli([
            'maintenance:render',
            '--config=' . $this->tempDir . '/styleguide.yaml',
        ]);

        self::assertSame(0, $exit, $stderr);
        self::assertFileExists($out);
        self::assertStringContainsString('Closed for repairs', (string) file_get_contents($out));
        // The stylesheet came from iframe.css — no flag named it.
        self::assertStringContainsString('.outage{color:red}', (string) file_get_contents($out));
        self::assertStringNotContainsString('@font-face', (string) file_get_contents($out));
        self::assertStringContainsString('en_US', $stdout);
    }

    #[Test]
    public function the_output_directory_is_created_when_it_does_not_exist(): void
    {
        $out = $this->tempDir . '/templates/' . MaintenanceRenderer::OUTPUT_RELATIVE;
        self::assertDirectoryDoesNotExist(dirname($out));

        [$exit, , $stderr] = $this->runCli([
            'maintenance:render',
            '--config=' . $this->tempDir . '/styleguide.yaml',
        ]);

        self::assertSame(0, $exit, $stderr);
        self::assertFileExists($out);
    }

    #[Test]
    public function a_missing_stylesheet_leaves_an_earlier_file_alone(): void
    {
        // This case needs an earlier artefact, so it creates the directory the
        // scaffold no longer does — an explicit precondition of this test, not
        // a shape every render starts from.
        $out = $this->tempDir . '/templates/' . MaintenanceRenderer::OUTPUT_RELATIVE;
        mkdir(dirname($out), 0777, true);
        file_put_contents($out, 'previous render');
        unlink($this->tempDir . '/dist/css/style.css');

        [$exit, , $stderr] = $this->runCli([
            'maintenance:render',
            '--config=' . $this->tempDir . '/styleguide.yaml',
        ]);

        self::assertSame(2, $exit);
        self::assertStringContainsString('Stylesheet not found', $stderr);
        // A build error must not replace a working file with a broken one.
        self::assertSame('previous render', (string) file_get_contents($out));
    }

    #[Test]
    public function check_passes_on_a_freshly_rendered_file(): void
    {
        $this->runCli(['maintenance:render', '--config=' . $this->tempDir . '/styleguide.yaml']);

        [$exit, $stdout] = $this->runCli([
            'maintenance:render',
            '--config=' . $this->tempDir . '/styleguide.yaml',
            '--check',
        ]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('is current', $stdout);
    }

    #[Test]
    public function check_fails_after_the_page_changes(): void
    {
        $this->runCli(['maintenance:render', '--config=' . $this->tempDir . '/styleguide.yaml']);
        file_put_contents(
            $this->tempDir . '/templates/page/maintenance/maintenance.twig',
            "<p class=\"outage\">Back at six</p>\n",
        );

        [$exit, , $stderr] = $this->runCli([
            'maintenance:render',
            '--config=' . $this->tempDir . '/styleguide.yaml',
            '--check',
        ]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('is stale', $stderr);
    }

    #[Test]
    public function check_ignores_the_stylesheet(): void
    {
        // The screen inlines the project's compiled CSS, so fingerprinting the
        // output would go stale on every unrelated style change and make the
        // check a chore every pull request pays. Content decides staleness;
        // presentation does not.
        $this->runCli(['maintenance:render', '--config=' . $this->tempDir . '/styleguide.yaml']);
        file_put_contents($this->tempDir . '/dist/css/style.css', '.outage{color:blue}');

        [$exit] = $this->runCli([
            'maintenance:render',
            '--config=' . $this->tempDir . '/styleguide.yaml',
            '--check',
        ]);

        self::assertSame(0, $exit);
    }

    #[Test]
    public function check_needs_no_built_stylesheet(): void
    {
        // So it can run in CI with no Node and no build step.
        $this->runCli(['maintenance:render', '--config=' . $this->tempDir . '/styleguide.yaml']);
        unlink($this->tempDir . '/dist/css/style.css');

        [$exit] = $this->runCli([
            'maintenance:render',
            '--config=' . $this->tempDir . '/styleguide.yaml',
            '--check',
        ]);

        self::assertSame(0, $exit);
    }

    #[Test]
    public function check_treats_an_unfingerprinted_file_as_stale(): void
    {
        // "Cannot tell" and "fine" are different answers, and only one of them
        // is safe for a file nobody looks at until an outage.
        $out = $this->tempDir . '/templates/' . MaintenanceRenderer::OUTPUT_RELATIVE;
        mkdir(dirname($out), 0777, true);
        file_put_contents($out, '<!doctype html><html><body>rendered before fingerprints</body></html>');

        [$exit, , $stderr] = $this->runCli([
            'maintenance:render',
            '--config=' . $this->tempDir . '/styleguide.yaml',
            '--check',
        ]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('no fingerprint', $stderr);
    }

    #[Test]
    public function a_project_without_the_page_fails_without_writing(): void
    {
        unlink($this->tempDir . '/templates/page/maintenance/maintenance.twig');

        [$exit, , $stderr] = $this->runCli([
            'maintenance:render',
            '--config=' . $this->tempDir . '/styleguide.yaml',
        ]);

        self::assertSame(1, $exit);
        // Caught before rendering: page_*() would otherwise log the miss and
        // substitute an alert block, writing a file that shows an error banner.
        self::assertStringContainsString('has nothing to render', $stderr);
        self::assertFileDoesNotExist($this->tempDir . '/templates/' . MaintenanceRenderer::OUTPUT_RELATIVE);
    }

    #[Test]
    public function the_project_supplies_the_tab_title(): void
    {
        $title = $this->tempDir . '/templates/maintenance-title.twig';
        $output = $this->tempDir . '/templates/' . MaintenanceRenderer::OUTPUT_RELATIVE;
        $argv = ['maintenance:render', '--config=' . $this->tempDir . '/styleguide.yaml'];

        self::assertSame(0, $this->runCli($argv)[0]);
        self::assertStringContainsString('<title>The site is briefly unavailable</title>', (string) file_get_contents($output));

        // The new file makes the committed screen stale, like any other template of the screen.
        file_put_contents($title, "{# tab #}\n{{ __('Back soon') }}\n");
        self::assertSame(1, $this->runCli([...$argv, '--check'])[0]);

        self::assertSame(0, $this->runCli($argv)[0]);
        self::assertStringContainsString('<title>Back soon</title>', (string) file_get_contents($output));
        self::assertSame(0, $this->runCli([...$argv, '--check'])[0]);
    }

    /**
     * A project may own a `title.twig` partial of its page already, and the
     * catalogue's lint must stay quiet about the title file.
     */
    #[Test]
    public function the_title_file_does_not_collide_with_the_page_or_the_catalogue(): void
    {
        file_put_contents($this->tempDir . '/templates/page/maintenance/title.twig', "<h1>{{ heading }}</h1>\n");
        $renderer = new MaintenanceRenderer(Styleguide::fromYaml($this->tempDir . '/styleguide.yaml'));
        self::assertStringContainsString('<title>The site is briefly unavailable</title>', $renderer->render('', 'en'));
        unlink($this->tempDir . '/templates/page/maintenance/title.twig');

        $before = $this->runCli(['lint', $this->tempDir . '/templates']);
        file_put_contents($this->tempDir . '/templates/maintenance-title.twig', "Back soon\n");
        self::assertSame($before, $this->runCli(['lint', $this->tempDir . '/templates']));
    }

    /**
     * One case for each run: Twig keeps a compiled template for the process.
     */
    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['We <3 you, back soon'])]
    public function the_title_may_be_any_plain_text(string $title): void
    {
        file_put_contents($this->tempDir . '/templates/maintenance-title.twig', $title);

        $html = (new MaintenanceRenderer(Styleguide::fromYaml($this->tempDir . '/styleguide.yaml')))->render('', 'en');

        self::assertStringContainsString('<title>' . $title . '</title>', $html);
    }

    /**
     * The shell passes its context on to the page, so its own variable must not
     * reach a page that has a `title` too.
     */
    #[Test]
    #[TestWith([null])]
    #[TestWith(['Back soon'])]
    public function the_tab_title_stays_out_of_the_page(?string $tab): void
    {
        $config = $this->tempDir . '/styleguide.yaml';
        file_put_contents($config, str_replace("bootstrap:\n", "bootstrap:\n  twig_context: { title: Ours }\n", (string) file_get_contents($config)));
        file_put_contents($this->tempDir . '/templates/page/maintenance/maintenance.twig', "<h1>{{ title }}</h1>\n");
        if ($tab !== null) {
            file_put_contents($this->tempDir . '/templates/maintenance-title.twig', $tab);
        }

        $html = (new MaintenanceRenderer(Styleguide::fromYaml($config)))->render('', 'en');

        self::assertStringContainsString('<title>' . ($tab ?? 'The site is briefly unavailable') . '</title>', $html);
        self::assertStringContainsString('<h1>Ours</h1>', $html);
    }

    #[Test]
    public function an_edit_of_the_title_file_is_a_change_with_any_shell(): void
    {
        $templates = $this->tempDir . '/templates';
        $renderer = new MaintenanceRenderer(Styleguide::fromYaml($this->tempDir . '/styleguide.yaml'), $templates);
        $title = $templates . '/maintenance-title.twig';

        foreach ([null, "{% include 'maintenance-document.twig' %}"] as $shell) {
            if ($shell !== null) {
                file_put_contents($templates . '/maintenance-document.twig', $shell);
            }
            file_put_contents($title, 'One');
            $one = $renderer->fingerprint();
            file_put_contents($title, 'Two');
            self::assertNotSame($one, $renderer->fingerprint());
        }
    }

    #[Test]
    public function an_empty_title_file_keeps_the_default_title(): void
    {
        file_put_contents($this->tempDir . '/templates/maintenance-title.twig', "{# empty #}\n");

        $html = (new MaintenanceRenderer(Styleguide::fromYaml($this->tempDir . '/styleguide.yaml')))->render('', 'en');

        self::assertStringContainsString('<title>The site is briefly unavailable</title>', $html);
    }

    #[Test]
    public function the_title_is_escaped_once_when_the_project_escapes_its_output(): void
    {
        file_put_contents($this->tempDir . '/templates/maintenance-title.twig', "{% set text = 'Repairs & upgrades <soon>' %}{{ text }}\n");
        $config = $this->tempDir . '/styleguide.yaml';
        file_put_contents($config, str_replace("bootstrap:\n", "bootstrap:\n  autoescape: true\n", (string) file_get_contents($config)));

        $html = (new MaintenanceRenderer(Styleguide::fromYaml($config)))->render('', 'en');

        self::assertStringContainsString('<title>Repairs &amp; upgrades &lt;soon&gt;</title>', $html);
    }
}
