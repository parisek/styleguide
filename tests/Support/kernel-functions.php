<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Bridge\Symfony;

use Parisek\Styleguide\Tests\Bridge\Symfony\StyleguideKernelTest;

/*
 * StyleguideKernel calls these functions instead of PHP's own, because they are
 * in the same namespace.
 */

/**
 * Lets a test look at the cache directory in the moment when an entry moves, or
 * stop the move.
 */
function rename(string $from, string $to): bool
{
    return (StyleguideKernelTest::$onMove === null || (StyleguideKernelTest::$onMove)()) && \rename($from, $to);
}

/**
 * Lets a test act right before or right after the kernel makes its cache
 * directory.
 */
function mkdir(string $directory, int $permissions = 0o777): bool
{
    $mkdir = static fn(): bool => \mkdir($directory, $permissions);

    return StyleguideKernelTest::$onMkdir === null ? $mkdir() : (StyleguideKernelTest::$onMkdir)($mkdir);
}

/**
 * Lets a test give a directory to another user, which only root can do, and
 * record that the kernel read the owner.
 */
function fileowner(string $path): int|false
{
    if (StyleguideKernelTest::$onStat !== null) {
        (StyleguideKernelTest::$onStat)('fileowner', $path);
    }

    return StyleguideKernelTest::$owners[$path] ?? StyleguideKernelTest::$owners[basename($path)] ?? \fileowner($path);
}

/**
 * Lets a test record that the kernel read the link flag of a path. The order
 * of this call against fileowner() is load-bearing; see
 * StyleguideKernel::ownDirectoryMode().
 */
function is_link(string $path): bool
{
    if (StyleguideKernelTest::$onStat !== null) {
        (StyleguideKernelTest::$onStat)('is_link', $path);
    }

    return \is_link($path);
}

/**
 * Lets a test look at a directory in the moment when the kernel lists it, or
 * make the listing fail.
 *
 * @return list<string>|false
 */
function scandir(string $directory): array|false
{
    return StyleguideKernelTest::$onList === null || (StyleguideKernelTest::$onList)($directory) ? \scandir($directory) : false;
}
