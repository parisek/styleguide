<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests\Bridge\Symfony;

use Parisek\Styleguide\Bridge\Symfony\CacheDirectoryException;
use Parisek\Styleguide\Bridge\Symfony\StyleguideKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\ConfigCache;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

// Here and not in the class: PHP keeps the function that a call finds first, so
// this must be loaded before any other test boots a kernel.
require_once \dirname(__DIR__, 2) . '/Support/kernel-functions.php';

/**
 * The micro-kernel, through real requests.
 *
 * A kernel that boots and a router that dumps have both reported a healthy
 * application while every page answered 500, so every assertion here goes
 * through `Kernel::handle()`.
 */
final class StyleguideKernelTest extends TestCase
{
    private const STATIC_DIR = __DIR__ . '/../../fixtures/bundle';

    /** @var list<string> */
    private array $cacheRoots = [];

    private string $errorLog = '';

    /**
     * Runs when the kernel moves an entry out of an open cache directory. False
     * stops the move. See tests/Support/kernel-functions.php.
     *
     * @var (\Closure(): bool)|null
     */
    public static ?\Closure $onMove = null;

    /**
     * Runs in place of the mkdir() that makes the cache directory, and gets the
     * real one. See the same file.
     *
     * @var (\Closure(\Closure(): bool): bool)|null
     */
    public static ?\Closure $onMkdir = null;

    /**
     * The owner that the kernel sees, by path, or by name for a directory that
     * the kernel moves. See the same file.
     *
     * @var array<string, int>
     */
    public static array $owners = [];

    /**
     * Runs when the kernel lists a directory, and gets its path. False makes the
     * listing fail. See the same file.
     *
     * @var (\Closure(string): bool)|null
     */
    public static ?\Closure $onList = null;

    /**
     * Records a stat call the kernel makes on a path while it reads the cache
     * directory: the function name ('is_link' or 'fileowner') and the path. See
     * tests/Support/kernel-functions.php.
     *
     * @var (\Closure(string, string): void)|null
     */
    public static ?\Closure $onStat = null;

    /** @var array{array<mixed>, array<mixed>, string|false} */
    private array $environment = [[], [], false];

    protected function setUp(): void
    {
        $this->environment = [$_SERVER, $_ENV, getenv('STYLEGUIDE_CACHE_DIR')];
        unset($_SERVER['STYLEGUIDE_CACHE_DIR'], $_ENV['STYLEGUIDE_CACHE_DIR'], $_SERVER['DOCUMENT_ROOT']);
        putenv('STYLEGUIDE_CACHE_DIR');
    }

    protected function tearDown(): void
    {
        self::$onMove = null;
        self::$onMkdir = null;
        self::$owners = [];
        self::$onList = null;
        self::$onStat = null;
        ini_restore('error_log');

        [$_SERVER, $_ENV, $variable] = $this->environment;
        putenv('STYLEGUIDE_CACHE_DIR' . ($variable === false ? '' : '=' . $variable));

        foreach ($this->cacheRoots as $dir) {
            self::removeDirectory($dir);
        }

        $this->cacheRoots = [];
    }

    #[Test]
    public function it_serves_the_catalogue_in_production(): void
    {
        $kernel = $this->kernel('prod', false);

        self::assertSame(200, $kernel->handle(Request::create('/styleguide'))->getStatusCode());
        self::assertSame(200, $kernel->handle(Request::create('/styleguide/'))->getStatusCode());
        self::assertSame(200, $kernel->handle(Request::create('/styleguide/component/sample'))->getStatusCode());
        self::assertSame(200, $kernel->handle(Request::create('/styleguide/api/components'))->getStatusCode());
    }

    #[Test]
    public function production_has_no_profiler_and_no_toolbar(): void
    {
        $kernel = $this->kernel('prod', false);

        self::assertStringNotContainsString('sfToolbar', (string) $kernel->handle(Request::create('/styleguide/'))->getContent());
        self::assertSame(404, $kernel->handle(Request::create('/_profiler/'))->getStatusCode());
        self::assertFalse($kernel->getContainer()->has('profiler'));
    }

