<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests;

use Parisek\Styleguide\Renderer;
use Parisek\Styleguide\SidecarData;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * A host that renders fixtures itself reads the same sidecar data as the
 * catalogue, through `SidecarData`, with no `Renderer` render active.
 */
final class SidecarDataTest extends TestCase
{
    private const TEMPLATES_PATH = __DIR__ . '/fixtures/templates';

    private const CONTEXT = ['templateUrl' => '/theme', 'homeUrl' => '/site/'];

    /**
     * What the catalogue's `styleguide_data($ref)` returns inside `$kind/$slug`.
     *
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private static function catalogue(?string $ref, string $kind, string $slug, array $context = self::CONTEXT): array
    {
        $loader = new FilesystemLoader();
        $loader->addPath(self::TEMPLATES_PATH, 'project');
        $renderer = new Renderer(new Environment($loader), $context, self::TEMPLATES_PATH);
        $reflection = new \ReflectionClass($renderer);
        $reflection->getProperty('currentKind')->setValue($renderer, $kind);
        $reflection->getProperty('currentSlug')->setValue($renderer, $slug);

        return $renderer->resolveStyleguideData($ref);
    }

    #[Test]
    public function an_explicit_reference_resolves_without_a_render_or_a_caller(): void
    {
        $data = new SidecarData(self::TEMPLATES_PATH);

        self::assertSame(
            self::catalogue('component/data-demo', 'page', 'data-consumer'),
            $data->resolve('component/data-demo', null, self::CONTEXT),
        );
        self::assertSame(
            self::catalogue('component/data-demo/gallery', 'page', 'data-consumer'),
            $data->resolve('component/data-demo/gallery', null, self::CONTEXT),
        );
    }

    #[Test]
    public function the_bare_and_the_named_form_resolve_against_the_caller(): void
    {
        $data = new SidecarData(self::TEMPLATES_PATH);

        self::assertSame(
            self::catalogue(null, 'component', 'data-demo'),
            $data->resolve(null, 'component/data-demo', self::CONTEXT),
        );
        self::assertSame(
            self::catalogue('gallery', 'component', 'data-demo'),
            $data->resolve('gallery', 'component/data-demo', self::CONTEXT),
        );
        self::assertSame(
            $data->resolve('component/data-demo', 'page/data-consumer', self::CONTEXT),
            $data->resolve('component/data-demo', null, self::CONTEXT),
        );
    }

    #[Test]
    public function src_and_url_rebase_onto_the_context_of_the_call(): void
    {
        $data = new SidecarData([self::TEMPLATES_PATH]);

        $rebased = $data->resolve('component/data-demo', null, self::CONTEXT);
        self::assertSame('/theme/dist/foo.png', $rebased['asset']['src']);
        self::assertSame('/site/contact', $rebased['link']['url']);
        self::assertSame('https://cdn.example.com/x.png', $rebased['external']['src']);

        $plain = $data->resolve('component/data-demo');
        self::assertSame('/dist/foo.png', $plain['asset']['src']);
        self::assertSame('/contact', $plain['link']['url']);
    }

    #[Test]
    public function a_reference_that_needs_a_caller_fails_without_one(): void
    {
        $data = new SidecarData(self::TEMPLATES_PATH);

        foreach ([null, '', 'gallery'] as $ref) {
            try {
                $data->resolve($ref);
                self::fail('No exception for ' . var_export($ref, true));
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('resolves against the calling entry', $e->getMessage());
            }
        }
    }

    #[Test]
    public function a_malformed_caller_fails(): void
    {
        $data = new SidecarData(self::TEMPLATES_PATH);

        foreach (['data-demo', 'theme/data-demo', 'component/../x', 'component/data-demo/gallery'] as $caller) {
            try {
                $data->resolve(null, $caller);
                self::fail('No exception for ' . $caller);
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('invalid caller', $e->getMessage());
            }
        }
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

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sidecar file not found: component/data-demo/styleguide.data-nope.yaml');
        $data->resolve('component/data-demo/nope');
    }

    #[Test]
    public function a_host_function_backed_by_it_renders_a_fixture(): void
    {
        $loader = new FilesystemLoader();
        $loader->addPath(self::TEMPLATES_PATH, 'project');
        $twig = new Environment($loader);
        $data = new SidecarData(self::TEMPLATES_PATH);
        $twig->addFunction(new TwigFunction(
            'styleguide_data',
            static fn(?string $ref = null): array => $data->resolve($ref, 'component/data-demo', self::CONTEXT),
        ));

        $html = $twig->createTemplate(
            "{{ styleguide_data().title }}|{{ styleguide_data('component/data-demo').link.url }}",
        )->render();

        self::assertSame('Demo Title|/site/contact', $html);
    }
}
