<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests;

use Parisek\Styleguide\Styleguide;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * The `autoescape` key: what a template prints with it, and what the package
 * refuses.
 */
final class AutoescapeConfigTest extends TestCase
{
    private const INJECTION = '"><img src=x onerror=alert(1)>';

    /** @param array<string, mixed> $config */
    private function render(string $template, mixed $value, array $config): string
    {
        $property = new \ReflectionProperty(Styleguide::class, 'twig');
        $twig = $property->getValue(new Styleguide($config + self::base()));
        self::assertInstanceOf(Environment::class, $twig);

        // The name does not carry the config: two catalogues in one process
        // share template names, and must not share compiled templates.
        $twig->setLoader(new ArrayLoader([$template => $template]));

        return $twig->render($template, ['v' => $value]);
    }

    /** @return array{templates_path: string, static_path: string, config_yaml: string} */
    private static function base(): array
    {
        return [
            'templates_path' => __DIR__ . '/fixtures/templates',
            'static_path' => __DIR__ . '/fixtures',
            'config_yaml' => __DIR__ . '/fixtures/nonexistent.yaml',
        ];
    }

    #[Test]
    public function without_the_key_nothing_is_escaped(): void
    {
        self::assertSame(self::INJECTION, $this->render('{{ v }}', self::INJECTION, []));
        self::assertStringContainsString('<img', $this->render('{{ v|typography }}', self::INJECTION, []));
    }

    #[Test]
    public function an_attribute_and_a_typography_value_are_escaped(): void
    {
        $config = ['autoescape' => true];

        self::assertSame(
            '<a href="&quot;&gt;&lt;img src=x onerror=alert(1)&gt;">',
            $this->render('<a href="{{ v }}">', self::INJECTION, $config),
        );
        self::assertStringNotContainsString('<img', $this->render('{{ v|typography }}', self::INJECTION, $config));
    }

    /** @param array<string, mixed> $options */
    #[Test]
    #[TestWith(['{{ v }}  ', []])]
    #[TestWith(['{{ v|typography }}  ', []])]
    #[TestWith(['{{ v|typography }}   ', ['twig_options' => ['autoescape' => 'html']]])]
    public function two_catalogues_in_one_process_keep_their_own_mode(string $template, array $options): void
    {
        $off = $this->render($template, '<b>a</b>', $options);
        $on = $this->render($template, '<b>a</b>', ['autoescape' => true] + $options);

        self::assertStringContainsString('<b>a</b>', $off);
        self::assertStringNotContainsString('<b>', $on);
        // The other order, with a name Twig has not compiled yet.
        self::assertStringNotContainsString('<b>', $this->render($template . 'x', '<b>a</b>', ['autoescape' => true] + $options));
        self::assertStringContainsString('<b>a</b>', $this->render($template . 'x', '<b>a</b>', $options));
    }

    /** @return iterable<string, array{string}> */
    public static function rawTemplates(): iterable
    {
        yield 'raw' => ['{{ v|raw }}'];
        yield 'raw before typography' => ['{{ v|raw|typography }}'];
        yield 'translated markup' => ['{{ _xt("<b>a</b>", "ctx") }}'];
    }

    #[Test]
    #[DataProvider('rawTemplates')]
    public function marked_html_stays_html(string $template): void
    {
        self::assertSame('<b>a</b>', $this->render($template, '<b>a</b>', ['autoescape' => true]));
    }

    #[Test]
    public function twig_options_still_win_for_the_twig_strategy(): void
    {
        self::assertSame(
            '<b>a</b>',
            $this->render('{{ v }}', '<b>a</b>', ['autoescape' => true, 'twig_options' => ['autoescape' => false]]),
        );
    }

    #[Test]
    public function the_yaml_key_reaches_the_environment(): void
    {
        $yaml = tempnam(sys_get_temp_dir(), 'sg-autoescape');
        self::assertIsString($yaml);
        file_put_contents($yaml, sprintf(
            "bootstrap:\n  templates_path: %s\n  static_path: %s\n  autoescape: true\n",
            __DIR__ . '/fixtures/templates',
            __DIR__ . '/fixtures',
        ));

        try {
            $config = (new \ReflectionProperty(Styleguide::class, 'config'))->getValue(Styleguide::fromYaml($yaml));
        } finally {
            unlink($yaml);
        }

        self::assertIsArray($config);
        self::assertTrue($config['autoescape']);
    }

    #[Test]
    public function a_yaml_value_that_is_not_a_boolean_names_the_key(): void
    {
        $yaml = tempnam(sys_get_temp_dir(), 'sg-autoescape');
        self::assertIsString($yaml);
        file_put_contents($yaml, sprintf(
            "bootstrap:\n  templates_path: %s\n  static_path: %s\n  autoescape: html\n",
            __DIR__ . '/fixtures/templates',
            __DIR__ . '/fixtures',
        ));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'bootstrap.autoescape' must be a boolean, got string");

        try {
            Styleguide::fromYaml($yaml);
        } finally {
            unlink($yaml);
        }
    }

    #[Test]
    #[TestWith(['html', 'string'])]
    #[TestWith([null, 'null'])]
    public function a_config_value_that_is_not_a_boolean_is_refused(?string $value, string $type): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'autoescape' must be a boolean, got $type");

        // @phpstan-ignore argument.type (the wrong type is the subject)
        new Styleguide(['autoescape' => $value] + self::base());
    }

    #[Test]
    public function a_host_environment_cannot_be_combined_with_the_key(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'autoescape' cannot be combined with 'twig'");

        new Styleguide(['autoescape' => true, 'twig' => new Environment(new ArrayLoader())] + self::base());
    }
}