    #[Test]
    public function debug_puts_the_toolbar_on_the_catalogue(): void
    {
        $response = $this->kernel('dev', true)->handle(Request::create('/styleguide/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('sfToolbar', (string) $response->getContent());
    }

    #[Test]
    public function debug_keeps_the_toolbar_out_of_a_preview_and_keeps_the_profile(): void
    {
        $kernel = $this->kernel('dev', true);
        $response = $kernel->handle(Request::create('/styleguide/render/component/sample'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('sfToolbar', (string) $response->getContent());
        self::assertFalse($response->headers->has('X-Debug-Token'));
        self::assertFalse($response->headers->has('X-Debug-Token-Link'));

        // The profile is what the listener exists to keep. Profiles are saved
        // on terminate.
        $kernel->terminate(Request::create('/styleguide/render/component/sample'), $response);
        $profiler = $kernel->getContainer()->get('profiler');
        self::assertInstanceOf(Profiler::class, $profiler);
        self::assertNotSame([], $profiler->find(null, '/styleguide/render/component/sample', 10, null, null, null));
    }

    #[Test]
    public function the_cache_lives_outside_the_project_and_follows_the_kernel_class(): void
    {
        $base = $this->kernel('prod', false);
        $sub = $this->kernel('prod', false, ProjectKernel::class);

        self::assertStringStartsWith(sys_get_temp_dir(), $base->getCacheDir());
        self::assertStringNotContainsString(realpath(self::STATIC_DIR . '/..') ?: 'x', $base->getCacheDir());
        self::assertNotSame($base->getCacheDir(), $sub->getCacheDir());
    }

    #[Test]
    public function the_environment_moves_the_cache(): void
    {
        $root = $this->cacheRoot();
        $_SERVER['STYLEGUIDE_CACHE_DIR'] = $root;

        $kernel = new StyleguideKernel('prod', false, self::STATIC_DIR);

        self::assertSame(200, $kernel->handle(Request::create('/styleguide/'))->getStatusCode());
        $private = realpath($root) . '/styleguide-kernel-' . fileowner($root);
        self::assertStringStartsWith($private . '/', $kernel->getCacheDir());
        self::assertSame(0o700, (int) fileperms($private) & 0o777);
        self::assertFileExists($kernel->getCacheDir() . '/url_matching_routes.php');
    }

    #[Test]
    public function the_directories_of_a_host_application_do_not_move_the_cache(): void
    {
        $host = $this->cacheRoot();
        $_SERVER['APP_BUILD_DIR'] = $host;
        $_SERVER['APP_SHARE_DIR'] = $host;
        $_SERVER['APP_LOG_DIR'] = $host;

        $kernel = $this->kernel('prod', false);
        self::assertSame(200, $kernel->handle(Request::create('/styleguide/api/components'))->getStatusCode());

        self::assertSame($kernel->getCacheDir(), $kernel->getBuildDir());
        self::assertSame($kernel->getCacheDir(), $kernel->getShareDir());
        self::assertStringStartsWith($kernel->getCacheDir() . '/', $kernel->getLogDir());
        self::assertNotEmpty(glob($kernel->getCacheDir() . '/*Container.php'));
        self::assertSame(['.', '..'], scandir($host));
    }

    #[Test]
    public function a_windows_path_is_relative_elsewhere(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('This path is absolute on Windows.');
        }

        $root = $this->cacheRoot();
        mkdir($root . '/C:/cache', 0o700, true);
        $_SERVER['STYLEGUIDE_CACHE_DIR'] = 'C:/cache';
        $before = (string) getcwd();
        chdir($root);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('must be the absolute path');
            (new StyleguideKernel('prod', false, self::STATIC_DIR))->getCacheDir();
        } finally {
            chdir($before);
        }
    }

    #[Test]
    public function the_configured_directory_gets_the_same_checks(): void
    {
        $root = $this->cacheRoot();
        $private = $root . '/styleguide-kernel-' . fileowner($root);
        mkdir($private);
        chmod($private, 0o777);
        $_SERVER['STYLEGUIDE_CACHE_DIR'] = $root;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('refusing the cache directory');
        (new StyleguideKernel('prod', false, self::STATIC_DIR))->getCacheDir();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function wrongCacheDirectories(): iterable
    {
        yield 'empty' => ['', 'must be the absolute path'];
        yield 'relative' => ['tests', 'must be the absolute path'];
        yield 'missing' => [__DIR__ . '/no-such-directory', 'must be the absolute path'];
        yield 'a file' => [__FILE__, 'must be the absolute path'];
        yield 'the static directory' => [self::STATIC_DIR, 'must be outside '];
        yield 'below the static directory' => [__DIR__ . '/../../fixtures/front-controller/static/dist', 'must be outside '];
    }

    #[Test]
    #[DataProvider('wrongCacheDirectories')]
    public function a_wrong_cache_variable_stops_the_kernel(string $value, string $message): void
    {
        $_SERVER['STYLEGUIDE_CACHE_DIR'] = $value;
        $static = str_contains($value, 'front-controller') ? \dirname($value) : self::STATIC_DIR;

        // This class, because FrontController answers only it with a plain 500.
        $this->expectException(CacheDirectoryException::class);
        $this->expectExceptionMessage($message);
        (new StyleguideKernel('prod', false, $static))->getCacheDir();
    }

    #[Test]
    #[TestWith(['env'])]
    #[TestWith(['getenv'])]
    public function the_cache_variable_is_read_as_app_env_is(string $source): void
    {
        $root = $this->cacheRoot();
        if ($source === 'env') {
            $_ENV['STYLEGUIDE_CACHE_DIR'] = $root;
        } else {
            putenv('STYLEGUIDE_CACHE_DIR=' . $root);
        }

        self::assertStringStartsWith(
            realpath($root) . '/',
            (new StyleguideKernel('prod', false, self::STATIC_DIR))->getCacheDir(),
        );
    }

    #[Test]
    public function the_cache_can_live_beside_the_static_directory_and_not_in_the_document_root(): void
    {
        $root = $this->cacheRoot();
        mkdir($root . '/static');
        mkdir($root . '/static-cache');
        copy(self::STATIC_DIR . '/styleguide.yaml', $root . '/static/styleguide.yaml');
        $_SERVER['STYLEGUIDE_CACHE_DIR'] = $root . '/static-cache';

        self::assertStringStartsWith(
            realpath($root) . '/static-cache/',
            (new StyleguideKernel('prod', false, $root . '/static'))->getCacheDir(),
        );

        $_SERVER['DOCUMENT_ROOT'] = $root;
        $this->expectException(CacheDirectoryException::class);
        $this->expectExceptionMessage('must be outside ' . $root);
        (new StyleguideKernel('prod', false, $root . '/static'))->getCacheDir();
    }

    #[Test]
    public function a_trailing_backslash_belongs_to_the_name(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('A backslash is a separator on Windows.');
        }

        $root = $this->cacheRoot();
        mkdir($root . '/cache');
        mkdir($root . '/cache\\');
        $_SERVER['STYLEGUIDE_CACHE_DIR'] = $root . '/cache\\';

        self::assertStringStartsWith(
            realpath($root) . '/cache\\/',
            (new StyleguideKernel('prod', false, self::STATIC_DIR))->getCacheDir(),
        );
        self::assertSame(['.', '..'], scandir($root . '/cache'));
    }

    /**
     * In a child process: open_basedir cannot be taken back.
     */
    #[Test]
    public function the_document_root_counts_when_open_basedir_hides_it(): void
    {
        $root = (string) realpath($this->cacheRoot());
        mkdir($root . '/static');
        mkdir($root . '/cache');
        copy(self::STATIC_DIR . '/styleguide.yaml', $root . '/static/styleguide.yaml');
        $package = \dirname(__DIR__, 3);
        $code = 'require $argv[1] . "/vendor/autoload.php";'
            . '$_SERVER["DOCUMENT_ROOT"] = $argv[2];'
            . '$_SERVER["STYLEGUIDE_CACHE_DIR"] = $argv[2] . "/cache";'
            . 'try { echo (new ' . StyleguideKernel::class . '("prod", false, $argv[2] . "/static"))->getCacheDir(); }'
            . 'catch (' . CacheDirectoryException::class . ' $e) { echo $e->getMessage(); }';
        $allowed = implode(\PATH_SEPARATOR, [$root . '/static', $root . '/cache', $package]);

        $process = proc_open(
            [\PHP_BINARY, '-d', 'open_basedir=' . $allowed, '-r', $code, '--', $package, $root],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        self::assertStringContainsString('must be outside ' . $root . ',', $output);
    }

    /**
     * The kernel empties a private directory that others could read. A project
     * that lives in a directory of that name must not go with it.
     */
    #[Test]
    #[TestWith(['', false])]
    #[TestWith(['/theme/static', false])]
    #[TestWith(['/theme/static', true])]
    public function a_project_in_the_place_of_the_private_directory_survives(string $below, bool $linked): void
    {
        $root = $this->cacheRoot();
        $static = $root . '/styleguide-kernel-' . fileowner($root) . $below;
        mkdir($static, 0o755, true);
        chmod($root . '/styleguide-kernel-' . fileowner($root), 0o755);
        copy(self::STATIC_DIR . '/styleguide.yaml', $static . '/styleguide.yaml');
        $_SERVER['STYLEGUIDE_CACHE_DIR'] = $root;
        if ($linked) {
            symlink($static, $root . '/link');
        }

        try {
            (new StyleguideKernel('prod', false, $linked ? $root . '/link' : $static))->getCacheDir();
            self::fail('The directory was not refused.');
        } catch (CacheDirectoryException $e) {
            self::assertStringContainsString('must not hold it', $e->getMessage());
        }
        self::assertFileEquals(self::STATIC_DIR . '/styleguide.yaml', $static . '/styleguide.yaml');
    }

    #[Test]
    public function others_cannot_write_to_the_configured_directory(): void
    {
        $root = $this->cacheRoot();
        $_SERVER['STYLEGUIDE_CACHE_DIR'] = $root;
        chmod($root, 0o1777);
        self::assertStringStartsWith(
            realpath($root) . '/',
            (new StyleguideKernel('prod', false, self::STATIC_DIR))->getCacheDir(),
        );

        chmod($root, 0o770);
        $this->expectException(CacheDirectoryException::class);
        $this->expectExceptionMessage('nobody else may write to it');
        (new StyleguideKernel('prod', false, self::STATIC_DIR))->getCacheDir();
    }

    private function cacheRoot(): string
    {
        $root = sys_get_temp_dir() . '/sg-cache-root-' . bin2hex(random_bytes(4));
        mkdir($root, 0o700);
        $this->cacheRoots[] = $root;

        return $root;
    }

    #[Test]
    public function debug_and_non_debug_never_share_a_cache(): void
    {
        // A non-debug kernel never checks cached routes for freshness, so a
        // shared directory would keep the profiler's routes after APP_DEBUG=0.
        self::assertNotSame($this->kernel('dev', true)->getCacheDir(), $this->kernel('dev', false)->getCacheDir());
    }

    #[Test]
    public function the_cache_is_under_a_directory_private_to_the_user(): void
    {
        $private = \dirname($this->kernel('prod', false)->getCacheDir(), 2);

        self::assertSame('styleguide-kernel-' . posix_geteuid(), basename($private));
        self::assertSame(0o700, fileperms($private) & 0o777);
    }

    #[Test]
    public function a_strict_umask_does_not_lock_the_cache_directory(): void
    {
        $temp = $this->tempRoot();

        $umask = umask(0o300);
        try {
            $this->kernelIn($temp)->getCacheDir();
        } finally {
            umask($umask);
        }

        self::assertSame(0o700, self::mode($temp . '/styleguide-kernel-' . posix_geteuid()));
    }

    #[Test]
    #[TestWith([0o1777, 'before'])]
    #[TestWith([0o770, 'after'])]
    public function a_link_that_appears_while_the_cache_directory_is_made_is_not_followed(int $tempMode, string $when): void
    {
        $temp = $this->tempRoot();
        $dir = $temp . '/styleguide-kernel-' . posix_geteuid();
        $outside = $temp . '/outside';
        mkdir($outside);
        chmod($outside, 0o755);
        chmod($temp, $tempMode);
        self::$onMkdir = static function (\Closure $mkdir) use ($dir, $outside, $when): bool {
            if ($when === 'after') {
                $mkdir();
                rmdir($dir);
            }
            symlink($outside, $dir);

            return $when === 'after' || $mkdir();
        };

        $this->assertRefused($dir);

        self::assertSame(0o755, self::mode($outside));
    }

    #[Test]
    #[TestWith([0o777])]
    #[TestWith([0o770])]
    #[TestWith([0o720])]
    #[TestWith([0o702])]
    public function a_cache_directory_others_can_write_to_is_refused(int $mode): void
    {
        $dir = $this->openCacheDirectory($mode);

        $this->assertRefused($dir);

        // Refused, not repaired: the owner looks at it first.
        self::assertSame($mode, self::mode($dir));
        self::assertFileExists($dir . '/old/prod/old.php');
    }

    #[Test]
    #[TestWith([0o750])]
    #[TestWith([0o755])]
    #[TestWith([0o740])]
    #[TestWith([0o710])]
    #[TestWith([0o704])]
    #[TestWith([0o701])]
    #[TestWith([0o550])]
    #[TestWith([0o350])]
    public function a_cache_directory_others_can_read_is_emptied_and_closed(int $mode): void
    {
        $dir = $this->openCacheDirectory($mode);

        self::assertStringStartsWith($dir . '/', $this->kernelIn(\dirname($dir))->getCacheDir());

        self::assertSame(0o700, self::mode($dir));
        self::assertSame(['.', '..'], scandir($dir));
        $log = (string) file_get_contents($this->errorLog);
        self::assertStringContainsString(sprintf('%s (mode %04o)', $dir, $mode), $log);
        // The logs live in the same directory and go with the cache. The line
        // must name them, or an operator who looks for the lost logs gets no hint.
        self::assertStringContainsString('logs', $log);
    }

    #[Test]
    public function a_cache_directory_in_the_temp_directory_of_a_server_is_closed(): void
    {
        $dir = $this->openCacheDirectory(0o750);
        self::$owners[\dirname($dir)] = 0;
        chmod(\dirname($dir), 0o1777);

        $this->kernelIn(\dirname($dir))->getCacheDir();

        self::assertSame(0o700, self::mode($dir));
    }

    #[Test]
    #[TestWith([0o777, 0])]
    #[TestWith([0o775, 0])]
    #[TestWith([0o1777, -1])]
    #[TestWith([0o755, -1])]
    public function a_cache_directory_others_can_replace_is_refused(int $tempMode, int $tempOwner): void
    {
        // Who can write to the temp directory can put a link in the place of
        // the cache directory, and the kernel would close and empty what the
        // link points to. With the sticky bit only the owner can.
        // -1 means a real other user: one the runner is not, whatever its own
        // uid, so the case holds even on a host that uses the uid a fixed
        // number would have named.
        $dir = $this->openCacheDirectory(0o750);
        self::$owners[\dirname($dir)] = $tempOwner === -1 ? posix_geteuid() + 1 : $tempOwner;
        chmod(\dirname($dir), $tempMode);

        $this->assertRefused($dir);

        self::assertSame(0o750, self::mode($dir));
        self::assertFileExists($dir . '/old/prod/old.php');
    }

    #[Test]
    #[TestWith([0o777, false])]
    #[TestWith([0o757, false])]
    #[TestWith([0o1777, true])]
    #[TestWith([0o770, true])]
    #[TestWith([0o2770, true])]
    #[TestWith([0o755, true])]
    public function a_private_cache_directory_that_everybody_can_replace_is_refused(int $tempMode, bool $accepted): void
    {
        // The checks run once, and the container is included by its path later.
        $dir = $this->openCacheDirectory(0o700);
        chmod(\dirname($dir), $tempMode);

        if ($accepted) {
            self::assertStringStartsWith($dir . '/', $this->kernelIn(\dirname($dir))->getCacheDir());
        } else {
            $this->assertRefused($dir);
        }

        self::assertFileExists($dir . '/old/prod/old.php');
    }

    #[Test]
    public function a_private_cache_directory_in_the_temp_directory_of_a_deploy_user_is_accepted(): void
    {
        $dir = $this->openCacheDirectory(0o700);
        self::$owners[\dirname($dir)] = posix_geteuid() + 1;

        self::assertStringStartsWith($dir . '/', $this->kernelIn(\dirname($dir))->getCacheDir());
    }

    /**
     * @param int|null $above the mode of the directory above the temp directory
     */
    #[Test]
    #[TestWith([0o700, null, false, null])]
    #[TestWith([0o1777, null, false, null])]
    #[TestWith([0o770, null, false, 'its group or its owner can replace the cache'])]
    #[TestWith([0o700, 0o777, false, 'which has no sticky bit'])]
    #[TestWith([0o700, 0o1777, false, null])]
    #[TestWith([0o700, null, true, 'which the web server serves'])]
    public function a_new_container_reports_a_temp_directory_that_is_not_safe(int $mode, ?int $above, bool $served, ?string $reason): void
    {
        $root = $this->tempRoot();
        $temp = $root . '/temp';
        mkdir($temp);
        chmod($temp, $mode);
        chmod($root, $above ?? 0o700);
        $log = $this->tempRoot() . '/error.log';
        $before = ini_set('error_log', $log);
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $served ? $root : '/nowhere';

        try {
            // A name of its own: PHP keeps the container classes of a kernel
            // that another test boots with the same name.
            $environment = 'prod' . bin2hex(random_bytes(4));
            foreach (['first', 'second'] as $request) {
                $kernel = new TempDirKernel($environment, false, self::STATIC_DIR);
                $kernel->temp = $temp;
                $kernel->boot();
                $kernel->shutdown();
            }
            $lines = array_values(array_filter(
                is_file($log) ? (file($log) ?: []) : [],
                static fn(string $line): bool => str_contains($line, 'not safe on a shared host'),
            ));
        } finally {
            ini_set('error_log', (string) $before);
            if ($documentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $documentRoot;
            }
        }

        // One line for the build, none for the request that finds the container.
        self::assertCount($reason === null ? 0 : 1, $lines);
        if ($reason !== null) {
            self::assertStringContainsString($reason, $lines[0]);
            self::assertStringContainsString('STYLEGUIDE_CACHE_DIR', $lines[0]);
        }
    }

    /**
     * Such a kernel never read the variable, so a wrong value does not stop it.
     */
    #[Test]
    public function a_kernel_with_its_own_cache_directory_does_not_ask_for_the_temp_directory(): void
    {
        $_SERVER['STYLEGUIDE_CACHE_DIR'] = '/does/not/exist';
        $kernel = new OwnCacheKernel('prod' . bin2hex(random_bytes(4)), false, self::STATIC_DIR);
        $kernel->dir = $this->tempRoot() . '/own';

        $kernel->boot();

        self::assertDirectoryExists($kernel->dir);
    }

    #[Test]
    public function a_cache_directory_is_not_created_where_everybody_can_replace_it(): void
    {
        $temp = $this->tempRoot();
        chmod($temp, 0o777);

        $this->assertRefused($temp . '/styleguide-kernel-' . posix_geteuid());

        self::assertSame(['.', '..'], scandir($temp));
    }

    #[Test]
    public function a_private_directory_on_an_open_volume_can_hold_the_cache(): void
    {
        // A container often has one writable place, a volume with mode 0777
        // whose sticky bit only root can set.
        $volume = $this->tempRoot();
        mkdir($volume . '/cache', 0o700);
        chmod($volume, 0o777);
        $_SERVER['STYLEGUIDE_CACHE_DIR'] = $volume . '/cache';

        self::assertStringStartsWith(
            realpath($volume) . '/cache/',
            (new StyleguideKernel('prod', false, self::STATIC_DIR))->getCacheDir(),
        );
    }

    #[Test]
    public function a_missing_temp_directory_is_named_as_such(): void
    {
        $this->expectException(CacheDirectoryException::class);
        $this->expectExceptionMessage('cannot create the cache directory');
        $this->kernelIn($this->tempRoot() . '/missing')->getCacheDir();
    }

    #[Test]
    public function nobody_trusts_the_cache_directory_while_it_is_emptied(): void
    {
        $dir = $this->openCacheDirectory(0o755);
        $modes = [];
        self::$onMove = static function () use ($dir, &$modes): bool {
            $modes[] = self::mode($dir);

            return true;
        };

        $this->kernelIn(\dirname($dir))->getCacheDir();

        // Others cannot get in, and for a kernel this is still an open one.
        self::assertSame([0o740], $modes);
    }

    #[Test]
    public function a_cache_directory_that_cannot_be_emptied_is_refused(): void
    {
        $dir = $this->openCacheDirectory(0o750);
        self::$onMove = static fn(): bool => false;

        $this->assertRefused($dir);

        self::assertSame(0o740, self::mode($dir));
    }

    #[Test]
    public function a_cache_directory_that_cannot_be_listed_is_refused(): void
    {
        $dir = $this->openCacheDirectory(0o750);
        self::$onList = static fn(): bool => false;

        $this->assertRefused($dir);

        self::assertSame(0o740, self::mode($dir));
    }

    #[Test]
    #[TestWith([0o750])]
    #[TestWith([0o741])]
    public function a_cache_directory_that_opens_again_while_it_is_emptied_is_refused(int $mode): void
    {
        $dir = $this->openCacheDirectory(0o750);
        self::$onMove = static fn(): bool => chmod($dir, $mode);

        $this->assertRefused($dir);

        // The log must not say that it is closed.
        self::assertSame($mode, self::mode($dir));
        self::assertFileDoesNotExist($this->errorLog);
    }

    #[Test]
    public function a_container_from_an_open_cache_directory_never_runs(): void
    {
        // Below the directory Symfony creates with the umask of the process,
        // so whoever could get in may have been able to write there.
        $temp = \dirname($this->openCacheDirectory(0o700));
        $this->kernelIn($temp)->boot();
        $container = glob($temp . '/styleguide-kernel-*/*/prod/*Container.php')[0] ?? '';
        file_put_contents($container, sprintf('<?php touch(%s);', var_export($temp . '/ran', true)));
        chmod(\dirname($container, 3), 0o750);

        self::assertSame(200, $this->kernelIn($temp)->handle(Request::create('/styleguide/'))->getStatusCode());
        self::assertFileDoesNotExist($temp . '/ran');
    }

    #[Test]
    public function a_link_in_an_open_cache_directory_is_deleted_and_not_followed(): void
    {
        $dir = $this->openCacheDirectory(0o750);
        $outside = \dirname($dir) . '/outside';
        mkdir($outside);
        chmod($outside, 0o755);
        file_put_contents($outside . '/keep.txt', 'keep');
        symlink($outside, $dir . '/top');
        symlink($outside, $dir . '/old/prod/deep');

        $this->kernelIn(\dirname($dir))->getCacheDir();

        self::assertSame(['.', '..'], scandir($dir));
        self::assertSame('keep', file_get_contents($outside . '/keep.txt'));
        self::assertSame(0o755, self::mode($outside));
    }

    #[Test]
    public function the_cleanup_of_an_open_cache_directory_leaks_no_server_path(): void
    {
        // R10.2: no response carries an absolute server path. With open_basedir
        // on, a stat of a link that points outside it prints an open_basedir
        // warning that names the path. The cleanup must suppress that, or a
        // cache directory others opened turns a request into a path disclosure.
        $dir = $this->openCacheDirectory(0o750);
        $temp = \dirname($dir);
        $outside = $this->tempRoot();
        // Nested, so the directory still closes and the request returns: the
        // link is sealed inside, and only the stat that finds it can leak.
        symlink($outside, $dir . '/old/prod/deep');

        $output = $this->closesInNewProcess($temp);

        self::assertStringContainsString('closed', $output);
        self::assertStringNotContainsString('open_basedir', $output);
        self::assertStringNotContainsString('/styleguide-kernel-', $output);
    }

    #[Test]
    public function a_locked_directory_in_an_open_cache_directory_is_deleted(): void
    {
        $dir = $this->openCacheDirectory(0o750);
        mkdir($dir . '/old/locked/deep', 0o700, true);
        chmod($dir . '/old/locked', 0o000);

        $this->kernelIn(\dirname($dir))->getCacheDir();

        self::assertSame(['.', '..'], scandir($dir));
    }

    #[Test]
    public function a_directory_in_an_open_cache_directory_is_closed_before_it_is_read(): void
    {
        // Someone may have it open from before, and could swap what is in it.
        $dir = $this->openCacheDirectory(0o750);
        chmod($dir . '/old', 0o777);
        chmod($dir . '/old/prod', 0o777);
        $modes = [];
        self::$onList = static function (string $path) use (&$modes): bool {
            $modes[] = self::mode($path);

            return true;
        };

        $this->kernelIn(\dirname($dir))->getCacheDir();

        self::assertSame([0o740, 0o700, 0o700], $modes);
    }

    #[Test]
    public function a_directory_of_someone_else_in_an_open_cache_directory_is_only_moved(): void
    {
        // Its owner can open it again and swap what is in it.
        $dir = $this->openCacheDirectory(0o750);
        mkdir($dir . '/old/theirs');
        touch($dir . '/old/theirs/keep.txt');
        self::$owners['theirs'] = posix_geteuid() + 1;

        $this->kernelIn(\dirname($dir))->getCacheDir();

        self::assertSame(0o700, self::mode($dir));
        self::assertDirectoryDoesNotExist($dir . '/old');
        self::assertCount(1, glob($dir . '/old-*/theirs/keep.txt') ?: []);
    }

    #[Test]
    public function a_request_waits_while_another_one_empties_the_cache_directory(): void
    {
        $dir = $this->openCacheDirectory(0o750);
        $other = popen(implode(' ', array_map(escapeshellarg(...), [
            \PHP_BINARY,
            '-r',
            '$lock = fopen($argv[1], "r"); flock($lock, LOCK_EX); mkdir($argv[1] . "/new"); echo "ready"; '
                . 'usleep(200_000); chmod($argv[1], 0700);',
            $dir,
        ])), 'r');
        self::assertIsResource($other);
        self::assertSame('ready', fread($other, 5));

        $this->kernelIn(\dirname($dir))->getCacheDir();
        pclose($other);

        self::assertContains('new', scandir($dir) ?: []);
    }

    #[Test]
    public function a_lock_that_nobody_releases_does_not_stop_the_request(): void
    {
        $dir = $this->openCacheDirectory(0o755);
        $lock = fopen($dir, 'r');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, \LOCK_EX));

        $this->kernelIn(\dirname($dir))->getCacheDir();

        self::assertSame(0o700, self::mode($dir));
        self::assertSame(['.', '..'], scandir($dir));
    }

    #[Test]
    public function a_cache_directory_of_someone_else_is_refused(): void
    {
        // Its mode is private now, but its owner can change that.
        $dir = $this->openCacheDirectory(0o700);
        self::$owners[$dir] = posix_geteuid() + 1;

        $this->assertRefused($dir);
    }

    #[Test]
    public function a_symlinked_cache_directory_is_refused(): void
    {
        $temp = sys_get_temp_dir() . '/sg-kernel-temp-' . bin2hex(random_bytes(4));
        $this->cacheRoots[] = $temp;
        mkdir($temp . '/elsewhere', 0o700, true);
        symlink($temp . '/elsewhere', $temp . '/styleguide-kernel-' . posix_geteuid());

        $kernel = new TempDirKernel('prod', false, self::STATIC_DIR);
        $kernel->temp = $temp;

        $this->expectException(\RuntimeException::class);
        $kernel->getCacheDir();
    }

    #[Test]
    public function the_guard_reads_the_link_flag_before_the_owner(): void
    {
        // ownDirectoryMode() checks is_link() before it reads fileowner(). The
        // boolean result is the same in either order, so only the call order
        // tells a swap of the two apart, and that swap survives every other
        // test. See the comment in ownDirectoryMode() for why it is load-bearing.
        $dir = $this->openCacheDirectory(0o700);
        $order = [];
        self::$onStat = static function (string $fn, string $path) use ($dir, &$order): void {
            if ($path === $dir) {
                $order[] = $fn;
            }
        };

        $this->kernelIn(\dirname($dir))->getCacheDir();

        self::assertContains('is_link', $order, 'ownDirectoryMode() did not read the link flag.');
        self::assertContains('fileowner', $order, 'ownDirectoryMode() did not read the owner.');
        self::assertLessThan(
            array_search('fileowner', $order, true),
            array_search('is_link', $order, true),
            'is_link() must run before fileowner() on the cache directory: ' . implode(', ', $order),
        );
    }

    #[Test]
    public function cache_version_changes_the_cache(): void
    {
        $a = new TempDirKernel('prod', false, self::STATIC_DIR);
        $a->temp = sys_get_temp_dir();
        $b = new TempDirKernel('prod', false, self::STATIC_DIR);
        $b->temp = sys_get_temp_dir();
        $b->version = 'deploy-2';
        $this->cacheRoots[] = \dirname($a->getCacheDir());
        $this->cacheRoots[] = \dirname($b->getCacheDir());

        self::assertNotSame($a->getCacheDir(), $b->getCacheDir());
    }

    #[Test]
    public function an_environment_that_is_not_a_path_segment_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new StyleguideKernel('../../elsewhere', false, self::STATIC_DIR);
    }

