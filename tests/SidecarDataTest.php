<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests;

use Parisek\Styleguide\Placeholder;
use Parisek\Styleguide\Renderer;
use Parisek\Styleguide\SidecarData;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * A host that renders fixtures itself reads the same sidecar data as the
 * catalogue, through `SidecarData`, with no `Renderer` render active.
 *
 * The expected values are literal (or come from `Placeholder::generate()`),
 * not from the catalogue: the catalogue delegates to the class under test,
 * so a comparison with it could not fail.
 */
final class SidecarDataTest extends TestCase
{
    private const TEMPLATES_PATH = __DIR__ . '/fixtures/templates';

    private ?string $tmp = null;

    protected function tearDown(): void
    {
        if ($this->tmp !== null) {
            self::removeTree($this->tmp);
            $this->tmp = null;
        }
    }

    #[Test]
    public function an_explicit_reference_resolves_the_whole_file(): void
    {
        $data = (new SidecarData(self::TEMPLATES_PATH))
            ->resolve('component/data-demo', null, '/theme', '/site/');

        self::assertSame('Demo Title', $data['title']);
        self::assertSame(
            Placeholder::generate(['subject' => 'portrait', 'seed' => 42, 'aspect' => '16/9']),
            $data['image'],
        );
        self::assertSame('First', $data['items'][0]['label']);
        self::assertSame(
            Placeholder::generate(['subject' => 'product', 'seed' => 'item-2']),
            $data['items'][1]['icon'],
        );
        self::assertSame('/theme/dist/foo.png', $data['asset']['src']);
        self::assertSame('/site/contact', $data['link']['url']);
        self::assertSame(
            ['src' => 'https://cdn.example.com/x.png', 'url' => 'https://example.com/page'],
            $data['external'],
        );
    }

    #[Test]
    public function without_urls_src_and_url_stay_as_written(): void
    {
        $data = new SidecarData(self::TEMPLATES_PATH);

        foreach ([[null, null], ['', '']] as [$templateUrl, $homeUrl]) {
            $plain = $data->resolve('component/data-demo', null, $templateUrl, $homeUrl);
            self::assertSame('/dist/foo.png', $plain['asset']['src']);
            self::assertSame('/contact', $plain['link']['url']);
        }
    }

    #[Test]
    public function both_urls_accept_a_stringable(): void
    {
        $url = static fn(string $value): \Stringable => new class ($value) implements \Stringable {
            public function __construct(private string $value) {}

            public function __toString(): string
            {
                return $this->value;
            }
        };

        $data = (new SidecarData(self::TEMPLATES_PATH))
            ->resolve('component/data-demo', null, $url('/theme'), $url('/site'));

        self::assertSame('/theme/dist/foo.png', $data['asset']['src']);
        self::assertSame('/site/contact', $data['link']['url']);
    }

    #[Test]
    public function the_bare_and_the_named_form_resolve_against_the_entry(): void
    {
        $data = new SidecarData(self::TEMPLATES_PATH);

        self::assertSame('Demo Title', $data->resolve(null, 'component/data-demo')['title']);
        self::assertSame('Demo Title', $data->resolve('', 'component/data-demo')['title']);
        self::assertSame('Gallery Set', $data->resolve('gallery', 'component/data-demo')['title']);
        self::assertSame("Page's own data", $data->resolve(null, 'page/data-consumer')['title']);
    }

    #[Test]
    public function an_explicit_reference_does_not_read_the_entry(): void
    {
        $data = new SidecarData(self::TEMPLATES_PATH);

        self::assertSame('Gallery Set', $data->resolve('component/data-demo/gallery', 'not an entry')['title']);
    }

    #[Test]
    public function a_reference_that_needs_an_entry_fails_without_one(): void
    {
        $data = new SidecarData(self::TEMPLATES_PATH);

        foreach ([null, '', 'gallery'] as $ref) {
            try {
                $data->resolve($ref);
                self::fail('No exception for ' . var_export($ref, true));
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('resolves against the entry being rendered', $e->getMessage());
            }
        }
    }

    #[Test]
    public function a_malformed_entry_fails_when_the_reference_needs_it(): void
    {
        $data = new SidecarData(self::TEMPLATES_PATH);

        $entries = ['data-demo', 'theme/data-demo', 'component/..', 'component/.', 'component/', 'component/a\\b', 'component/data-demo/gallery'];
        foreach ($entries as $entry) {
            try {
                $data->resolve(null, $entry);
                self::fail('No exception for ' . $entry);
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('invalid entry', $e->getMessage());
            }
        }
    }

    #[Test]
    public function an_entry_takes_any_folder_name_the_catalogue_renders(): void
    {
        $root = $this->tempRoot();
        self::write($root . '/component/my_comp/styleguide.data.yaml', "title: Underscore\n");

        self::assertSame('Underscore', (new SidecarData($root))->resolve(null, 'component/my_comp')['title']);
    }

    #[Test]
    public function the_checks_of_the_catalogue_still_apply(): void
    {
        $data = new SidecarData(self::TEMPLATES_PATH);

        try {
            $data->resolve('default', 'component/data-demo');
            self::fail('No exception for the reserved name');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('reserved', $e->getMessage());
        }

        try {
            $data->resolve('component/Data-Demo');
            self::fail('No exception for an invalid slug');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('invalid slug', $e->getMessage());
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'sidecar file not found: component/data-demo/styleguide.data-nope.yaml '
            . '(available data sets in this directory: default, gallery)',
        );
        $data->resolve('component/data-demo/nope');
    }

