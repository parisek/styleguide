<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests\Bridge\Symfony;

use Parisek\Styleguide\Bridge\Symfony\StyleguideAssetBaseResolverInterface;
use Parisek\Styleguide\Bridge\Symfony\StyleguideBundle;
use Parisek\Styleguide\Bridge\Symfony\StyleguideFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * `styleguide.asset_base_resolver`: the host gives `templateUrl` per request.
 *
 * The assertions that matter go through `Kernel::handle()`, as in BundleTest
 * and ConfigResolverTest, so the controller, the factory and the renderer run
 * as they do in a host.
 */
final class AssetBaseResolverTest extends TestCase
{
    private const CONFIG = __DIR__ . '/../../fixtures/asset-base/styleguide.yaml';

    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            self::removeDirectory($dir);
        }

        $this->dirs = [];
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            is_dir($path) ? self::removeDirectory($path) : @unlink($path);
        }

        @rmdir($dir);
    }

    /**
     * @param array<string, mixed> $styleguide the `styleguide:` bundle configuration
     */
    private function kernel(array $styleguide): Kernel
    {
        $dir = sys_get_temp_dir() . '/sg-asset-base-' . md5(serialize($styleguide));
        $this->dirs[] = $dir;
        self::removeDirectory($dir);

        return new class ($styleguide, $dir) extends Kernel {
            use MicroKernelTrait;

            /** @param array<string, mixed> $styleguide */
            public function __construct(private readonly array $styleguide, private readonly string $dir)
            {
                parent::__construct('test', true);
            }

            public function registerBundles(): iterable
            {
                return [new FrameworkBundle(), new StyleguideBundle()];
            }

            protected function configureContainer(ContainerConfigurator $container): void
            {
                $container->extension('framework', [
                    'secret' => 'test',
                    'test' => true,
                    'http_method_override' => false,
                    'router' => ['utf8' => true],
                ]);
                $container->extension('styleguide', $this->styleguide);
                $container->services()
                    ->set('test.asset_base', HostMapAssetBaseResolver::class)->public()
                    ->set('test.null_asset_base', NullAssetBaseResolver::class)->public()
                    ->set('test.not_a_resolver', \stdClass::class)->public()
                    ->set('test.class_from_parameter', '%test.wrong_class%')->public()
                    ->set('test.parent_resolver', HostMapAssetBaseResolver::class)->abstract()
                    ->set('test.child_resolver')->parent('test.parent_resolver')->public()
                    ->set('test.middle_resolver')->parent('test.parent_resolver')->abstract()
                    ->set('test.grandchild_resolver')->parent('test.middle_resolver')->public();
                if (($this->styleguide['asset_base_resolver'] ?? null) === 'test.factory_without_class') {
                    $container->services()
                        ->set('test.factory_without_class')
                        ->factory([WrongObjectFactory::class, 'create'])
                        ->public();
                }
                $container->parameters()->set('test.wrong_class', \stdClass::class);
            }

            protected function configureRoutes(RoutingConfigurator $routes): void
            {
                $routes->import(
                    __DIR__ . '/../../../src/Bridge/Symfony/Resources/config/routes.php',
                    'php',
                );
            }

            public function getProjectDir(): string
            {
                return $this->dir;
            }

            public function getCacheDir(): string
            {
                return $this->dir . '/cache';
            }

            public function getLogDir(): string
            {
                return $this->dir . '/log';
            }
        };
    }

    private static function render(Kernel $kernel, string $host): string
    {
        $response = $kernel->handle(Request::create('http://' . $host . '/styleguide/render/component/asset-card'));
        self::assertSame(200, $response->getStatusCode(), $host);

        return (string) $response->getContent();
    }

    #[Test]
    public function a_fixture_prints_the_base_the_host_gives(): void
    {
        $kernel = $this->kernel(['config' => self::CONFIG, 'asset_base_resolver' => 'test.asset_base']);

        $html = self::render($kernel, 'alpha.ux.test');

        self::assertStringContainsString('src="/build/alpha/images/x.png"', $html);
        self::assertStringContainsString('/build/alpha/css/style.css', $html, 'iframe.css is rebased onto the same base');
    }

    #[Test]
    public function each_request_gets_its_own_base(): void
    {
        $kernel = $this->kernel(['config' => self::CONFIG, 'asset_base_resolver' => 'test.asset_base']);

        self::assertStringContainsString('src="/build/alpha/images/x.png"', self::render($kernel, 'alpha.ux.test'));
        self::assertStringContainsString('src="/build/beta/images/x.png"', self::render($kernel, 'beta.ux.test'));
        self::assertStringContainsString('src="/build/alpha/images/x.png"', self::render($kernel, 'alpha.ux.test'));
    }

    #[Test]
    public function null_gives_the_same_output_as_no_resolver(): void
    {
        $without = self::render($this->kernel(['config' => self::CONFIG]), 'alpha.ux.test');
        $null = self::render(
            $this->kernel(['config' => self::CONFIG, 'asset_base_resolver' => 'test.null_asset_base']),
            'alpha.ux.test',
        );

        self::assertSame($without, $null);
        self::assertStringContainsString('src="/images/x.png"', $without);
    }

    #[Test]
    public function null_keeps_the_computed_base(): void
    {
        // A computed base other than '' tells null apart from "use ''".
        $factory = new StyleguideFactory(self::CONFIG, [], null, new NullAssetBaseResolver());
        $styleguide = $factory->forRequest('/computed', Request::create('http://alpha.ux.test/styleguide'));

        $result = $styleguide->handle(new \Parisek\Styleguide\Http\Request(uri: '/styleguide/render/component/asset-card'));

        self::assertNotNull($result);
        self::assertStringContainsString('src="/computed/images/x.png"', (string) $result->body);
    }

    #[Test]
    public function a_missing_service_stops_the_compile_and_names_the_key(): void
    {
        $kernel = $this->kernel(['config' => self::CONFIG, 'asset_base_resolver' => 'test.no_such_service']);

        try {
            $kernel->boot();
            self::fail('The container must not compile with a missing service.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('styleguide.asset_base_resolver', $e->getMessage());
            self::assertStringContainsString('test.no_such_service', $e->getMessage());
        }
    }

    #[Test]
    public function a_service_of_the_wrong_class_stops_the_compile_and_names_the_key(): void
    {
        $kernel = $this->kernel(['config' => self::CONFIG, 'asset_base_resolver' => 'test.not_a_resolver']);

        try {
            $kernel->boot();
            self::fail('The container must not compile with a service of the wrong class.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('styleguide.asset_base_resolver', $e->getMessage());
            self::assertStringContainsString('test.not_a_resolver', $e->getMessage());
            self::assertStringContainsString(StyleguideAssetBaseResolverInterface::class, $e->getMessage());
        }
    }

    #[Test]
    public function a_class_from_a_parameter_is_resolved_before_the_check(): void
    {
        $kernel = $this->kernel(['config' => self::CONFIG, 'asset_base_resolver' => 'test.class_from_parameter']);

        try {
            $kernel->boot();
            self::fail('The container must not compile with a parameter class of the wrong type.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('test.class_from_parameter', $e->getMessage());
            self::assertStringContainsString('"stdClass" does not', $e->getMessage());
        }
    }

    #[Test]
    public function a_child_service_inherits_the_class_of_its_parent(): void
    {
        $kernel = $this->kernel(['config' => self::CONFIG, 'asset_base_resolver' => 'test.child_resolver']);

        self::assertStringContainsString('src="/build/alpha/images/x.png"', self::render($kernel, 'alpha.ux.test'));
    }

    #[Test]
    public function a_grandchild_service_inherits_the_class_through_two_parents(): void
    {
        $kernel = $this->kernel(['config' => self::CONFIG, 'asset_base_resolver' => 'test.grandchild_resolver']);

        self::assertStringContainsString('src="/build/alpha/images/x.png"', self::render($kernel, 'alpha.ux.test'));
    }

    #[Test]
    /**
     * @param array<string, string> $parents
     */
    #[DataProvider('parentCycles')]
    public function a_parent_cycle_ends_in_an_error_not_a_hang(array $parents): void
    {
        // A container that stops a walk that never ends, so a missing cycle
        // guard fails this test at once instead of hanging the suite.
        $container = new class extends \Symfony\Component\DependencyInjection\ContainerBuilder {
            private int $lookups = 0;

            public function findDefinition(string $id): \Symfony\Component\DependencyInjection\Definition
            {
                if (++$this->lookups > 10) {
                    throw new \LogicException('The pass walks the parent cycle without end.');
                }

                return parent::findDefinition($id);
            }
        };
        $container->setDefinition('styleguide.factory', (new \Symfony\Component\DependencyInjection\Definition(\stdClass::class))
            ->setArguments(['$assetBaseResolver' => new \Symfony\Component\DependencyInjection\Reference('test.cycle_a')]));
        foreach ($parents as $child => $parent) {
            $container->setDefinition($child, new \Symfony\Component\DependencyInjection\ChildDefinition($parent));
        }

        (new \Parisek\Styleguide\Bridge\Symfony\DependencyInjection\AssetBaseResolverPass())->process($container);

        // The pass leaves the cycle to Symfony, which names it.
        $this->expectException(\Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException::class);
        (new \Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass())->process($container);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function parentCycles(): iterable
    {
        yield 'back to the first service' => [['test.cycle_a' => 'test.cycle_b', 'test.cycle_b' => 'test.cycle_a']];
        yield 'further down the chain' => [[
            'test.cycle_a' => 'test.cycle_b',
            'test.cycle_b' => 'test.cycle_c',
            'test.cycle_c' => 'test.cycle_b',
        ]];
    }

    #[Test]
    public function a_service_without_a_class_stops_the_compile_and_names_the_key(): void
    {
        $kernel = $this->kernel(['config' => self::CONFIG, 'asset_base_resolver' => 'test.factory_without_class']);

        try {
            $kernel->boot();
            self::fail('The container must not compile with a service without a class.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('styleguide.asset_base_resolver', $e->getMessage());
            self::assertStringContainsString('test.factory_without_class', $e->getMessage());
            self::assertStringContainsString('must declare its class', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBases(): iterable
    {
        yield 'relative path' => ['build/alpha'];
        yield 'protocol-relative' => ['//cdn.test/alpha'];
        yield 'only slashes' => ['///'];
        yield 'two slashes' => ['//'];
        yield 'javascript scheme' => ['javascript:alert(1)'];
        yield 'data scheme' => ['data:text/html,x'];
        yield 'space' => ['/build/al pha'];
        yield 'quote' => ['/build/"alpha'];
        yield 'angle bracket' => ['/build/<alpha>'];
        yield 'backslash' => ['/build\\alpha'];
        yield 'newline' => ["/build/alpha\n"];
        yield 'scheme without host' => ['https:///alpha'];
        yield 'query' => ['/build/a?x'];
        yield 'fragment' => ['/build/a#x'];
        yield 'parent segment' => ['/build/../alpha'];
        yield 'parent segment at the end' => ['/build/..'];
        yield 'current segment' => ['/build/./alpha'];
        yield 'parent segment in a URL' => ['https://cdn.test/a/../b'];
        yield 'empty host with a port separator' => ['http://:'];
        yield 'ftp scheme with a host' => ['ftp://cdn.test/a'];
        yield 'javascript scheme with a host' => ['javascript://cdn.test/%0aalert(1)'];
        yield 'single quote' => ["/build/'alpha"];
        yield 'opening angle bracket alone' => ['/build/<alpha'];
        yield 'closing angle bracket alone' => ['/build/alpha>'];
        yield 'delete character' => ["/build/al\x7fpha"];
        yield 'port without a host' => ['https://:8080/a'];
        yield 'user info' => ['https://user@cdn.test/a'];
        yield 'host ending in a dot' => ['https://cdn.test./a'];
        yield 'port that is not a number' => ['https://cdn.test:x/a'];
        yield 'port above 65535' => ['https://cdn.test:65536/a'];
        yield 'port zero' => ['https://cdn.test:0/a'];
        yield 'empty label' => ['https://cdn..test/a'];
        yield 'label starting with a hyphen' => ['https://-cdn.test/a'];
        yield 'label ending with a hyphen' => ['https://cdn-.test/a'];
        yield 'label longer than 63 characters' => ['https://' . str_repeat('a', 64) . '.test/a'];
        yield 'IPv6 literal' => ['https://[::1]/a'];
        yield 'encoded parent segment' => ['/build/%2e%2e/alpha'];
        yield 'mixed encoded parent segment' => ['/build/.%2E'];
        yield 'encoded current segment' => ['/build/%2e/alpha'];
    }

    #[Test]
    #[DataProvider('invalidBases')]
    public function an_invalid_base_fails_and_names_the_resolver(string $base): void
    {
        $factory = new StyleguideFactory(self::CONFIG, [], null, new FixedAssetBaseResolver($base));

        try {
            $factory->forRequest('', Request::create('http://alpha.ux.test/styleguide'));
            self::fail(sprintf('"%s" must not pass.', $base));
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('styleguide.asset_base_resolver', $e->getMessage());
            self::assertStringContainsString('FixedAssetBaseResolver', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validBases(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'root only' => ['/', ''];
        yield 'root-relative' => ['/build/alpha', '/build/alpha'];
        yield 'trailing slash' => ['/build/alpha/', '/build/alpha'];
        yield 'http URL' => ['http://cdn.test/alpha', 'http://cdn.test/alpha'];
        yield 'https URL' => ['HTTPS://cdn.test/alpha/', 'HTTPS://cdn.test/alpha'];
        yield 'dots inside a name' => ['/build/v1.2..3/a.b', '/build/v1.2..3/a.b'];
        yield 'encoded space' => ['/build/my%20theme', '/build/my%20theme'];
        yield 'URL with a port' => ['https://cdn.test:8443/alpha', 'https://cdn.test:8443/alpha'];
        yield 'URL without a path' => ['https://cdn.test', 'https://cdn.test'];
        yield 'highest port' => ['https://cdn.test:65535/a', 'https://cdn.test:65535/a'];
        yield 'hyphen inside a label' => ['https://my-cdn.test/a', 'https://my-cdn.test/a'];
    }

    #[Test]
    #[DataProvider('validBases')]
    public function a_valid_base_reaches_the_fixture(string $base, string $expected): void
    {
        $factory = new StyleguideFactory(self::CONFIG, [], null, new FixedAssetBaseResolver($base));
        $styleguide = $factory->forRequest('/computed', Request::create('http://alpha.ux.test/styleguide'));

        $result = $styleguide->handle(new \Parisek\Styleguide\Http\Request(uri: '/styleguide/render/component/asset-card'));

        self::assertNotNull($result);
        self::assertStringContainsString('src="' . $expected . '/images/x.png"', (string) $result->body);
        // The same base rebases the iframe stylesheet.
        self::assertStringContainsString($expected . '/css/style.css', (string) $result->body);
    }

    #[Test]
    public function an_asset_base_resolver_needs_the_request(): void
    {
        $factory = new StyleguideFactory(self::CONFIG, [], null, new FixedAssetBaseResolver('/build/alpha'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('request');
        $factory->forRequest('');
    }

    #[Test]
    public function the_config_resolver_runs_before_the_asset_base_resolver(): void
    {
        $log = new \ArrayObject();
        $factory = new StyleguideFactory(
            null,
            [],
            new LoggingConfigResolver($log, self::CONFIG),
            new LoggingAssetBaseResolver($log),
        );

        $factory->forRequest('', Request::create('http://alpha.ux.test/styleguide'));

        self::assertSame(['config', 'asset base'], $log->getArrayCopy());
    }
}

/** Maps a host to a base through a fixed map; any other host keeps the computed base. */
final class HostMapAssetBaseResolver implements StyleguideAssetBaseResolverInterface
{
    private const MAP = [
        'alpha.ux.test' => '/build/alpha',
        'beta.ux.test' => '/build/beta',
    ];

    public function assetBase(Request $request): ?string
    {
        return self::MAP[$request->getHost()] ?? null;
    }
}

final class NullAssetBaseResolver implements StyleguideAssetBaseResolverInterface
{
    public function assetBase(Request $request): ?string
    {
        return null;
    }
}

final class FixedAssetBaseResolver implements StyleguideAssetBaseResolverInterface
{
    public function __construct(private readonly string $base) {}

    public function assetBase(Request $request): ?string
    {
        return $this->base;
    }
}

final class LoggingConfigResolver implements \Parisek\Styleguide\Bridge\Symfony\StyleguideConfigResolverInterface
{
    /** @param \ArrayObject<int, string> $log */
    public function __construct(private readonly \ArrayObject $log, private readonly string $path) {}

    public function resolve(Request $request): string
    {
        $this->log->append('config');

        return $this->path;
    }
}

final class LoggingAssetBaseResolver implements StyleguideAssetBaseResolverInterface
{
    /** @param \ArrayObject<int, string> $log */
    public function __construct(private readonly \ArrayObject $log) {}

    public function assetBase(Request $request): ?string
    {
        $this->log->append('asset base');

        return '/build/alpha';
    }
}

/** Builds an object of the wrong type for a service that declares no class. */
final class WrongObjectFactory
{
    public static function create(): object
    {
        return new \stdClass();
    }
}