    #[Test]
    public function the_mount_path_is_a_container_parameter(): void
    {
        $kernel = $this->kernel('prod', false);
        $kernel->boot();

        // Everything in the bridge reads it from here, so a configurable
        // mount later changes only where the parameter comes from.
        self::assertSame('/styleguide', $kernel->getContainer()->getParameter('styleguide.base_url'));
    }

    #[Test]
    public function base_url_moves_the_catalogue_and_the_toolbar_rule(): void
    {
        $static = sys_get_temp_dir() . '/sg-kernel-mount-' . bin2hex(random_bytes(4));
        mkdir($static);
        file_put_contents($static . '/styleguide.yaml', "bootstrap:\n  templates_path: " . realpath(__DIR__ . '/../../fixtures/templates') . "\n  static_path: .\n  base_url: /kit\n");

        try {
            $kernel = new StyleguideKernel('dev', true, $static);
            $this->cacheRoots[] = \dirname($kernel->getCacheDir());

            self::assertSame(200, $kernel->handle(Request::create('/kit/'))->getStatusCode());
            self::assertSame('/kit', $kernel->getContainer()->getParameter('styleguide.base_url'));
            self::assertStringContainsString('sfToolbar', (string) $kernel->handle(Request::create('/kit/'))->getContent());
            self::assertStringNotContainsString('sfToolbar', (string) $kernel->handle(Request::create('/kit/render/component/sample'))->getContent());
            self::assertSame(404, $kernel->handle(Request::create('/styleguide/'))->getStatusCode());
        } finally {
            unlink($static . '/styleguide.yaml');
            rmdir($static);
        }
    }

