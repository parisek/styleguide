<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests\Bridge\Symfony;

use Parisek\Styleguide\Bridge\Symfony\FrontController;
use Parisek\Styleguide\Bridge\Symfony\StyleguideKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;

final class FrontControllerTest extends TestCase
{
    private const STATIC_DIR = __DIR__ . '/../../fixtures/bundle';

    private const ASSET_DIR = __DIR__ . '/../../fixtures/front-controller/static';

    /**
     * @return iterable<string, array{array<string, string|bool>, array<string, string>, array<string, string>, string, bool}>
     */
    public static function environments(): iterable
    {
        // The case every deployed WordPress and Drupal site is in.
        yield 'nothing set: production, no debug' => [[], [], [], 'prod', false];
        yield 'DDEV: development with debug' => [[], [], ['IS_DDEV_PROJECT' => 'true'], 'dev', true];
        yield 'APP_ENV wins over DDEV' => [['APP_ENV' => 'prod'], [], ['IS_DDEV_PROJECT' => 'true'], 'prod', false];
        yield 'APP_ENV=dev' => [['APP_ENV' => 'dev'], [], [], 'dev', true];
        yield 'APP_DEBUG=0 turns debug off' => [['APP_ENV' => 'dev', 'APP_DEBUG' => '0'], [], [], 'dev', false];
        yield 'prod never debugs' => [['APP_ENV' => 'prod', 'APP_DEBUG' => '1'], [], [], 'prod', false];
        yield 'production never debugs' => [['APP_ENV' => 'production', 'APP_DEBUG' => '1'], [], [], 'production', false];
        yield 'production in capitals never debugs' => [['APP_ENV' => 'PROD', 'APP_DEBUG' => '1'], [], [], 'PROD', false];
        yield 'APP_ENV=test' => [['APP_ENV' => 'test'], [], [], 'test', true];
        yield 'another environment has no debug by default' => [['APP_ENV' => 'staging'], [], [], 'staging', false];
        foreach (['1', 'true', 'TRUE', 'on', 'yes'] as $on) {
            yield 'another environment asks with APP_DEBUG=' . $on => [['APP_ENV' => 'staging', 'APP_DEBUG' => $on], [], [], 'staging', true];
        }
        foreach (['false', 'False', 'off', 'no', '', ' ', 'flase'] as $off) {
            yield 'APP_DEBUG="' . $off . '" turns debug off' => [['APP_ENV' => 'dev', 'APP_DEBUG' => $off], [], [], 'dev', false];
        }
        yield 'APP_DEBUG=false turns debug off under DDEV' => [[], [], ['IS_DDEV_PROJECT' => 'true', 'APP_DEBUG' => 'false'], 'dev', false];
        yield 'a boolean false in $_SERVER is a value' => [['APP_ENV' => 'dev', 'APP_DEBUG' => false], [], ['APP_DEBUG' => '1'], 'dev', false];
        yield 'APP_DEBUG from $_ENV' => [['APP_ENV' => 'dev'], ['APP_DEBUG' => 'off'], [], 'dev', false];
        yield 'empty APP_ENV reads as unset' => [['APP_ENV' => ''], [], [], 'prod', false];
        // PHP's built-in server leaves process variables out of $_SERVER.
        yield 'getenv() only' => [[], [], ['APP_ENV' => 'dev'], 'dev', true];
        yield '$_ENV only' => [[], ['APP_ENV' => 'dev'], [], 'dev', true];
        yield '$_SERVER before $_ENV' => [['APP_ENV' => 'prod'], ['APP_ENV' => 'dev'], [], 'prod', false];
        yield 'IS_DDEV_PROJECT other than true' => [[], [], ['IS_DDEV_PROJECT' => '1'], 'prod', false];
    }

    /**
     * @param array<string, string|bool> $server
     * @param array<string, string>      $env
     * @param array<string, string>      $process
     */
    #[Test]
    #[DataProvider('environments')]
    public function it_resolves_the_environment(array $server, array $env, array $process, string $environment, bool $debug): void
    {
        $getenv = static fn(string $name): string|false => $process[$name] ?? false;

        self::assertSame([$environment, $debug], FrontController::resolveEnvironment($server, $env, $getenv));
    }

