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

    /** Each text color on its own backgrounds: WCAG 2.1, 1.4.3 asks for 4.5:1. The README names what this does not cover. */
    #[Test]
    public function each_text_color_is_readable_on_its_backgrounds(): void
    {
        $pairs = [
            'foreground' => ['background', 'card', 'popover', 'muted', 'secondary', 'accent'],
            'muted-foreground' => ['background', 'card', 'popover', 'muted', 'secondary', 'accent', 'sidebar'],
            'sidebar-foreground' => ['sidebar', 'sidebar-accent'],
        ];
        foreach (['card', 'popover', 'primary', 'secondary', 'accent', 'sidebar-primary', 'sidebar-accent'] as $name) {
            $pairs["{$name}-foreground"] = [$name];
        }
        foreach ([':root', '.dark'] as $selector) {
            $colors = self::block($selector);
            foreach ($pairs as $text => $backgrounds) {
                foreach ($backgrounds as $background) {
                    $light = [self::luminance($colors["--{$text}"]), self::luminance($colors["--{$background}"])];
                    self::assertGreaterThanOrEqual(4.5, (max($light) + 0.05) / (min($light) + 0.05), "{$selector}: {$text} on {$background}");
                }
            }
        }
    }

    /** A name has one value in each theme: a color of its own, a name that the file defines, or a zinc of Tailwind. */
    #[Test]
    public function no_value_is_open_and_no_later_rule_changes_one(): void
    {
        $css = self::css();
        self::assertSame([':root', '.dark', '@theme inline'], array_map(trim(...), array_slice(preg_split('~\{[^{}]*\}~', $css) ?: [], 0, 3)));
        self::assertSame(3, substr_count($css, '{'));
        foreach ([':root', '.dark'] as $selector) {
            foreach (self::block($selector) as $name => $value) {
                $pattern = $name === '--radius' ? '/^[\d.]+rem$/' : '/^(oklch\([\d.]+ [\d.]+ [\d.]+( \/ \d+%)?\)|var\(--color-zinc-\d+\)|var\(--ring\))$/';
                self::assertMatchesRegularExpression($pattern, $value, "{$selector}: {$name}");
            }
        }
    }

    /** The relative luminance (WCAG 2.1) of an `oklch()` color without transparency. */
    private static function luminance(string $color): float
    {
        self::assertSame(1, preg_match('/^oklch\(([\d.]+) ([\d.]+) ([\d.]+)\)$/', $color, $part), $color);
        [$lightness, $a, $b] = [(float) $part[1], (float) $part[2] * cos(deg2rad((float) $part[3])), (float) $part[2] * sin(deg2rad((float) $part[3]))];
        $l = ($lightness + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $m = ($lightness - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $s = ($lightness - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;
        $clamp = static fn(float $value): float => min(1.0, max(0.0, $value));

        return 0.2126 * $clamp(4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s)
            + 0.7152 * $clamp(-1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s)
            + 0.0722 * $clamp(-0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s);
    }

    private static function css(): string
    {
        return (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(self::DIR . '/shadcn.css'));
    }

    /** @return array<string, string> the custom properties of one block of shadcn.css */
    private static function block(string $selector): array
    {
        self::assertSame(1, preg_match('~^' . preg_quote($selector, '~') . ' \{(.*?)^\}~ms', self::css(), $block), "shadcn.css has no block {$selector}");
        preg_match_all('~(--[a-z0-9-]+):\s*([^;]+);~', $block[1], $rows, PREG_SET_ORDER);

        // A name that stands twice would hide its first value.
        $values = array_column($rows, 2, 1);
        self::assertCount(count($rows), $values, "{$selector} names a property twice");

        return $values;
    }
}
