<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests;

use Parisek\Styleguide\Cli\Command;
use Parisek\Styleguide\MaintenanceRenderer;
use Parisek\Styleguide\Styleguide;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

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
    #[TestWith(['@import "https://x.test/a.css";.a{color:red}', '.a{color:red}'])]
    #[TestWith(['@IMPORT url(/a.css) screen;.a{color:red}', '.a{color:red}'])]
    #[TestWith(['@\69mport "/a.css";.a{color:red}', '.a{color:red}'])]
    #[TestWith(['@import url("data:text/css,b{}");.a{color:red}', '.a{color:red}'])]
    #[TestWith(['.a{background:image-set("/a.png" 1x, "/b.png" 2x)}', '.a{background:none}'])]
    #[TestWith(['.a{background:-webkit-image-set(url(/a.png) 1x)}', '.a{background:none}'])]
    #[TestWith(['.a{--i:"/a.png";background:image-set(var(--i) 1x)}', '.a{--i:"/a.png";background:none}'])]
    #[TestWith(['.a{background:image-set(--f() 1x)}', '.a{background:none}'])]
    #[TestWith(['.a{background:image-set(linear-gradient(red,red) 1x, "/a.png" 2x)}', '.a{background:none}'])]
    #[TestWith(["b{background:url(\0data:x)}", 'b{background:none}'])]
    #[TestWith(['.a{background:u@import;rl(/a.png)}', '.a{background:u/**/rl(/a.png)}'])]
    #[TestWith(['@imp@import;ort "/a.css";', '@imp/**/ort "/a.css";'])]
    #[TestWith(['.a{background:u\72@import; l(/a.png)}', '.a{background:u\72/**/ l(/a.png)}'])]
    #[TestWith(['.a{background:u\72 @import;l(/a.png)}', '.a{background:u\72 /**/l(/a.png)}'])]
    #[TestWith(['.a{background:image-set(--x-gradient() 1x)}', '.a{background:none}'])]
    #[TestWith(["@imp\0ort '/a.css';", "@imp\u{FFFD}ort '/a.css';"])]
    #[TestWith(['a/@import;*{}b{color:red}', 'a//**/*{}b{color:red}'])]
    #[TestWith(['<!--url(a"){}.a{background:url(/a.png)}/*"*/', '<!--none{}.a{background:none}/*"*/'])]
    #[TestWith(['.a{background:image("/a.png")}', '.a{background:none}'])]
    #[TestWith(['.a{background:src("/a.png")}', '.a{background:none}'])]
    #[TestWith([".a{content:\"x\n}.b{background:url(/a.png)}", ".a{content:\"x\n}.b{background:none}"])]
    #[TestWith([".a{background:u\\72\r\nl(/a.png)}", '.a{background:none}'])]
    #[TestWith(['.a{@import "/a.css"}.b{color:red}', '.a{}.b{color:red}'])]
    #[TestWith(['.a{background:u\72l(/a.png)}', '.a{background:none}'])]
    #[TestWith(['.a{background:url(/a\).png)}', '.a{background:none}'])]
    #[TestWith(['.a{background:url("/a).png")}', '.a{background:none}'])]
    #[TestWith(['.a{background:url(/a.png)no-repeat}', '.a{background:none no-repeat}'])]
    #[TestWith(['.a{background:url(/a.png', '.a{background:none'])]
    #[TestWith(["/* don't */.a{background:url(/a.png)}", "/* don't */.a{background:none}"])]
    #[TestWith(['@font-face{/*}*/src:url(/a.woff2)}.a{color:red}', '.a{color:red}'])]
    #[TestWith(['@font-face{src:url(/a.woff2)', ''])]
    public function every_form_of_an_external_address_goes(string $css, string $expected): void
    {
        self::assertSame($expected, MaintenanceRenderer::selfContain($css));
    }

    #[Test]
    #[TestWith(['.a{background:url(DATA:image/png;base64,AA==)}'])]
    #[TestWith(['.a{background:url( "data:image/svg+xml,<svg xmlns=\'http://www.w3.org/2000/svg\'/>" )}'])]
    #[TestWith(['.a{background:image-set("data:image/png;base64,AA==" type("image/png") 1x)}'])]
    #[TestWith(['.a{background:image-set(linear-gradient(red,var(--c)) 1x, linear-gradient(red,red) calc(1x * 2))}'])]
    #[TestWith(['.a{content:"url(/a.png) @import"}/* url(/a.png) */'])]
    #[TestWith(['.url\(x\){color:red}.a{width:calc(1px + var(--x))}'])]
    #[TestWith(['@font-feature-values X{@styleset{a:1}}'])]
    public function css_without_an_external_address_stays_as_it_is(string $css): void
    {
        self::assertSame($css, MaintenanceRenderer::selfContain($css));
    }

    #[Test]
    public function the_stylesheet_cannot_close_its_element(): void
    {
        self::assertSame(
            '.a{content:"<\/style><b>"}/* <\/style> */',
            MaintenanceRenderer::selfContain('.a{content:"</STYLE><b>"}/* </style> */'),
        );
    }

    #[Test]
    #[TestWith(['image-set('])]
    #[TestWith(['image-set(linear-gradient('])]
    #[TestWith(['@import '])]
    #[TestWith(['url("a" '])]
    public function deep_nesting_takes_no_quadratic_time(string $open): void
    {
        $css = '.a{background:' . str_repeat($open, 20_000);
        $start = hrtime(true);

        MaintenanceRenderer::selfContain($css);

        self::assertLessThan(5, (hrtime(true) - $start) / 1e9);
    }

    #[Test]
    public function an_address_inside_an_address_ends_with_its_own_bracket(): void
    {
        self::assertSame(
            '.a{background:none}.b{color:red}',
            MaintenanceRenderer::selfContain('.a{background:url("/x" url( "/y" f(url(/z))))}.b{color:red}'),
        );
    }

    #[Test]
    public function a_data_uri_of_megabytes_does_not_empty_the_stylesheet(): void
    {
        $css = '.a{background:url("data:image/png;base64,' . str_repeat('QUJD', 1_000_000) . '")}.b{color:red}';

        self::assertTrue($css === MaintenanceRenderer::selfContain($css));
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
    public function a_link_beside_the_target_is_not_written_through(): void
    {
        $out = $this->tempDir . '/templates/' . MaintenanceRenderer::OUTPUT_RELATIVE;
        mkdir(dirname($out), 0777, true);
        file_put_contents($this->tempDir . '/victim', 'untouched');
        symlink($this->tempDir . '/victim', $out . '.' . getmypid() . '.tmp');

        [$exit] = $this->runCli(['maintenance:render', '--config=' . $this->tempDir . '/styleguide.yaml']);

        self::assertSame(0, $exit);
        self::assertSame('untouched', file_get_contents($this->tempDir . '/victim'));
        self::assertFalse(is_link($out));
        // The web server usually runs as another user.
        self::assertSame(0666 & ~umask(), fileperms($out) & 0777);
        self::assertSame(['.', '..', 'maintenance.html', 'maintenance.html.' . getmypid() . '.tmp'], scandir(dirname($out)));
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

        $lint = ['lint', '--no-render', '--templates=' . $this->tempDir . '/templates'];
        $before = $this->runCli($lint);
        file_put_contents($this->tempDir . '/templates/maintenance-title.twig', "Back soon\n");
        self::assertSame($before, $this->runCli($lint));

        // The page folder is where lint does look: the comparison can fail.
        file_put_contents($this->tempDir . '/templates/page/maintenance/title.twig', "Back soon\n");
        self::assertNotSame($before, $this->runCli($lint));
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

    /**
     * Every file the screen is made of, in every place the configuration can
     * put it: an edit must change the fingerprint.
     *
     * @param array<string, string> $files
     */
    #[Test]
    #[DataProvider('editedInputs')]
    public function an_edit_of_any_input_is_a_change(string $bootstrap, array $files, string $edited): void
    {
        $config = $this->tempDir . '/styleguide.yaml';
        file_put_contents($config, str_replace("bootstrap:\n", "bootstrap:\n" . $bootstrap, (string) file_get_contents($config)));
        foreach ($files + [$edited => 'One'] as $file => $content) {
            if (!is_dir(dirname($this->tempDir . '/' . $file))) {
                mkdir(dirname($this->tempDir . '/' . $file), 0777, true);
            }
            file_put_contents($this->tempDir . '/' . $file, $content);
        }

        // Both ways to build the renderer: the command names the templates
        // folder, the documented PHP example does not.
        $fingerprints = fn(): array => [
            (new MaintenanceRenderer(Styleguide::fromYaml($config), $this->tempDir . '/templates'))->fingerprint('en_US'),
            (new MaintenanceRenderer(Styleguide::fromYaml($config)))->fingerprint(),
        ];
        [$command, $api] = $fingerprints();
        self::assertSame($command, $api);

        file_put_contents($this->tempDir . '/' . $edited, 'Two');
        [$commandAfter, $apiAfter] = $fingerprints();

        self::assertNotSame($command, $commandAfter);
        self::assertNotSame($api, $apiAfter);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function editedInputs(): iterable
    {
        $catalogue = "  translations_path: lang\n";
        yield 'page' => [$catalogue, ['lang/en_US.mo' => ''], 'templates/page/maintenance/maintenance.twig'];
        yield 'page in another folder' => [$catalogue . "  namespaces: { page: pages }\n", ['lang/en_US.mo' => ''], 'pages/maintenance/maintenance.twig'];
        yield 'component' => [$catalogue, ['lang/en_US.mo' => ''], 'templates/component/maintenance/maintenance.twig'];
        yield 'title' => [$catalogue, ['lang/en_US.mo' => ''], 'templates/maintenance-title.twig'];
        yield 'title in another folder' => [$catalogue . "  namespaces: { project: theme }\n", ['lang/en_US.mo' => ''], 'theme/maintenance-title.twig'];
        yield 'title beside a project shell' => [
            $catalogue,
            ['lang/en_US.mo' => '', 'templates/maintenance-document.twig' => "{% include 'maintenance-document.twig' %}"],
            'templates/maintenance-title.twig',
        ];
        yield 'project shell' => [$catalogue, ['lang/en_US.mo' => ''], 'templates/maintenance-document.twig'];
        yield 'configured catalogue' => [$catalogue, [], 'lang/en_US.mo'];
        yield 'component in another folder' => [$catalogue . "  namespaces: { component: parts }\n", ['lang/en_US.mo' => ''], 'parts/maintenance/maintenance.yaml'];
        yield 'usual component beside a configured one' => [
            $catalogue . "  namespaces: { component: parts }\n",
            ['lang/en_US.mo' => '', 'parts/maintenance/maintenance.twig' => 'Other'],
            'templates/component/maintenance/maintenance.twig',
        ];
        yield 'usual shell beside a configured one' => [
            $catalogue . "  namespaces: { project: theme }\n",
            ['lang/en_US.mo' => '', 'theme/maintenance-document.twig' => 'Other'],
            'templates/maintenance-document.twig',
        ];
        yield 'usual catalogue beside a configured one' => [$catalogue, ['lang/en_US.mo' => ''], 'translations/en_US.mo'];
        yield 'yml file' => [$catalogue, ['lang/en_US.mo' => ''], 'templates/component/maintenance/maintenance.yml'];
        yield 'usual title beside a configured one' => [
            $catalogue . "  namespaces: { project: theme }\n",
            ['lang/en_US.mo' => '', 'theme/maintenance-title.twig' => 'Other'],
            'templates/maintenance-title.twig',
        ];
        yield 'folder with brackets' => [$catalogue . "  namespaces: { page: 'pages[1]' }\n", ['lang/en_US.mo' => ''], 'pages[1]/maintenance/maintenance.twig'];
    }

    /**
     * @param array<string, string> $catalogues
     */
    private function rendererWithCatalogues(string $locale, array $catalogues, ?string $folder = 'lang'): MaintenanceRenderer
    {
        $config = $this->tempDir . '/catalogues.yaml';
        $set = "default_locale: $locale\n" . ($folder !== null ? "  translations_path: $folder\n" : '');
        file_put_contents($config, str_replace("default_locale: en_US\n", $set, (string) file_get_contents($this->tempDir . '/styleguide.yaml')));
        foreach ($catalogues as $file => $content) {
            if (!is_dir(dirname($this->tempDir . '/' . $file))) {
                mkdir(dirname($this->tempDir . '/' . $file));
            }
            file_put_contents($this->tempDir . '/' . $file, $content);
        }

        return new MaintenanceRenderer(Styleguide::fromYaml($config), $this->tempDir . '/templates');
    }

    #[Test]
    public function the_catalogue_is_the_one_of_the_named_locale(): void
    {
        $files = ['lang/en_US.mo' => 'en', 'lang/cs_CZ.mo' => 'cs'];
        $before = $this->rendererWithCatalogues('en_US', $files);
        [$english, $czech] = [$before->fingerprint('en_US'), $before->fingerprint('cs_CZ')];

        $after = $this->rendererWithCatalogues('en_US', ['lang/cs_CZ.mo' => 'cs, edited']);

        self::assertSame($english, $after->fingerprint('en_US'));
        self::assertNotSame($czech, $after->fingerprint('cs_CZ'));
        self::assertSame($after->fingerprint('cs_CZ'), $after->fingerprint('cs'));
    }

    /**
     * The render does not look in the conventional folder either.
     */
    #[Test]
    public function a_configured_folder_does_not_fall_back_to_the_conventional_one(): void
    {
        $before = $this->rendererWithCatalogues('cs_CZ', ['lang/cs_CZ.mo' => 'cs', 'translations/cs_CZ.mo' => 'cs'])->fingerprint('cs_CZ');
        unlink($this->tempDir . '/lang/cs_CZ.mo');

        self::assertNotSame($before, $this->rendererWithCatalogues('cs_CZ', [])->fingerprint('cs_CZ'));
    }

    #[Test]
    #[TestWith(['lang'])]
    #[TestWith([null])]
    public function an_empty_locale_is_the_default_one(?string $folder): void
    {
        $renderer = $this->rendererWithCatalogues('cs_CZ', ['translations/cs_CZ.mo' => 'cs', 'lang/cs_CZ.mo' => 'other'], $folder);

        self::assertSame($renderer->fingerprint('cs_CZ'), $renderer->fingerprint());
        // The documented PHP example names no templates folder; the command checks its file.
        self::assertSame($renderer->fingerprint(), (new MaintenanceRenderer(Styleguide::fromYaml($this->tempDir . '/catalogues.yaml')))->fingerprint());
        self::assertNotSame($renderer->fingerprint('en_US'), $renderer->fingerprint());
    }

    #[Test]
    public function an_ambiguous_locale_does_not_stop_a_screen_that_translates_nothing(): void
    {
        file_put_contents($this->tempDir . '/templates/maintenance-document.twig', "<title>Own shell</title>\n");
        $renderer = $this->rendererWithCatalogues('pt', ['lang/pt_BR.mo' => 'br', 'lang/pt_PT.mo' => 'pt']);

        self::assertStringContainsString('<title>Own shell</title>', $renderer->render('', 'pt', 'pt'));
    }

    /**
     * Asking for the fingerprint must not change what a later render finds.
     */
    #[Test]
    public function a_fingerprint_does_not_hide_a_file_that_is_added_before_the_render(): void
    {
        $config = $this->tempDir . '/styleguide.yaml';
        $renderer = new MaintenanceRenderer(Styleguide::fromYaml($config));
        $before = $renderer->fingerprint();
        file_put_contents($this->tempDir . '/templates/maintenance-title.twig', 'Back soon');
        file_put_contents($this->tempDir . '/templates/maintenance-document.twig', "Own shell {% include 'maintenance-document.twig' %}");

        self::assertNotSame($before, $renderer->fingerprint());
        $html = $renderer->render('', 'en');

        self::assertStringContainsString('Own shell', $html);
        self::assertStringContainsString('<title>Back soon</title>', $html);
        self::assertSame((new MaintenanceRenderer(Styleguide::fromYaml($config)))->fingerprint(), MaintenanceRenderer::fingerprintOf($html));
    }

    /**
     * The render fails without the folder, so a copy in the conventional place
     * must not make the committed screen read as current.
     */
    /**
     * A page in the configured folder can include the usual file by path.
     */
    #[Test]
    public function a_usual_file_that_is_gone_is_a_change_beside_an_equal_configured_one(): void
    {
        $config = $this->tempDir . '/styleguide.yaml';
        file_put_contents($config, str_replace("bootstrap:\n", "bootstrap:\n  namespaces: { page: pages }\n", (string) file_get_contents($config)));
        mkdir($this->tempDir . '/pages/maintenance', 0777, true);
        foreach (['pages', 'templates/page'] as $folder) {
            file_put_contents($this->tempDir . "/$folder/maintenance/note.twig", 'same');
        }
        $fingerprint = static fn(): string => (new MaintenanceRenderer(Styleguide::fromYaml($config)))->fingerprint();
        $before = $fingerprint();
        unlink($this->tempDir . '/templates/page/maintenance/note.twig');

        self::assertNotSame($before, $fingerprint());
    }

    #[Test]
    #[TestWith(['page'])]
    #[TestWith(['component'])]
    public function a_configured_template_folder_that_is_gone_is_a_change(string $namespace): void
    {
        $config = $this->tempDir . '/styleguide.yaml';
        file_put_contents($config, str_replace("bootstrap:\n", "bootstrap:\n  namespaces: { $namespace: pages }\n", (string) file_get_contents($config)));
        foreach ([$this->tempDir . '/pages/maintenance', $this->tempDir . "/templates/$namespace/maintenance"] as $folder) {
            if (!is_dir($folder)) {
                mkdir($folder, 0777, true);
            }
            file_put_contents($folder . '/maintenance.twig', 'same');
        }
        $renderer = fn(): MaintenanceRenderer => new MaintenanceRenderer(Styleguide::fromYaml($config), $this->tempDir . '/templates');
        $before = $renderer()->fingerprint();
        rename($this->tempDir . '/pages', $this->tempDir . '/gone');

        self::assertNotSame($before, $renderer()->fingerprint());
    }

    /**
     * @param array<string, string> $edit
     */
    #[Test]
    #[TestWith([['@project/maintenance-title.twig' => 'Two']])]
    #[TestWith([['@page/maintenance/maintenance.twig' => 'Two']])]
    public function a_host_loader_without_folders_is_covered(array $edit): void
    {
        $fingerprint = fn(array $edit): string => (new MaintenanceRenderer(new Styleguide([
            'twig' => new Environment(new ArrayLoader($edit + ['@project/maintenance-title.twig' => 'One', '@page/maintenance/maintenance.twig' => 'One'])),
            'templates_path' => $this->tempDir . '/templates',
            'static_path' => $this->tempDir,
            'config_yaml' => $this->tempDir . '/styleguide.yaml',
        ]), $this->tempDir . '/templates'))->fingerprint();
        $before = $fingerprint([]);

        self::assertNotSame($before, $fingerprint($edit));

        // The files that such a loader most likely reads.
        file_put_contents($this->tempDir . '/templates/page/maintenance/partial.twig', 'edited');
        self::assertNotSame($before, $fingerprint([]));
    }

    /**
     * A chain asks its loaders in order, so its first page wins; the partial
     * beside the second one counts too.
     */
    #[Test]
    public function a_host_chain_of_loaders_is_covered(): void
    {
        $fingerprint = function (string $page): string {
            $folders = new FilesystemLoader();
            $folders->addPath($this->tempDir . '/theme', 'page');
            $chain = new ChainLoader([new ArrayLoader(['@page/maintenance/maintenance.twig' => $page]), $folders]);

            return (new MaintenanceRenderer(new Styleguide([
                'twig' => new Environment($chain),
                'templates_path' => $this->tempDir . '/templates',
                'static_path' => $this->tempDir,
                'config_yaml' => $this->tempDir . '/styleguide.yaml',
            ])))->fingerprint();
        };
        mkdir($this->tempDir . '/theme/maintenance', 0777, true);
        file_put_contents($this->tempDir . '/theme/maintenance/maintenance.twig', 'hidden');
        $before = $fingerprint('One');

        self::assertNotSame($before, $fingerprint('Two'));
        file_put_contents($this->tempDir . '/theme/maintenance/maintenance.twig', 'hidden, edited');
        self::assertSame($before, $fingerprint('One'));
        file_put_contents($this->tempDir . '/theme/maintenance/partial.twig', 'new');
        self::assertNotSame($before, $fingerprint('One'));
    }

    /**
     * Twig counts the folder from the root of the loader and does not tell that
     * root, so only the templates folder leads to the file.
     */
    #[Test]
    #[TestWith(['maintenance-title.twig'])]
    #[TestWith(['maintenance-document.twig'])]
    public function a_usual_file_is_covered_when_the_host_names_its_folder_relatively(string $file): void
    {
        $loader = new FilesystemLoader([], $this->tempDir);
        $loader->addPath('templates', 'project');
        $renderer = new MaintenanceRenderer(new Styleguide([
            'twig' => new Environment($loader),
            'templates_path' => $this->tempDir . '/templates',
            'static_path' => $this->tempDir,
            'config_yaml' => $this->tempDir . '/styleguide.yaml',
        ]));
        file_put_contents($this->tempDir . '/templates/' . $file, 'One');
        $before = $renderer->fingerprint();
        file_put_contents($this->tempDir . '/templates/' . $file, 'Two');

        self::assertNotSame($before, $renderer->fingerprint());
    }

    #[Test]
    public function every_folder_of_a_list_is_covered(): void
    {
        $config = $this->tempDir . '/styleguide.yaml';
        file_put_contents($config, preg_replace('/^  templates_path: .*$/m', '  templates_path: [brand, templates]', (string) file_get_contents($config)));
        mkdir($this->tempDir . '/brand/page/maintenance', 0777, true);
        $fingerprint = static fn(): string => (new MaintenanceRenderer(Styleguide::fromYaml($config)))->fingerprint();
        $before = $fingerprint();

        file_put_contents($this->tempDir . '/templates/page/maintenance/maintenance.twig', 'edited');
        self::assertNotSame($before, $base = $fingerprint());
        file_put_contents($this->tempDir . '/brand/page/maintenance/maintenance.twig', 'stronger');
        self::assertNotSame($base, $fingerprint());
    }

    #[Test]
    public function the_command_renders_and_checks_the_named_locale(): void
    {
        $this->rendererWithCatalogues('en_US', ['lang/cs_CZ.mo' => self::mo(['' => "Content-Type: text/plain; charset=UTF-8\n", 'The site is briefly unavailable' => 'Mimo provoz'])]);
        $argv = ['maintenance:render', '--config=' . $this->tempDir . '/catalogues.yaml', '--locale=cs_CZ'];

        self::assertSame(0, $this->runCli($argv)[0]);
        self::assertStringContainsString('<title>Mimo provoz</title>', (string) file_get_contents($this->tempDir . '/templates/' . MaintenanceRenderer::OUTPUT_RELATIVE));
        self::assertSame(0, $this->runCli([...$argv, '--check'])[0]);

        file_put_contents($this->tempDir . '/lang/cs_CZ.mo', 'edited');
        self::assertSame(1, $this->runCli([...$argv, '--check'])[0]);
    }

    /**
     * The value itself: a screen that a project committed must not read as
     * stale because the package builds the same fingerprint another way. A new
     * `RENDERER_VERSION` changes it on purpose.
     */
    #[Test]
    public function the_fingerprint_of_an_unchanged_project_shell_stays(): void
    {
        file_put_contents($this->tempDir . '/templates/maintenance-document.twig', "<title>Own shell</title>\n");
        $renderer = new MaintenanceRenderer(Styleguide::fromYaml($this->tempDir . '/styleguide.yaml'), $this->tempDir . '/templates');

        self::assertSame('f62f6a01897d80d8e3308a3708f9a61b', $renderer->fingerprint('en_US'));
    }

    /**
     * The same for the packaged shell, whose hash changes with the package.
     */
    #[Test]
    public function the_fingerprint_of_a_usual_project_is_made_of_its_files(): void
    {
        $page = $this->tempDir . '/templates/page/maintenance/maintenance.twig';
        $expected = implode("\n", [
            'renderer:' . MaintenanceRenderer::RENDERER_VERSION,
            'catalogue:absent',
            'page/maintenance/maintenance.twig:' . hash_file('sha256', $page),
            'shell:' . hash_file('sha256', __DIR__ . '/../templates/' . MaintenanceRenderer::PACKAGE_TEMPLATE),
        ]);
        $renderer = new MaintenanceRenderer(Styleguide::fromYaml($this->tempDir . '/styleguide.yaml'), $this->tempDir . '/templates');

        self::assertSame(substr(hash('sha256', $expected), 0, 32), $renderer->fingerprint('en_US'));
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith(["{# empty #}\n"])]
    public function the_default_title_is_translated_without_a_context(?string $file): void
    {
        $config = $this->tempDir . '/styleguide.yaml';
        file_put_contents($config, str_replace("default_locale: en_US\n", "default_locale: cs_CZ\n  translations_path: lang\n", (string) file_get_contents($config)));
        mkdir($this->tempDir . '/lang');
        file_put_contents($this->tempDir . '/lang/cs_CZ.mo', self::mo([
            '' => "Content-Type: text/plain; charset=UTF-8\n",
            'The site is briefly unavailable' => 'Web je mimo provoz',
        ]));
        if ($file !== null) {
            file_put_contents($this->tempDir . '/templates/maintenance-title.twig', $file);
        }

        $html = (new MaintenanceRenderer(Styleguide::fromYaml($config)))->render('', 'cs');

        self::assertStringContainsString('<title>Web je mimo provoz</title>', $html);
    }

    /**
     * A little-endian `.mo` file.
     *
     * @param array<string, string> $entries sorted by msgid, as gettext writes them
     */
    private static function mo(array $entries): string
    {
        $count = count($entries);
        $strings = [...array_map(strval(...), array_keys($entries)), ...array_values($entries)];
        $offset = 28 + 16 * $count;
        $table = $data = '';
        foreach ($strings as $string) {
            $table .= pack('VV', strlen($string), $offset + strlen($data));
            $data .= $string . "\0";
        }

        return pack('V7', 0x950412de, 0, $count, 28, 28 + 8 * $count, 0, 0) . $table . $data;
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
