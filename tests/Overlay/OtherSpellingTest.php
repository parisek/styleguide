<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests\Overlay;

use Parisek\Styleguide\Tests\Support\IgnoreCaseStream;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * An entry answers to the name of its folder only, also on a file system that
 * opens it under another one. `auth` judges the name in the request.
 */
final class OtherSpellingTest extends OverlayTestCase
{
    protected function setUp(): void
    {
        stream_wrapper_register(IgnoreCaseStream::SCHEME, IgnoreCaseStream::class);
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister(IgnoreCaseStream::SCHEME);
        parent::tearDown();
    }

    #[Test]
    #[TestWith(['/styleguide/render/component/%s'])]
    #[TestWith(['/styleguide/api/markup/component/%s'])]
    public function another_letter_case_is_no_entry(string $uri): void
    {
        IgnoreCaseStream::$root = $this->tempDir();
        self::put(IgnoreCaseStream::$root . '/component/card/card.twig', 'The card');
        self::put(IgnoreCaseStream::$root . '/component/news/news.twig', 'The news');
        $static = $this->tempDir();
        $styleguide = $this->styleguide(IgnoreCaseStream::SCHEME . '://' . IgnoreCaseStream::$root, $static, [
            'auth' => static fn(array $route): bool => ($route['slug'] ?? '') !== 'card',
        ], "show_source: true\nsource_views: [html]\n");

        self::assertSame(403, self::get($styleguide, sprintf($uri, 'card'))->status);
        $news = self::get($styleguide, sprintf($uri, 'news'));
        self::assertSame(200, $news->status);
        self::assertStringContainsString('The news', (string) $news->body);

        foreach (['Card', 'CARD', 'News'] as $slug) {
            $result = self::get($styleguide, sprintf($uri, $slug));
            self::assertSame(404, $result->status, $slug);
            self::assertStringNotContainsString('The ', (string) $result->body);
        }
    }

    /** `namespaces` can add a folder to `@project` beside the templates folder. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function another_letter_case_is_no_entry_in_an_extra_folder(bool $isHiddenLoader): void
    {
        IgnoreCaseStream::$root = $this->tempDir();
        self::put(IgnoreCaseStream::$root . '/component/card/card.twig', 'The card');
        self::put(IgnoreCaseStream::$root . '/component/news/styleguide.twig', 'The news');
        self::put(IgnoreCaseStream::$root . '/component/news/styleguide.big.twig', 'The big news');
        $extra = IgnoreCaseStream::SCHEME . '://' . IgnoreCaseStream::$root;
        $templates = $this->tempDir();
        self::put($templates . '/component/own/own.twig', 'The own one');
        mkdir($templates . '/component/News');
        $config = ['namespaces' => ['project' => $extra]];
        if ($isHiddenLoader) {
            $files = new FilesystemLoader();
            $files->addPath($extra, 'project');
            $config = ['twig' => new Environment(new class ($files) implements LoaderInterface {
                public function __construct(private readonly FilesystemLoader $files) {}

                public function getSourceContext(string $name): Source
                {
                    return $this->files->getSourceContext($name);
                }

                public function getCacheKey(string $name): string
                {
                    return $this->files->getCacheKey($name);
                }

                public function isFresh(string $name, int $time): bool
                {
                    return $this->files->isFresh($name, $time);
                }

                public function exists(string $name): bool
                {
                    return $this->files->exists($name);
                }
            })];
        }
        $styleguide = $this->styleguide($templates, $this->tempDir(), $config + [
            'auth' => static fn(array $route): bool => ($route['slug'] ?? '') !== 'card',
        ], "show_source: true\nsource_views: [html]\n");

        foreach (['render', 'api/markup'] as $route) {
            $uri = "/styleguide/{$route}/component/";
            self::assertSame(403, self::get($styleguide, $uri . 'card')->status);
            self::assertStringContainsString('The own one', (string) self::get($styleguide, $uri . 'own')->body);
            self::assertStringContainsString('The news', (string) self::get($styleguide, $uri . 'news')->body);
            self::assertStringContainsString('The big news', (string) self::get($styleguide, $uri . 'news?variant=big')->body);
            foreach (['Card', 'CARD', 'NEWS', 'NEWS?variant=big'] as $slug) {
                $result = self::get($styleguide, $uri . $slug);
                self::assertSame(404, $result->status, $slug);
                self::assertStringNotContainsString('The ', (string) $result->body);
            }
        }
    }

    #[Test]
    public function an_endpoint_that_is_off_does_not_tell_which_entries_exist(): void
    {
        IgnoreCaseStream::$root = $this->tempDir();
        self::put(IgnoreCaseStream::$root . '/component/card/card.twig', 'The card');
        $styleguide = $this->styleguide(IgnoreCaseStream::SCHEME . '://' . IgnoreCaseStream::$root, $this->tempDir(), [
            'auth' => static fn(array $route): bool => ($route['slug'] ?? '') !== 'card',
        ], "show_source: false\n");

        foreach (['source', 'markup', 'files'] as $endpoint) {
            self::assertSame(
                self::get($styleguide, "/styleguide/api/{$endpoint}/component/unknown")->body,
                self::get($styleguide, "/styleguide/api/{$endpoint}/component/Card")->body,
            );
        }
    }

    /**
     * Only the owner of an entry decides on its name. On a disk that knows the
     * letter case each request finds its folder anyway.
     */
    #[Test]
    public function another_root_does_not_hide_an_entry(): void
    {
        $project = $this->tempDir();
        $kit = $this->tempDir();
        self::put($project . '/component/Card/Card.twig', 'Project card');
        self::put($kit . '/component/card/card.twig', 'Kit card');
        mkdir($project . '/component/Tile');
        self::put($kit . '/component/tile/tile.twig', 'Kit tile');
        $styleguide = $this->styleguide([$project, $kit], $this->tempDir());

        self::assertStringContainsString('Project card', (string) self::get($styleguide, '/styleguide/render/component/Card')->body);
        self::assertStringContainsString('Kit tile', (string) self::get($styleguide, '/styleguide/render/component/tile')->body);
    }

    /**
     * The same on a real disk, which a list of roots and the source files need.
     */
    #[Test]
    public function a_disk_that_ignores_case_opens_no_other_spelling(): void
    {
        $project = $this->tempDir();
        $kit = $this->tempDir();
        self::put($project . '/component/card/card.twig', 'The card');
        self::put($project . '/component/card/styleguide.twig', 'The card');
        self::put($kit . '/component/note/note.twig', 'The note');
        self::put($kit . '/component/note/styleguide.twig', 'The note');
        if (!is_dir($project . '/component/CARD')) {
            self::markTestSkipped('This disk knows the letter case.');
        }

        foreach ([[$project, ['card']], [[$project, $kit], ['card', 'note']]] as [$roots, $slugs]) {
            $styleguide = $this->styleguide($roots, $this->tempDir(), [], "show_source: true\nsource_views: [data, twig, html]\n");
            foreach (['render', 'api/source', 'api/markup', 'api/files'] as $route) {
                foreach ($slugs as $slug) {
                    self::assertSame(200, self::get($styleguide, "/styleguide/{$route}/component/{$slug}")->status);
                    self::assertSame(404, self::get($styleguide, "/styleguide/{$route}/component/" . ucfirst($slug))->status);
                }
            }
        }
    }
}