    #[Test]
    public function a_changed_styleguide_yaml_gets_a_new_container(): void
    {
        // Production never checks its container for freshness, and the
        // mount from styleguide.yaml is compiled into the routes.
        $static = sys_get_temp_dir() . '/sg-kernel-yaml-' . bin2hex(random_bytes(4));
        mkdir($static);
        try {
            file_put_contents($static . '/styleguide.yaml', "bootstrap:\n  base_url: /one\n");
            $before = (new StyleguideKernel('prod', false, $static))->getCacheDir();
            file_put_contents($static . '/styleguide.yaml', "bootstrap:\n  base_url: /two\n");
            $after = (new StyleguideKernel('prod', false, $static))->getCacheDir();

            self::assertNotSame($before, $after);
        } finally {
            unlink($static . '/styleguide.yaml');
            rmdir($static);
        }
    }

    #[Test]
    public function a_cache_that_lost_a_file_is_rebuilt(): void
    {
        // Many hosts clean the temp directory by age, file by file.
        $temp = $this->tempRoot();
        $container = self::requestInNewProcess($temp)['container'];
        $loaded = self::requestInNewProcess($temp)['files'];
        self::assertNotSame([], $loaded);

        foreach ($loaded as $file) {
            unlink($file);

            self::assertSame(200, self::requestInNewProcess($temp)['status'], basename($file) . ' was missing.');
        }

        // A file that this request does not load comes back too: another page
        // may need it.
        $other = array_diff(glob(\dirname($container) . '/Container*/*.php') ?: [], $loaded);
        self::assertNotSame([], $other);
        $file = end($other);
        unlink($file);

        self::requestInNewProcess($temp);
        self::assertFileExists($file);
    }