    #[Test]
    public function with_several_roots_the_owner_of_the_entry_answers(): void
    {
        $root = $this->tempRoot();
        $project = $root . '/project';
        $kit = $root . '/kit';
        // The project owns `card` (marker `card.twig`); the kit's copy is never read.
        self::write($project . '/component/card/card.twig', '');
        self::write($project . '/component/card/styleguide.data.yaml', "title: Project card\n");
        self::write($kit . '/component/card/card.twig', '');
        self::write($kit . '/component/card/styleguide.data.yaml', "title: Kit card\n");
        self::write($kit . '/component/badge/badge.twig', '');
        self::write($kit . '/component/badge/styleguide.data.yaml', "title: Kit badge\n");
        self::write($project . '/page/home/styleguide.twig', '');
        self::write($project . '/page/home/styleguide.data.yaml', "title: Home\n");
        // A data file without an entry marker owns nothing.
        self::write($project . '/component/loose/styleguide.data.yaml', "title: Loose\n");

        $data = new SidecarData([$project, $kit]);

        self::assertSame('Project card', $data->resolve('component/card')['title']);
        self::assertSame('Kit badge', $data->resolve('component/badge', 'page/home')['title']);
        self::assertSame('Home', $data->resolve(null, 'page/home')['title']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('styleguide_data(): no template root holds an entry component/loose');
        $data->resolve('component/loose');
    }

    #[Test]
    public function a_list_needs_existing_roots_and_a_string_does_not(): void
    {
        $missing = sys_get_temp_dir() . '/styleguide-sidecar-missing-' . bin2hex(random_bytes(4));

        $legacy = new SidecarData($missing);
        try {
            $legacy->resolve('component/x');
            self::fail('No exception for a missing file');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString(
                'sidecar file not found: component/x/styleguide.data.yaml',
                $e->getMessage(),
            );
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not an existing directory');
        new SidecarData([$missing]);
    }

    #[Test]
    public function a_host_extension_in_an_initialised_environment_reads_each_page_at_call_time(): void
    {
        $twig = new Environment(new ArrayLoader([
            'page.twig' => "{{ styleguide_data().title }}|{{ styleguide_data('component/data-demo').link.url }}",
        ]));
        $twig->addExtension(new class (new SidecarData(self::TEMPLATES_PATH)) extends AbstractExtension {
            public function __construct(private SidecarData $data) {}

            public function getFunctions(): array
            {
                return [new TwigFunction(
                    'styleguide_data',
                    /** @param array<string, mixed> $context */
                    fn(array $context, ?string $ref = null): array => $this->data->resolve(
                        $ref,
                        $context['styleguide_entry'] ?? null,
                        $context['templateUrl'] ?? null,
                        $context['homeUrl'] ?? null,
                    ),
                    ['needs_context' => true],
                )];
            }
        });

        self::assertSame(
            'Demo Title|/site/contact',
            $twig->render('page.twig', ['styleguide_entry' => 'component/data-demo', 'homeUrl' => '/site']),
        );
        // The same, now initialised, environment serves the next page.
        self::assertSame(
            'Page&#039;s own data|/other/contact',
            $twig->render('page.twig', ['styleguide_entry' => 'page/data-consumer', 'homeUrl' => '/other']),
        );

        // Why the README registers an extension: a late addFunction() fails.
        $this->expectException(\LogicException::class);
        $twig->addFunction(new TwigFunction('late', static fn(): string => ''));
    }

    #[Test]
    public function the_catalogue_keeps_its_reading_of_the_render_context(): void
    {
        $templateUrl = new class implements \Stringable {
            public function __toString(): string
            {
                return '/theme';
            }
        };
        $homeUrl = new class implements \Stringable {
            public function __toString(): string
            {
                return '/site';
            }
        };
        $loader = new FilesystemLoader();
        $loader->addPath(self::TEMPLATES_PATH, 'project');
        $renderer = new Renderer(
            new Environment($loader),
            ['templateUrl' => $templateUrl, 'homeUrl' => $homeUrl],
            self::TEMPLATES_PATH,
        );
        $reflection = new \ReflectionClass($renderer);
        $reflection->getProperty('currentKind')->setValue($renderer, 'page');
        $reflection->getProperty('currentSlug')->setValue($renderer, 'data-consumer');

        self::assertSame("Page's own data", $renderer->resolveStyleguideData()['title']);
        $demo = $renderer->resolveStyleguideData('component/data-demo');
        // `templateUrl` is cast to a string; `homeUrl` counts only as a string.
        self::assertSame('/theme/dist/foo.png', $demo['asset']['src']);
        self::assertSame('/contact', $demo['link']['url']);
    }

    private function tempRoot(): string
    {
        $this->tmp = sys_get_temp_dir() . '/styleguide-sidecar-' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0o777, true);

        return $this->tmp;
    }

    private static function write(string $file, string $content): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o777, true);
        }
        file_put_contents($file, $content);
    }

    private static function removeTree(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
