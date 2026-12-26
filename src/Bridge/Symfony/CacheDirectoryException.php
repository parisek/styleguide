<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Bridge\Symfony;

/**
 * StyleguideKernel has no cache directory it can trust or write to.
 *
 * The message names the directory and the user id, for the person who repairs
 * it. It belongs in the log. FrontController catches this class to keep the
 * message out of the response.
 *
 * @internal catch \RuntimeException
 */
final class CacheDirectoryException extends \RuntimeException {}