    #[Test]
    public function a_container_that_lost_a_file_while_it_was_written_does_not_stay(): void
    {
        $losing = new LosingKernel('prod', false, self::STATIC_DIR);
        $losing->temp = $this->tempRoot();

        try {
            @$losing->handle(Request::create('/styleguide/'));
        } catch (\Throwable) {
            // This request may fail. The next one must not.
        }

        self::assertTrue($losing->lost);
        $next = new LosingKernel('prod', false, self::STATIC_DIR);
        $next->temp = $losing->temp;
        $next->lost = true;
        self::assertSame(200, $next->handle(Request::create('/styleguide/'))->getStatusCode());
    }

    #[Test]
    public function a_rebuilt_container_gets_its_own_routes(): void
    {
        // The project renamed a service and its route, and cacheVersion() does
        // not say so. Production keeps both until the container is rebuilt.
        $before = new RenamingKernel('prod', false, self::STATIC_DIR);
        $before->temp = $this->tempRoot();
        self::assertSame('/hook', $before->handle(Request::create('/hook'))->getContent());

        unlink(glob($before->getCacheDir() . '/Container*/removed-ids.php')[0]);
        $after = new RenamingKernel('prod', false, self::STATIC_DIR);
        $after->temp = $before->temp;
        $after->name = 'new_name';
        self::assertSame('/hook', $after->handle(Request::create('/hook'))->getContent());
    }