    #[Test]
    public function the_built_in_server_gets_an_asset_back(): void
    {
        self::assertTrue(self::served('/dist/css/style.css'));
        self::assertTrue(self::served('/dist/css/style.css?v=1'));
        self::assertTrue(self::served('/images/anim.json'));
    }

    #[Test]
    public function only_the_built_in_server_gets_a_file_back(): void
    {
        self::assertFalse(FrontController::isBuiltInServerFile(self::ASSET_DIR, '/dist/css/style.css', 'fpm-fcgi'));
    }

    #[Test]
    public function routes_and_directories_go_to_the_kernel(): void
    {
        self::assertFalse(self::served('/'));
        self::assertFalse(self::served('/styleguide/'));
        self::assertFalse(self::served('/dist'));
        self::assertFalse(self::served('/missing.css'));
    }

    #[Test]
    public function configuration_and_source_are_never_sent(): void
    {
        // styleguide.yaml is the catalogue's configuration; a PHP file would
        // be executed by the built-in server, not sent.
        self::assertFalse(self::served('/styleguide.yaml'));
        self::assertFalse(self::served('/script.php'));
        self::assertFalse(self::served('/composer.json'));
        self::assertFalse(self::served('/.env'));
        self::assertFalse(self::served('/.hidden/a.css'));
        self::assertFalse(self::served('/vendor/pkg/a.css'));
        self::assertFalse(self::served('/node_modules/pkg/a.js'));
        // A case-insensitive filesystem resolves these to the denied ones.
        self::assertFalse(self::served('/VENDOR/pkg/a.css'));
        self::assertFalse(self::served('/Node_Modules/pkg/a.js'));
        self::assertFalse(self::served('/Composer.JSON'));
    }

    #[Test]
    public function a_file_outside_the_static_dir_goes_to_the_kernel(): void
    {
        self::assertFalse(self::served('/../../bundle/styleguide.yaml'));
        self::assertFalse(self::served('/%2e%2e/%2e%2e/templates/component/sample/sample.twig'));
    }

    #[Test]
    public function a_symlink_cannot_hide_a_denied_segment(): void
    {
        $static = sys_get_temp_dir() . '/sg-front-' . bin2hex(random_bytes(4));
        mkdir($static . '/dist', 0o700, true);
        file_put_contents($static . '/dist/app.js', '');
        symlink($static . '/dist', $static . '/vendor');
        symlink($static . '/dist', $static . '/.hidden');

        try {
            self::assertTrue(FrontController::isBuiltInServerFile($static, '/dist/app.js', 'cli-server'));
            self::assertFalse(FrontController::isBuiltInServerFile($static, '/vendor/app.js', 'cli-server'));
            self::assertFalse(FrontController::isBuiltInServerFile($static, '/.hidden/app.js', 'cli-server'));
        } finally {
            @unlink($static . '/vendor');
            @unlink($static . '/.hidden');
            @unlink($static . '/dist/app.js');
            @rmdir($static . '/dist');
            @rmdir($static);
        }
    }

    #[Test]
    public function a_nul_byte_goes_to_the_kernel_instead_of_throwing(): void
    {
        self::assertFalse(self::served('/dist/css/style.css%00'));
    }

    private static function served(string $uri): bool
    {
        return FrontController::isBuiltInServerFile(self::ASSET_DIR, $uri, 'cli-server');
    }

    #[Test]
    public function a_kernel_class_must_extend_the_styleguide_kernel(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        /** @phpstan-ignore argument.type (the refusal is what is under test) */
        FrontController::run(self::STATIC_DIR, \stdClass::class);
    }

