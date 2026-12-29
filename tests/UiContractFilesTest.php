<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The files of the UI contract that receivers copy. Nothing in this package imports shadcn.css, so no build fails
 * when it is gone or incomplete.
 */
final class UiContractFilesTest extends TestCase
{
    private const DIR = __DIR__ . '/../frontend/ui-contract';

    #[Test]
    public function the_contract_names_every_file_and_each_one_exists(): void
    {
        $contract = json_decode((string) file_get_contents(self::DIR . '/contract.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($contract);
        $styles = array_map(basename(...), glob(self::DIR . '/*.css') ?: []);

        self::assertEqualsCanonicalizing($contract['files'], $styles);
        self::assertStringContainsString("# Tools UI contract {$contract['version']}\n", (string) file_get_contents(self::DIR . '/README.md'));
    }

    #[Test]
    public function the_shadcn_theme_gives_each_name_a_value_in_both_themes(): void
    {
        $names = array_map(static fn(string $name): string => "--{$name}", [
            'background', 'foreground', 'card', 'card-foreground', 'popover', 'popover-foreground', 'primary', 'primary-foreground',
            'secondary', 'secondary-foreground', 'muted', 'muted-foreground', 'accent', 'accent-foreground', 'destructive',
            'border', 'input', 'ring', 'chart-1', 'chart-2', 'chart-3', 'chart-4', 'chart-5', 'sidebar', 'sidebar-foreground',
            'sidebar-primary', 'sidebar-primary-foreground', 'sidebar-accent', 'sidebar-accent-foreground', 'sidebar-border', 'sidebar-ring',
        ]);
        $light = self::block(':root');

        self::assertEqualsCanonicalizing([...$names, '--radius'], array_keys($light));
        self::assertEqualsCanonicalizing($names, array_keys(self::block('.dark')));

        $theme = self::block('@theme inline');
        foreach ($names as $name) {
            self::assertSame("var({$name})", $theme['--color-' . substr($name, 2)] ?? null);
        }
        $radius = array_map(static fn(string $step): string => "--radius-{$step}", ['sm', 'md', 'lg', 'xl', '2xl', '3xl', '4xl']);
        $colors = array_map(static fn(string $name): string => '--color-' . substr($name, 2), $names);
        self::assertEqualsCanonicalizing([...$colors, ...$radius], array_keys($theme));
        // Each name of the theme reads a name that the file defines.
        foreach ($theme as $name => $value) {
            self::assertMatchesRegularExpression('/var\((--[a-z0-9-]+)\)/', $value, $name);
            preg_match('/var\((--[a-z0-9-]+)\)/', $value, $found);
            self::assertArrayHasKey($found[1], $light, $name);
        }
    }

    #[Test]
    public function the_focus_ring_keeps_the_measured_values(): void
    {
        self::assertSame('var(--color-zinc-900)', self::block(':root')['--ring']);
        self::assertSame('var(--color-zinc-300)', self::block('.dark')['--ring']);
        foreach ([':root', '.dark'] as $selector) {
            self::assertSame('var(--ring)', self::block($selector)['--sidebar-ring']);
        }
    }

    /** @return array<string, string> the custom properties of one block of shadcn.css */
    private static function block(string $selector): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(self::DIR . '/shadcn.css'));
        self::assertSame(1, preg_match('~^' . preg_quote($selector, '~') . ' \{(.*?)^\}~ms', $css, $block), "shadcn.css has no block {$selector}");
        preg_match_all('~(--[a-z0-9-]+):\s*([^;]+);~', $block[1], $rows, PREG_SET_ORDER);

        return array_column($rows, 2, 1);
    }
}
