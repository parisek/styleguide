<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Bridge\Symfony;

use Parisek\Styleguide\Tests\Bridge\Symfony\StyleguideKernelTest;

/**
 * StyleguideKernel calls this function instead of PHP's rename(), because it is
 * in the same namespace. So a test can look at the cache directory in the
 * moment when an entry moves, or stop the move.
 */
function rename(string $from, string $to): bool
{
    return (StyleguideKernelTest::$onMove === null || (StyleguideKernelTest::$onMove)()) && \rename($from, $to);
}
