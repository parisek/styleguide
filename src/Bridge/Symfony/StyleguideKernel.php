<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Bridge\Symfony;

use Composer\Autoload\ClassLoader;
use Parisek\Styleguide\Bridge\Symfony\DependencyInjection\StyleguideExtension;
use Parisek\Styleguide\Bridge\Symfony\EventListener\ToolbarOutOfPreviewsListener;
use Symfony\Bundle\DebugBundle\DebugBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Bundle\WebProfilerBundle\WebProfilerBundle;
use Symfony\Component\Config\ConfigCache;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A micro-kernel that serves the catalogue from a project's front controller.
 *
 * The third way to serve the catalogue, beside the library's
 * `Styleguide::run()` and the bundle in a full Symfony application. It is the
 * bundle, plus the kernel a project without an application would otherwise
 * copy into every front controller. Start it through `FrontController::run()`.
 *
 * Not final. A project that needs more of Symfony subclasses it — in the front
 * controller itself, so a deployment stays one file — and fills the three
 * `project*` hooks. The hooks are the supported surface; overriding anything
 * else is possible and is on the project.
 *
 * @api
 */
class StyleguideKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * The mode of a cache directory while it is emptied: the group can read the
     * names in it and gets no further. That bit is there so that every kernel,
     * one from an older version too, still takes the directory for an open one.
     */
    private const EMPTYING = 0o740;

    /**
     * The environment variable that moves the cache out of the system temp
     * directory. Read from `$_SERVER`, `$_ENV` and `getenv()`, as `APP_ENV` is.
     */
    private const CACHE_DIR_VARIABLE = 'STYLEGUIDE_CACHE_DIR';

    private readonly string $staticDir;

    private ?string $cacheDir = null;

    /**
     * @param string $staticDir the directory that holds `styleguide.yaml`,
     *                          usually the front controller's `__DIR__`
     */
    public function __construct(string $environment, bool $debug, string $staticDir)
    {
        // The environment becomes a path segment of the cache directory.
        if (preg_match('/^[A-Za-z0-9_-]+$/', $environment) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'StyleguideKernel: the environment must match [A-Za-z0-9_-]+, got "%s".',
                $environment,
            ));
        }

        $this->staticDir = rtrim($staticDir, '/\\');

        parent::__construct($environment, $debug);
    }

    /**
     * @return iterable<BundleInterface>
     */
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new StyleguideBundle();

        if ($this->profilerAvailable()) {
            // TwigBundle is here for the profiler, not the catalogue. The
            // profiler renders its own pages with Twig and needs a `twig`
            // service; the catalogue builds and owns its own Environment.
            yield new TwigBundle();
            yield new WebProfilerBundle();
        }

        if ($this->isDebug() && class_exists(DebugBundle::class)) {
            yield new DebugBundle();
        }

        yield from $this->projectBundles();
    }

    /**
     * The directory above the static directory: the theme root.
     */
    public function getProjectDir(): string
    {
        return \dirname($this->staticDir);
    }

    public function getStaticDir(): string
    {
        return $this->staticDir;
    }

    /**
     * Outside the project, for two reasons.
     *
     * The static directory is usually the document root, so a cache directory
     * inside the project can end up on the public web — the compiled container
     * and, with the profiler on, stored request data. And a writable `var/`
     * is one more thing every deployment has to provision; the system temp
     * directory already exists and is writable. A host that cleans or opens
     * its temp directory names another one in `STYLEGUIDE_CACHE_DIR`.
     *
     * The key covers the static directory, the kernel class, the contents of
     * the kernel's own file, of styleguide.yaml (it decides the mount the
     * routes are compiled for) and of Composer's installed.php. A production kernel never checks its container
     * for freshness, so a key without the last two would keep serving the
     * container compiled before a `composer update` or an edit to a subclass
     * in the front controller — until someone cleared the temp directory.
     *
     * The temp directory is shared, so everything lives under a directory
     * private to the current user (see privateTempDir()). The container is PHP
     * the kernel includes; another local user who could write it could run
     * code as the web server.
     *
     * Debug has its own directory. A debug kernel registers the profiler and
     * its routes, and a non-debug kernel never checks cached routes for
     * freshness, so a shared directory would keep serving `/_profiler` after
     * `APP_DEBUG=0`.
     */
    public function getCacheDir(): string
    {
        return $this->cacheDir ??= self::privateTempDir($this->tempDir()) . '/' . $this->cacheKey()
            . '/' . $this->environment . ($this->debug ? '-debug' : '');
    }

    /**
     * The compiled container goes here. Symfony's kernel trait takes the
     * directory from `APP_BUILD_DIR`, past the checks and the key of
     * getCacheDir(). A host sets that variable for its own application: this
     * kernel would share one container between catalogues, and include PHP from
     * a directory that nobody checked.
     */
    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    /**
     * The same for `APP_SHARE_DIR`, which Symfony reads since 7.4. The
     * application cache pool lives here.
     */
    public function getShareDir(): ?string
    {
        return $this->getCacheDir();
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    /**
     * Extra bundles for this project. Registered after the kernel's own.
     *
     * @return iterable<BundleInterface>
     */
    protected function projectBundles(): iterable
    {
        return [];
    }

    /**
     * Extra services and bundle configuration for this project. Runs after the
     * kernel's own configuration, so it can extend or override it.
     */
    protected function configureProject(ContainerConfigurator $container): void {}

    /**
     * Extra routes for this project. The catalogue owns `/styleguide`, and the
     * profiler `/_wdt` and `/_profiler` in debug.
     */
    protected function configureProjectRoutes(RoutingConfigurator $routes): void {}

    /**
     * Part of the cache key, for what the key cannot see.
     *
     * The key already follows this kernel's own file and the Composer
     * install. A hook that imports other project files — a services file, a
     * routes file — needs those in the key too, or production keeps the
     * container compiled from their previous version. Return a fingerprint
     * of them, or a deployment id.
     */
    protected function cacheVersion(): string
    {
        return '';
    }

    /**
     * Protected, not private: MicroKernelTrait calls it through reflection,
     * which static analysis cannot see.
     */
    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            // Required by FrameworkBundle, used for CSRF tokens and signed
            // URIs. The catalogue has neither: no forms, no session, no user.
            // Derived from the project path so it is stable per install and
            // there is nothing to provision. A project that adds something
            // that signs sets a real secret in configureProject().
            'secret' => hash('xxh128', $this->getProjectDir()),
            'http_method_override' => false,
            // Stateless. The SPA's theme cookie is read by the catalogue
            // directly, not through a Symfony session.
            'session' => ['enabled' => false],
            'php_errors' => ['log' => true],
        ]);

        $container->extension('styleguide', [
            'config' => $this->staticDir . '/styleguide.yaml',
        ]);

        if ($this->profilerAvailable()) {
            $container->extension('framework', ['profiler' => ['only_exceptions' => false]]);
            $container->extension('web_profiler', [
                'toolbar' => true,
                'intercept_redirects' => false,
            ]);
            $container->services()
                ->set(ToolbarOutOfPreviewsListener::class)
                ->args(['%' . StyleguideExtension::BASE_URL_PARAMETER . '%'])
                ->tag('kernel.event_listener', [
                    'event' => 'kernel.response',
                    'priority' => ToolbarOutOfPreviewsListener::priority(),
                ]);
        }

        $this->configureProject($container);
    }

    /**
     * Protected for the same reason as configureContainer().
     */
    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        // Resolved through the bundle, not through the project directory:
        // vendor/ is at the project root in one layout, beside the theme in
        // another, and under the static directory in a third.
        $routes->import('@StyleguideBundle/Resources/config/routes.php', 'php');

        if ($this->profilerAvailable()) {
            // Registering the bundle is not enough. Without these routes the
            // toolbar's template cannot generate `_wdt_stylesheet`, and every
            // HTML page answers 500 — while booting the kernel and dumping the
            // router both report a healthy application.
            $routes->import($this->profilerRoutes('wdt'))->prefix('/_wdt');
            $routes->import($this->profilerRoutes('profiler'))->prefix('/_profiler');
        }

        $this->configureProjectRoutes($routes);
    }

    /**
     * Symfony checks the same, and throws a plain RuntimeException that nothing
     * can tell from an error in the project's own configuration.
     *
     * @internal
     */
    protected function buildContainer(): ContainerBuilder
    {
        $dir = $this->getCacheDir();
        if ((!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) || !is_writable($dir)) {
            throw new CacheDirectoryException(sprintf('StyleguideKernel: cannot write to the cache directory %s.', $dir));
        }

        // Not for a subclass that names a cache directory of its own: then the
        // temp directory does not matter, and asking for it could even throw.
        if ($this->cacheDir !== null && str_starts_with($dir, $this->cacheDir)) {
            $this->reportUncheckedTempDir();
        }

        return parent::buildContainer();
    }

    /**
     * Writes one line to the PHP error log for a temp directory that the kernel
     * accepts and cannot vouch for. Such hosts are common and worked before, so
     * the catalogue keeps working. Here and not in getCacheDir(), because a
     * container is built once and requests are many.
     */
    private function reportUncheckedTempDir(): void
    {
        // Windows has no such mode, and shows 0777 for every directory.
        if (\PHP_OS_FAMILY === 'Windows') {
            return;
        }

        $tempDir = $this->tempDir();
        $uid = self::effectiveUid($tempDir);
        $real = @realpath($tempDir) ?: $tempDir;
        $reasons = [];

        if (@fileperms($tempDir) === false) {
            $reasons[] = 'PHP cannot read its mode, perhaps because of open_basedir';
        } elseif (!self::staysInPlace(self::privateDirectory($tempDir, $uid), $uid)) {
            $reasons[] = 'its group or its owner can replace the cache';
        }

        // Both ways down: a link on the way can be replaced too.
        $above = [];
        foreach (array_unique([rtrim($tempDir, '/'), $real]) as $path) {
            while ($path !== \dirname($path)) {
                $path = \dirname($path);
                $above[$path] = @fileperms($path);
            }
        }
        foreach ($above as $path => $mode) {
            if ($mode !== false && ($mode & 0o1002) === 0o002) {
                $reasons[] = sprintf('everybody can write to %s, which has no sticky bit', $path);
            }
        }

        foreach ($this->servedDirectories() as $served) {
            // "/" says nothing: a server in a chroot sets it, for example.
            if (rtrim($served, '/') !== '' && self::isInside($real, $served)) {
                $reasons[] = sprintf('it is inside %s, which the web server serves', $served);
            }
        }

        if ($reasons !== []) {
            error_log(sprintf(
                'StyleguideKernel: the cache is in %s, which is not safe on a shared host: %s. Name a directory in %s that nobody else can replace.',
                $tempDir,
                implode('; ', $reasons),
                self::CACHE_DIR_VARIABLE,
            ));
        }
    }

    /**
     * @return list<string>
     */
    private function servedDirectories(): array
    {
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;

        return array_values(array_unique(array_filter(
            [$this->staticDir, \is_string($documentRoot) ? $documentRoot : ''],
            static fn(string $dir): bool => $dir !== '',
        )));
    }

    /**
     * Makes a container that lost a file count as no container.
     *
     * Many hosts clean the temp directory by age, file by file: what a request
     * read lately stays, the rest goes. A production kernel loads its container
     * without a check. When a file that every request needs is gone, every
     * request is a 500 until someone deletes the cache by hand.
     *
     * Symfony builds the container again when the main file returns no object.
     * It does that itself, under its own lock, when the class file is gone.
     * Here the main file looks for every other file of the container too. So a
     * lost file always means a new build, and a build needs a cache directory
     * that it can write to.
     *
     * The names come from the directory. A file that went away while Symfony
     * still wrote the others is not there any more, so Symfony's preload file
     * adds the names it has. Those are the files that pages normally load. A
     * service with the tag container.no_preload is not among them.
     *
     * The compiled routes go with the old container. They name its services,
     * and a production kernel never checks them again.
     *
     * @internal
     */
    protected function dumpContainer(ConfigCache $cache, ContainerBuilder $container, string $class, string $baseClass): void
    {
        try {
            $this->dumpGuardedContainer($cache, $container, $class, $baseClass);
        } catch (IOException $e) {
            // A full disk, for example.
            throw new CacheDirectoryException(
                sprintf('StyleguideKernel: cannot write the container to %s: %s', \dirname($cache->getPath()), $e->getMessage()),
                previous: $e,
            );
        }
    }

    private function dumpGuardedContainer(ConfigCache $cache, ContainerBuilder $container, string $class, string $baseClass): void
    {
        parent::dumpContainer($cache, $container, $class, $baseClass);

        $dir = \dirname($cache->getPath());
        @unlink($dir . '/url_matching_routes.php');
        @unlink($dir . '/url_generating_routes.php');

        $code = (string) @file_get_contents($cache->getPath());
        if (preg_match('#/(Container\w+)/#', $code, $match) !== 1) {
            return;
        }

        $files = [];
        foreach (@scandir($dir . '/' . $match[1]) ?: [] as $name) {
            if (str_ends_with($name, '.php')) {
                $files[] = '/' . $match[1] . '/' . $name;
            }
        }

        $preload = (string) @file_get_contents($dir . '/' . $class . '.preload.php');
        preg_match_all('#/' . $match[1] . '/[\w-]+\.php#', $preload, $named);
        $files = array_values(array_unique([...$files, ...$named[0]]));

        $check = "\n\n// Added by StyleguideKernel::dumpContainer().\n"
            . 'if (array_filter(' . var_export($files, true) . ', static fn(string $file): bool => !is_file(__DIR__ . $file)) !== []) {'
            . "\n    return;\n}";
        $cache->write(substr_replace($code, $check, \strlen('<?php'), 0));
    }

    /**
     * The profiler is a debug tool and stays one: it stores every request it
     * sees and serves them back from `/_profiler`. It runs only in debug, and
     * only where the project installed it, which is `require-dev`.
     */
    private function profilerAvailable(): bool
    {
        return $this->isDebug()
            && class_exists(WebProfilerBundle::class)
            && class_exists(TwigBundle::class);
    }

    /**
     * The PHP route file where the installed profiler ships one, the XML one
     * otherwise. Symfony is phasing XML configuration out; older releases ship
     * only XML.
     */
    private function profilerRoutes(string $name): string
    {
        $dir = \dirname((string) (new \ReflectionClass(WebProfilerBundle::class))->getFileName())
            . '/Resources/config/routing/';

        foreach (['php', 'xml'] as $extension) {
            if (is_file($dir . $name . '.' . $extension)) {
                return '@WebProfilerBundle/Resources/config/routing/' . $name . '.' . $extension;
            }
        }

        throw new \LogicException(sprintf(
            'The installed WebProfilerBundle ships no "%s" route file in %s. Remove '
            . 'symfony/web-profiler-bundle, or report this with its version.',
            $name,
            $dir,
        ));
    }

    /**
     * `<temp>/styleguide-kernel-<uid>`, mode 0700, owned by the current user.
     *
     * Created on first use. An existing one is refused, not repaired, when it
     * is a symlink, belongs to someone else, or can be written to by group or
     * others: another user got there first, and nothing inside can be trusted.
     *
     * One that others can only read is ours, and something on the host opened
     * it: a monitoring agent that gives itself read access, for example. It is
     * emptied and closed, unless others can replace it. On Linux an ACL entry
     * counts too, because its mask is what the group bits of the mode show.
     *
     * The checks run once and the container is included by its path later. So a
     * right directory is refused too when everybody can write to the one above
     * it without the sticky bit: anyone could put another one in its place.
     * Group members or another owner of the directory above could do that as
     * well. They are not refused here, because pools with a temp directory of
     * mode 0770 or of a deploy user are common and worked before. The README
     * names the limit.
     */
    private static function privateTempDir(string $tempDir): string
    {
        $uid = self::effectiveUid($tempDir);
        $dir = self::privateDirectory($tempDir, $uid);

        // Windows shows 0777 for every writable directory.
        $mode = \PHP_OS_FAMILY === 'Windows' ? false : @fileperms($tempDir);
        if ($mode !== false && ($mode & 0o1002) === 0o002) {
            throw new CacheDirectoryException(sprintf(
                'StyleguideKernel: refusing the cache directory %s: everybody can write to the directory above it, '
                . 'which has no sticky bit, so another local user could replace the cache. Set the sticky bit there '
                . '(chmod +t), or name another directory in %s.',
                $dir,
                self::CACHE_DIR_VARIABLE,
            ));
        }

        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0o700)) {
                if (!is_dir($dir)) {
                    throw new CacheDirectoryException(sprintf('StyleguideKernel: cannot create the cache directory %s.', $dir));
                }
            } elseif (self::staysInPlace($dir, $uid)) {
                // mkdir() applies the umask, which can only remove bits; set the
                // mode explicitly so a restrictive umask cannot leave it unusable.
                @chmod($dir, 0o700);
            }
        }

        // Windows has no POSIX owner or mode bits to check. Its default temp
        // directory is per-user (%TEMP% under the profile), which is the
        // guarantee relied on there; a link is still refused.
        if (\PHP_OS_FAMILY === 'Windows') {
            if (is_link($dir)) {
                throw new CacheDirectoryException(sprintf('StyleguideKernel: refusing the cache directory %s: it is a link.', $dir));
            }

            return $dir;
        }

        if (self::isOpenToReaders(self::ownDirectoryMode($dir, $uid)) && self::staysInPlace($dir, $uid)) {
            self::emptyAndClose($dir, $uid);
        }

        if (!self::isPrivate(self::ownDirectoryMode($dir, $uid))) {
            throw new CacheDirectoryException(sprintf(
                'StyleguideKernel: refusing the cache directory %s. It must be a real directory owned by '
                . 'uid %d with mode 0700; another local user may have created or changed it. Find out who did, '
                . 'then remove it and retry, or name another directory in %s.',
                $dir,
                $uid,
                self::CACHE_DIR_VARIABLE,
            ));
        }

        return $dir;
    }

    private static function privateDirectory(string $tempDir, int $uid): string
    {
        // A backslash is a separator on Windows only. Elsewhere it belongs to
        // the name, and without it this would be another directory.
        return rtrim($tempDir, \DIRECTORY_SEPARATOR === '\\' ? '/\\' : '/') . '/styleguide-kernel-' . $uid;
    }

    /**
     * The mode of a directory that belongs to the user, null for a link, for a
     * directory of someone else and for one that cannot be read.
     *
     * is_link() is read before fileowner() on purpose. fileowner() follows a
     * link, so a link could pass as whatever it points to. Reading is_link()
     * first rejects the link, and settles PHP's stat cache on the entry, so
     * fileowner() then answers for the entry and not for a link's target. If
     * another user swaps the directory for a link in the middle, this order is
     * what stops the kernel from trusting what the link points to. Both checks
     * give the same result either way, so only the order holds the line.
     */
    private static function ownDirectoryMode(string $dir, int $uid): ?int
    {
        clearstatcache(true, $dir);
        $mode = @fileperms($dir);

        return $mode === false || is_link($dir) || @fileowner($dir) !== $uid ? null : $mode;
    }

    private static function isPrivate(?int $mode): bool
    {
        return $mode !== null && ($mode & 0o077) === 0;
    }

    /**
     * Others can read the directory. They cannot add or replace an entry in it.
     */
    private static function isOpenToReaders(?int $mode): bool
    {
        return $mode !== null && !self::isPrivate($mode) && ($mode & 0o022) === 0;
    }

    /**
     * Nobody else can put something else in the place of the directory: the
     * one above belongs to the user or to root, and nobody else can write to
     * it, or it has the sticky bit, as /tmp has.
     *
     * Only the one directory above is checked, not the ones higher up. On a
     * host where a directory further up than the temp directory can be written
     * by others without the sticky bit, someone could still move a whole branch
     * into place. Such a host is unusual; /tmp is not one.
     *
     * PHP changes a mode and moves a file by its path. Without this check
     * someone could swap the directory for a link in the middle, and the kernel
     * would close or empty what the link points to.
     */
    private static function staysInPlace(string $dir, int $uid): bool
    {
        $parent = \dirname($dir);
        $mode = @fileperms($parent);

        return $mode !== false
            && \in_array(@fileowner($parent), [0, $uid], true)
            && (($mode & 0o022) === 0 || ($mode & 0o1000) !== 0);
    }

    /**
     * Throws away what is in a directory that others could read, and closes it.
     *
     * Nobody else could add or replace an entry in it. But Symfony creates the
     * directories below with the umask of the process, so with an open umask
     * whoever got in could write there, and the container is PHP the kernel
     * includes.
     *
     * The order matters. First nobody else gets in any more, while every kernel
     * still takes the directory for an open one (EMPTYING). Then the entries
     * move out of the way, also those that a running request has just added.
     * Only then the mode is 0700 and every kernel trusts the directory again.
     *
     * A request that runs on the cache while it goes away can fail. The next
     * one builds a new cache. When an entry cannot be moved, or someone changes
     * the mode in the meantime, the caller refuses the directory.
     */
    private static function emptyAndClose(string $dir, int $uid): void
    {
        // One request does it and the others wait, or they would throw away the
        // new cache. They wait half a second at most: whoever could read the
        // directory can hold this lock too, and must not keep every request on
        // a 500. Without the lock two requests can do it at the same time. Then
        // one of them can fail, and the next one is right or does it again.
        $lock = @fopen($dir, 'r');
        for ($i = 0; $lock !== false && $i < 50 && !flock($lock, \LOCK_EX | \LOCK_NB); ++$i) {
            usleep(10_000);
        }

        $mode = self::ownDirectoryMode($dir, $uid);
        if (!self::isOpenToReaders($mode) || !@chmod($dir, self::EMPTYING)) {
            return;
        }

        $entries = @scandir($dir);
        if ($entries === false) {
            return;
        }

        $old = [];
        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $aside = $dir . '/old-' . bin2hex(random_bytes(8));
            if (!@rename($dir . '/' . $entry, $aside)) {
                return;
            }
            $old[] = $aside;
        }

        if (((self::ownDirectoryMode($dir, $uid) ?? 0) & 0o777) !== self::EMPTYING || !@chmod($dir, 0o700)) {
            return;
        }
        $lock = null;

        error_log(sprintf(
            'StyleguideKernel: other users could read the cache directory %s (mode %04o). It is closed now, and its cache and logs start empty.',
            $dir,
            $mode & 0o777,
        ));

        // A request that dies here leaves the rest behind. Nothing loads it.
        foreach ($old as $path) {
            self::delete($path, $uid);
        }
    }

    /**
     * Deletes a file, or a directory with everything in it. A link is removed,
     * not followed.
     *
     * Nobody else can write to the directory that holds $path, so nobody else
     * can swap $path for a link between the checks below. To keep that true one
     * level down, $path is closed before it is read: someone may still have it
     * open from before. What this cannot remove it leaves where it is: a
     * directory owned by someone else, or, under open_basedir, a link to
     * outside the allowed paths. The parent closes to 0700 around the leftover,
     * so it is sealed and bounded, and nothing loads it.
     */
    private static function delete(string $path, int $uid): void
    {
        if (@is_link($path) || !@is_dir($path)) {
            @unlink($path);

            return;
        }

        if (@fileowner($path) !== $uid || !@chmod($path, 0o700)) {
            return;
        }

        foreach (array_diff(@scandir($path) ?: [], ['.', '..']) as $entry) {
            self::delete($path . '/' . $entry, $uid);
        }

        @rmdir($path);
    }

    /**
     * The user PHP runs as. Not getmyuid(): that is the owner of the running
     * script, which is the deploy user when PHP runs as the web server's.
     * Without ext-posix, the owner of a file this process just created is the
     * same answer.
     */
    private static function effectiveUid(string $tempDir): int
    {
        if (\function_exists('posix_geteuid')) {
            return posix_geteuid();
        }

        $probe = @tempnam($tempDir, 'sg-uid-');
        if ($probe === false) {
            throw new CacheDirectoryException(sprintf('StyleguideKernel: cannot write to %s.', $tempDir));
        }

        $uid = @fileowner($probe);
        @unlink($probe);

        if ($uid === false) {
            throw new CacheDirectoryException(sprintf('StyleguideKernel: cannot read the owner of a file in %s.', $tempDir));
        }

        return $uid;
    }

    /**
     * The directory the private one is created in: `STYLEGUIDE_CACHE_DIR`, or
     * the system temp directory.
     *
     * @internal a seam for tests
     */
    protected function tempDir(): string
    {
        $configured = $_SERVER[self::CACHE_DIR_VARIABLE]
            ?? $_ENV[self::CACHE_DIR_VARIABLE]
            ?? getenv(self::CACHE_DIR_VARIABLE);

        // Empty is a wrong value, not an absent one: a server config that names
        // a variable nobody set would otherwise put the cache back in /tmp.
        return \is_string($configured)
            ? $this->configuredCacheRoot($configured)
            : sys_get_temp_dir();
    }

    /**
     * A wrong value stops the request. Falling back to the temp directory would
     * bring back, without a word, the problem the variable is set to avoid.
     */
    private function configuredCacheRoot(string $configured): string
    {
        // A relative path would follow the working directory, which differs
        // between servers. realpath() resolves it, so the check comes first.
        // "C:/cache" is absolute on Windows only.
        $isAbsolute = \DIRECTORY_SEPARATOR === '\\'
            ? preg_match('#^(?:[/\\\\]{2}|[A-Za-z]:[/\\\\])#', $configured) === 1
            : str_starts_with($configured, '/');
        // open_basedir answers a path outside it with a warning, which debug turns
        // into an exception.
        $root = $isAbsolute ? @realpath($configured) : false;
        if ($root === false || !is_dir($root)) {
            throw new CacheDirectoryException(sprintf(
                'StyleguideKernel: %s must be the absolute path of a directory that exists and that open_basedir allows, got "%s".',
                self::CACHE_DIR_VARIABLE,
                $configured,
            ));
        }

        // The cache holds the compiled container, the logs and, in debug,
        // stored requests. The static directory is served, and the document
        // root can be higher up, in a CMS theme for example.
        //
        // The other way round, the private directory must not hold one of them:
        // the kernel empties a private directory that others could read.
        $uid = self::effectiveUid($root);
        $private = self::privateDirectory($root, $uid);
        foreach ($this->servedDirectories() as $served) {
            if (self::isInside($root, $served) || self::isInside(@realpath($served) ?: $served, $private)) {
                throw new CacheDirectoryException(sprintf(
                    'StyleguideKernel: %s must be outside %s, which the web server serves, and its private '
                    . 'directory %s must not hold it; got "%s".',
                    self::CACHE_DIR_VARIABLE,
                    $served,
                    $private,
                    $configured,
                ));
            }
        }

        // The system temp directory normally has the sticky bit. A named one
        // has it only by chance, and without it whoever can write there can
        // swap the private directory below.
        if (\PHP_OS_FAMILY !== 'Windows' && !self::staysInPlace($private, $uid)) {
            throw new CacheDirectoryException(sprintf(
                'StyleguideKernel: %s must belong to the PHP user or root, and nobody else may write to it '
                . 'without the sticky bit; got "%s".',
                self::CACHE_DIR_VARIABLE,
                $configured,
            ));
        }

        return $root;
    }

    /**
     * Whether $path is $dir or lies below it. Compares the directories, not
     * their names: a file system that ignores case knows one by many names.
     *
     * With open_basedir PHP may not look at $dir. Then the names decide, or a
     * path inside would pass as one outside.
     */
    private static function isInside(string $path, string $dir): bool
    {
        $target = @stat($dir);
        if ($target === false) {
            return str_starts_with($path . \DIRECTORY_SEPARATOR, rtrim($dir, '/\\') . \DIRECTORY_SEPARATOR);
        }

        do {
            $stat = @stat($path);
            if ($stat !== false && $stat['dev'] === $target['dev'] && $stat['ino'] === $target['ino']) {
                return true;
            }
            $child = $path;
            $path = \dirname($path);
        } while ($path !== $child);

        return false;
    }

    private function cacheKey(): string
    {
        // The static directory, not only the project: two catalogues under one
        // project must not share a container, which fixes the config path.
        $parts = [$this->staticDir, static::class, $this->cacheVersion()];

        $kernelFile = (new \ReflectionClass(static::class))->getFileName();
        if ($kernelFile !== false) {
            // Contents, not mtime: a deployment that preserves timestamps would
            // otherwise keep the container compiled from the previous hooks.
            $parts[] = (string) @hash_file('xxh128', $kernelFile);
        }

        // styleguide.yaml decides the mount, which is compiled into the routes.
        // A production container never checks it for freshness, so a changed
        // base_url would leave the routes at the old mount.
        $parts[] = (string) @hash_file('xxh128', $this->staticDir . '/styleguide.yaml');

        // installed.php records every package version and reference, so it
        // changes with every install and update that changes code.
        $loaderFile = (new \ReflectionClass(ClassLoader::class))->getFileName();
        if ($loaderFile !== false) {
            $parts[] = (string) @hash_file('xxh128', \dirname($loaderFile) . '/installed.php');
        }

        return hash('xxh128', implode("\0", $parts));
    }
}