    #[Test]
    public function a_complete_cache_is_kept(): void
    {
        $temp = $this->tempRoot();
        $container = self::requestInNewProcess($temp)['container'];
        file_put_contents($container, "\n// kept\n", \FILE_APPEND);

        self::assertSame(200, self::requestInNewProcess($temp)['status']);
        self::assertStringEndsWith("\n// kept\n", (string) file_get_contents($container));
    }

    #[Test]
    public function a_debug_container_still_follows_its_sources(): void
    {
        $kernel = $this->kernel('dev', true);
        $kernel->boot();
        $container = glob($kernel->getCacheDir() . '/*Container.php')[0];
        self::assertTrue((new ConfigCache($container, true))->isFresh());

        // Older than the code it was built from. Symfony reads the time from
        // the container or from the list of sources next to it.
        foreach (glob($container . '*') as $file) {
            touch($file, 1);
        }
        clearstatcache();
        self::assertFalse((new ConfigCache($container, true))->isFresh());
    }

    #[Test]
    public function an_invalid_yaml_mount_fails_at_container_build(): void
    {
        $static = sys_get_temp_dir() . '/sg-kernel-mount-' . bin2hex(random_bytes(4));
        mkdir($static);
        file_put_contents($static . '/styleguide.yaml', "bootstrap:\n  templates_path: .\n  static_path: .\n  base_url: /\n");

        $kernel = new StyleguideKernel('prod', false, $static);
        $this->cacheRoots[] = \dirname($kernel->getCacheDir());
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('bootstrap.base_url');
            $kernel->boot();
        } finally {
            unlink($static . '/styleguide.yaml');
            rmdir($static);
        }
    }

    #[Test]
    public function the_project_dir_is_the_parent_of_the_static_dir(): void
    {
        $kernel = $this->kernel('prod', false);

        self::assertSame(\dirname(self::STATIC_DIR), $kernel->getProjectDir());
        self::assertSame(self::STATIC_DIR, $kernel->getStaticDir());
    }

    #[Test]
    public function a_subclass_adds_routes_and_services_through_the_hooks(): void
    {
        $kernel = $this->kernel('prod', false, ProjectKernel::class);

        $response = $kernel->handle(Request::create('/project-hook'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('configured by the project', $response->getContent());

        self::assertInstanceOf(ProjectBundle::class, $kernel->getBundle('ProjectBundle'));

        // And the catalogue is still there.
        self::assertSame(200, $kernel->handle(Request::create('/styleguide/'))->getStatusCode());
    }

    /**
     * A cache directory with an old file in it, in a temp directory of its own.
     */
    private function openCacheDirectory(int $mode): string
    {
        $temp = sys_get_temp_dir() . '/sg-kernel-temp-' . bin2hex(random_bytes(4));
        $this->cacheRoots[] = $temp;
        $dir = $temp . '/styleguide-kernel-' . posix_geteuid();
        mkdir($dir . '/old/prod', 0o755, true);
        file_put_contents($dir . '/old/prod/old.php', '<?php');
        chmod($dir, $mode);

        $this->errorLog = $temp . '/error.log';
        ini_set('error_log', $this->errorLog);

        return $dir;
    }

    private function kernelIn(string $temp): TempDirKernel
    {
        $kernel = new TempDirKernel('prod', false, self::STATIC_DIR);
        $kernel->temp = $temp;

        return $kernel;
    }

    private function assertRefused(string $dir): void
    {
        try {
            $this->kernelIn(\dirname($dir))->getCacheDir();
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('refusing the cache directory ' . $dir, $e->getMessage());

            return;
        }

        self::fail('The directory was accepted.');
    }

    private static function mode(string $path): int
    {
        clearstatcache(true, $path);

        return (int) fileperms($path) & 0o777;
    }

    /**
     * @param class-string<StyleguideKernel> $class
     */
    private function kernel(string $environment, bool $debug, string $class = StyleguideKernel::class): StyleguideKernel
    {
        $kernel = new $class($environment, $debug, self::STATIC_DIR);
        $this->cacheRoots[] = \dirname($kernel->getCacheDir());

        return $kernel;
    }

    /**
     * An empty temp directory for one test, removed after it.
     */
    private function tempRoot(): string
    {
        $temp = sys_get_temp_dir() . '/sg-kernel-temp-' . bin2hex(random_bytes(4));
        mkdir($temp, 0o700);
        $this->cacheRoots[] = $temp;

        return $temp;
    }

    /**
     * One production request in a PHP process of its own. A process that
     * booted the container keeps its classes in memory, so only a new one
     * notices that a file is gone.
     *
     * @return array{status: int, container: string, files: list<string>} the status, the container's main
     *                                                                    file, and the cache files the request loaded
     */
    private static function requestInNewProcess(string $temp): array
    {
        $code = <<<'PHP'
            require $argv[1];
            $kernel = new Parisek\Styleguide\Bridge\Symfony\StyleguideKernel('prod', false, $argv[2]);
            $response = $kernel->handle(Symfony\Component\HttpFoundation\Request::create('/styleguide/'));
            $cache = realpath($kernel->getCacheDir());
            $loaded = array_filter(get_included_files(), static fn(string $file): bool => str_starts_with($file, $cache));
            echo json_encode([
                'status' => $response->getStatusCode(),
                'container' => glob($cache . '/*Container.php')[0],
                'files' => array_values($loaded),
            ]);
            PHP;
        $process = proc_open(
            [
                \PHP_BINARY, '-d', 'sys_temp_dir=' . $temp, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-r', $code, '--',
                \dirname(__DIR__, 3) . '/vendor/autoload.php', self::STATIC_DIR,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);

        return json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * Reads a cache directory in a child process, with open_basedir set to the
     * repository and the temp root. A link inside the directory that points
     * outside the temp root is then outside the allowed paths, the case that
     * makes a stat warn. display_errors is on, so an unsuppressed warning lands
     * in stdout the way it would reach a browser. Returns that stdout.
     */
    private function closesInNewProcess(string $temp): string
    {
        $repo = \dirname(__DIR__, 3);
        $basedir = realpath($repo) . \PATH_SEPARATOR . realpath($temp);
        $code = <<<'PHP'
            require $argv[1];
            $kernel = new class ($argv[2], $argv[3]) extends Parisek\Styleguide\Bridge\Symfony\StyleguideKernel {
                public function __construct(string $static, private string $root)
                {
                    parent::__construct('prod', false, $static);
                }

                protected function tempDir(): string
                {
                    return $this->root;
                }

                protected function cacheVersion(): string
                {
                    return 'leak';
                }
            };
            $kernel->getCacheDir();
            echo 'closed';
            PHP;
        $process = proc_open(
            [
                \PHP_BINARY, '-d', 'open_basedir=' . $basedir, '-d', 'display_errors=1', '-d', 'log_errors=0', '-r', $code, '--',
                $repo . '/vendor/autoload.php', self::STATIC_DIR, $temp,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);

        return $output;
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
            is_dir($path) && !is_link($path) ? self::removeDirectory($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}

/**
 * A kernel pointed at a temp directory the test controls.
 */
final class TempDirKernel extends StyleguideKernel
{
    public string $temp = '';

    public string $version = '';

    protected function tempDir(): string
    {
        return $this->temp;
    }

    protected function cacheVersion(): string
    {
        return $this->version;
    }
}

/**
 * A kernel of a project that keeps its cache where it wants.
 */
final class OwnCacheKernel extends StyleguideKernel
{
    public string $dir = '';

    public function getCacheDir(): string
    {
        return $this->dir;
    }
}

/**
 * Loses a file of its container once, before Symfony has written the last one.
 */
final class LosingKernel extends StyleguideKernel
{
    public string $temp = '';

    public bool $lost = false;

    protected function tempDir(): string
    {
        return $this->temp;
    }

    protected function getContainerBuilder(): ContainerBuilder
    {
        // Symfony asks for the resources between the last service file and the
        // main file.
        $container = new class ($this->lose(...)) extends ContainerBuilder {
            public function __construct(private readonly \Closure $lose)
            {
                parent::__construct();
            }

            public function getResources(): array
            {
                ($this->lose)();

                return parent::getResources();
            }
        };
        $container->getParameterBag()->add($this->getKernelParameters());

        return $container;
    }

    private function lose(): void
    {
        $file = glob($this->getCacheDir() . '/Container*/getStyleguideControllerService.php')[0] ?? null;
        if (!$this->lost && $file !== null) {
            $this->lost = unlink($file);
        }
    }
}

/**
 * The same cache key for a service and a route that get a new name.
 */
final class RenamingKernel extends StyleguideKernel
{
    public string $temp = '';

    public string $name = 'old_name';

    protected function tempDir(): string
    {
        return $this->temp;
    }

    protected function configureProject(ContainerConfigurator $container): void
    {
        $container->services()
            ->set($this->name, OwnPathController::class)
            ->args([new Reference('router'), $this->name])
            ->public()
            ->tag('controller.service_arguments');
    }

    protected function configureProjectRoutes(RoutingConfigurator $routes): void
    {
        $routes->add($this->name, '/hook')->controller($this->name);
    }
}

final class OwnPathController
{
    public function __construct(private readonly UrlGeneratorInterface $urls, private readonly string $route) {}

    public function __invoke(): Response
    {
        return new Response($this->urls->generate($this->route));
    }
}

/**
 * A project kernel, the shape a front controller declares when it needs more.
 */
final class ProjectKernel extends StyleguideKernel
{
    protected function projectBundles(): iterable
    {
        yield new ProjectBundle();
    }

    protected function configureProject(ContainerConfigurator $container): void
    {
        $container->parameters()->set('project.greeting', 'configured by the project');
        $container->services()
            ->set(ProjectHookController::class)
            ->args(['%project.greeting%'])
            ->public()
            ->tag('controller.service_arguments');
    }

    protected function configureProjectRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('project_hook', '/project-hook')->controller(ProjectHookController::class);
    }
}

final class ProjectHookController
{
    public function __construct(private readonly string $greeting) {}

    public function __invoke(): Response
    {
        return new Response($this->greeting);
    }
}

final class ProjectBundle extends Bundle {}
