<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests\Support;

/**
 * A read-only view of a folder that ignores letter case, as the default file
 * systems of macOS and Windows do: `sg-ignore-case:///tmp/x`. Below the folder
 * in `$root` every name on disk is in lower case.
 */
final class IgnoreCaseStream
{
    public const SCHEME = 'sg-ignore-case';

    public static string $root = '';

    /** @var resource|null */
    public $context;

    /** @var resource|null */
    private $handle = null;

    private static function real(string $path): string
    {
        $path = substr($path, strlen(self::SCHEME . '://'));

        return self::$root . strtolower(substr($path, strlen(self::$root)));
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        return @stat(self::real($path));
    }

    public function dir_opendir(string $path, int $options): bool
    {
        $handle = @opendir(self::real($path));
        $this->handle = $handle === false ? null : $handle;

        return $handle !== false;
    }

    public function dir_readdir(): string|false
    {
        return $this->handle === null ? false : readdir($this->handle);
    }

    public function dir_closedir(): bool
    {
        return true;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $handle = @fopen(self::real($path), 'r');
        $this->handle = $handle === false ? null : $handle;

        return $handle !== false;
    }

    public function stream_read(int $count): string|false
    {
        return $this->handle === null ? false : fread($this->handle, max(1, $count));
    }

    public function stream_eof(): bool
    {
        return $this->handle === null || feof($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return $this->handle === null ? false : fstat($this->handle);
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }
}