    #[Test]
    public function a_directory_without_styleguide_yaml_gets_a_plain_answer(): void
    {
        $logFile = (string) tempnam(sys_get_temp_dir(), 'sg-log-');
        $log = ini_set('error_log', $logFile);
        ob_start();
        try {
            FrontController::run(sys_get_temp_dir());
        } finally {
            $body = (string) ob_get_clean();
            ini_set('error_log', (string) $log);
        }
        $logged = (string) file_get_contents($logFile);
        unlink($logFile);

        // The visitor learns what is wrong, not where the site lives.
        self::assertStringContainsString('no styleguide.yaml', $body);
        self::assertStringNotContainsString(sys_get_temp_dir(), $body);
        // The log carries the directory.
        self::assertStringContainsString(sys_get_temp_dir(), $logged);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusableCacheDirectories(): iterable
    {
        yield 'refused' => ['link', 'refusing the cache directory'];
        yield 'not writable' => ['blocked directory', 'cannot write to the cache directory'];
        yield 'the container cannot be written' => ['blocked container', 'cannot write the container to'];
    }

    /**
     * In its own process: the status can be read only before output is sent.
     *
     * Every obstacle stops root too, which ignores a mode such as 0500: a link,
     * a file where a directory must be, a directory where a file must be.
     *
     * Symfony turns its own warnings off while it tries the cache. PHPUnit's
     * error handler would count them.
     */
    #[Test]
    #[WithoutErrorHandler]
    #[RunInSeparateProcess]
    #[DataProvider('unusableCacheDirectories')]
    public function an_unusable_cache_directory_gets_a_plain_answer_without_the_path(string $obstacle, string $reason): void
    {
        [$body, $logged, $private] = $this->runWithObstacle($obstacle);

        self::assertSame(500, http_response_code());
        self::assertSame(
            'The styleguide cannot use its cache directory. The server log names the directory and the reason.',
            $body,
        );
        self::assertStringContainsString($reason, $logged);
        self::assertStringContainsString($private, $logged);
    }

    #[Test]
    #[WithoutErrorHandler]
    #[RunInSeparateProcess]
    public function a_warning_reaches_the_log_and_not_the_page(): void
    {
        ini_set('display_errors', '1');

        [$body, $logged, $private] = $this->runWithObstacle('warning');

        self::assertStringStartsWith('<!doctype html>', strtolower($body));
        self::assertStringNotContainsString($private, $body);
        self::assertStringContainsString($private, $logged);
    }

    /**
     * An exception that run() does not catch: PHP must not print it.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function display_errors_is_off_before_the_first_check(): void
    {
        $_SERVER['APP_ENV'] = 'prod';
        ini_set('display_errors', '1');

        try {
            /** @phpstan-ignore argument.type (the refusal is what is under test) */
            FrontController::run(self::STATIC_DIR, \stdClass::class);
            self::fail('The kernel class was not refused.');
        } catch (\InvalidArgumentException) {
            self::assertSame('0', ini_get('display_errors'));
        }
    }

    /**
     * In a child process: only the command line can disable a function.
     */
    #[Test]
    public function a_host_without_ini_set_still_serves_the_catalogue(): void
    {
        $temp = sys_get_temp_dir() . '/sg-no-ini-set-' . bin2hex(random_bytes(4));
        mkdir($temp, 0o700);
        $code = sprintf(
            'require %s; $_SERVER["APP_ENV"] = "prod"; $_SERVER["REQUEST_URI"] = "/styleguide/"; %s::run(%s); fwrite(STDERR, "status " . http_response_code());',
            var_export(\dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            FrontController::class,
            var_export(self::STATIC_DIR, true),
        );

        try {
            $process = proc_open(
                [\PHP_BINARY, '-d', 'disable_functions=ini_set', '-d', 'sys_temp_dir=' . $temp, '-r', $code],
                [1 => ['pipe', 'w'], 2 => ['file', $temp . '/stderr', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            $body = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $status = proc_close($process);
            $errors = (string) file_get_contents($temp . '/stderr');
        } finally {
            (new Filesystem())->remove($temp);
        }

        self::assertSame(0, $status, $body . $errors);
        self::assertStringContainsString('status 200', $errors);
        self::assertStringStartsWith('<!doctype html>', strtolower($body));
    }

    /**
     * In debug Symfony turns a PHP warning into an exception, and open_basedir
     * answers with a warning. In a child process: it cannot be taken back.
     */
    #[Test]
    public function debug_answers_plainly_when_open_basedir_hides_the_cache_directory(): void
    {
        $hidden = sys_get_temp_dir() . '/sg-hidden-' . bin2hex(random_bytes(4));
        mkdir($hidden, 0o700);
        $package = \dirname(__DIR__, 3);
        // Not the whole package: the temp directory can be inside it.
        $allowed = implode(\PATH_SEPARATOR, array_map(
            static fn(string $name): string => $package . '/' . $name . '/',
            ['dist', 'src', 'templates', 'tests', 'vendor'],
        ));
        $code = 'require $argv[1] . "/vendor/autoload.php";'
            . '$_SERVER = ["APP_ENV" => "dev", "APP_DEBUG" => "1", "REQUEST_URI" => "/styleguide/", "STYLEGUIDE_CACHE_DIR" => $argv[3]] + $_SERVER;'
            . FrontController::class . '::run($argv[2]);'
            . 'echo "|", http_response_code();';

        try {
            $process = proc_open(
                [\PHP_BINARY, '-d', 'open_basedir=' . $allowed, '-d', 'log_errors=1', '-d', 'error_log=', '-d', 'display_errors=1', '-r', $code, '--', $package, self::STATIC_DIR, $hidden],
                [1 => ['pipe', 'w'], 2 => ['file', $hidden . '/stderr', 'w']],
                $pipes,
                // On macOS Symfony's class loader changes back to the working
                // directory, so open_basedir must allow it.
                $package . '/tests',
            );
            self::assertIsResource($process);
            $body = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($process);
            $logged = (string) file_get_contents($hidden . '/stderr');
        } finally {
            (new Filesystem())->remove($hidden);
        }

        self::assertSame(
            'The styleguide cannot use its cache directory. The server log names the directory and the reason.|500',
            $body,
        );
        self::assertStringContainsString($hidden, $logged);
    }

    #[Test]
    #[RunInSeparateProcess]
    public function debug_leaves_display_errors_to_symfony(): void
    {
        $_SERVER['APP_ENV'] = 'dev';
        $_SERVER['APP_DEBUG'] = '1';
        ini_set('display_errors', '1');

        try {
            /** @phpstan-ignore argument.type (the refusal is what is under test) */
            FrontController::run(self::STATIC_DIR, \stdClass::class);
            self::fail('The kernel class was not refused.');
        } catch (\InvalidArgumentException) {
            self::assertSame('1', ini_get('display_errors'));
        }
    }

    /**
     * @return array{string, string, string} the body, the log and the private cache directory
     */
    private function runWithObstacle(string $obstacle): array
    {
        $_SERVER['APP_ENV'] = 'prod';
        $_SERVER['REQUEST_URI'] = '/styleguide/';

        $temp = sys_get_temp_dir() . '/sg-refused-' . bin2hex(random_bytes(4));
        mkdir($temp, 0o700);
        $private = $temp . '/styleguide-kernel-' . fileowner($temp);
        UnusableCacheKernel::$temp = $temp;
        $cache = $private;
        if ($obstacle !== 'link') {
            $cache = (new UnusableCacheKernel('prod', false, self::STATIC_DIR))->getCacheDir();
        }
        match ($obstacle) {
            'link' => mkdir($temp . '/target', 0o700) && symlink($temp . '/target', $private),
            'blocked directory' => touch(\dirname($cache)),
            'blocked container' => mkdir($cache . '/UnusableCacheContainer.php/in-the-way', 0o700, true),
            'warning' => UnusableCacheKernel::$warning = 'a warning that names ' . $private,
        };

        $logFile = $temp . '/log';
        ini_set('log_errors', '1');
        ini_set('error_log', $logFile);
        ob_start();
        try {
            FrontController::run(self::STATIC_DIR, UnusableCacheKernel::class);
        } finally {
            $body = (string) ob_get_clean();
            $logged = (string) @file_get_contents($logFile);
            (new Filesystem())->remove($temp);
        }

        return [$body, $logged, $private];
    }
}

final class UnusableCacheKernel extends StyleguideKernel
{
    public static string $temp = '';

    public static string $warning = '';

    protected function tempDir(): string
    {
        return self::$temp;
    }

    protected function configureProject(ContainerConfigurator $container): void
    {
        if (self::$warning !== '') {
            trigger_error(self::$warning, \E_USER_WARNING);
        }
    }

    protected function getContainerClass(): string
    {
        return 'UnusableCacheContainer';
    }
}
