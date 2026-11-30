<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests\Twig;

use Parisek\Styleguide\Cli\Doctor;
use Parisek\Styleguide\Styleguide;
use Parisek\Styleguide\Tests\Support\HostHelpersExtension;
use Parisek\Styleguide\Tests\Support\UrlExtension;
use Parisek\Styleguide\Twig\StyleguideTwigExtension;
use Parisek\Styleguide\UnobservableRenderException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * A host helper with the name of a bundled helper: the host's version renders,
 * as it does in production, and `doctor` says so.
 */
final class HostHelperCollisionTest extends TestCase
{
    private const YAML = __DIR__ . '/../fixtures/twig-extensions/styleguide.yaml';
    private const TEMPLATE = '@component/host-helpers/host-helpers.twig';

    #[Test]
    public function without_a_host_definition_the_package_helpers_render(): void
    {
        $sg = Styleguide::fromYaml(self::YAML, ['twig_extensions' => [new UrlExtension()]]);
        $html = $sg->renderTemplate(self::TEMPLATE);

        self::assertStringContainsString('data-placeholder="package"', $html);
        // The package's resizer hands a plain string back unchanged.
        self::assertStringContainsString('data-resized="photo.jpg"', $html);
        self::assertSame([], $sg->diagnostics()['shadowed']);
    }

    #[Test]
    public function a_host_extension_in_twig_extensions_wins(): void
    {
        $sg = Styleguide::fromYaml(self::YAML, ['twig_extensions' => [new HostHelpersExtension()]]);
        $html = $sg->renderTemplate(self::TEMPLATE);

        self::assertStringContainsString('data-placeholder="/host/placeholder.svg"', $html);
        self::assertStringContainsString('data-resized="/host/resized/photo.jpg"', $html);
        self::assertSame(['placeholder()', '|resizer'], $sg->diagnostics()['shadowed']);
    }

    #[Test]
    public function a_host_extension_on_the_host_environment_wins(): void
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new HostHelpersExtension());
        $sg = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);
        $html = $sg->renderTemplate(self::TEMPLATE);

        self::assertStringContainsString('data-placeholder="/host/placeholder.svg"', $html);
        self::assertStringContainsString('data-resized="/host/resized/photo.jpg"', $html);
        self::assertSame(['placeholder()', '|resizer'], $sg->diagnostics()['shadowed']);
    }

    #[Test]
    public function a_host_function_added_one_at_a_time_wins_and_is_reported(): void
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addFunction(new TwigFunction('placeholder', static fn(): string => '/host/placeholder.svg'));
        $twig->addFilter(new TwigFilter('resizer', static fn(string $src): string => '/host/resized/' . $src));
        $sg = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);
        $html = $sg->renderTemplate(self::TEMPLATE);

        self::assertStringContainsString('data-placeholder="/host/placeholder.svg"', $html);
        self::assertStringContainsString('data-resized="/host/resized/photo.jpg"', $html);
        self::assertSame(['placeholder()', '|resizer'], $sg->diagnostics()['shadowed']);
    }

    #[Test]
    public function a_bundled_extra_the_host_registers_does_not_replace_a_package_helper(): void
    {
        // IntlExtension defines `|format_date` too. The package registers
        // IntlExtension itself when it is absent, so a host that registers it
        // gets what the package would have given it: the package's filter.
        if (!class_exists(\Twig\Extra\Intl\IntlExtension::class)) {
            self::markTestSkipped('twig/intl-extra is not installed.');
        }
        $sg = Styleguide::fromYaml(self::YAML, ['twig_extensions' => [new \Twig\Extra\Intl\IntlExtension()]]);

        self::assertSame('1. 2. 2026', trim($sg->renderTemplate('@component/host-helpers/date.twig')));
        self::assertSame([], $sg->diagnostics()['shadowed']);
    }

    #[Test]
    public function a_host_filter_an_extra_also_defines_loses_and_is_not_reported(): void
    {
        // The package adds IntlExtension after every host extension, so a
        // host `|format_date` never renders. The report must not claim it.
        if (!class_exists(\Twig\Extra\Intl\IntlExtension::class)) {
            self::markTestSkipped('twig/intl-extra is not installed.');
        }
        $host = new class extends AbstractExtension {
            public function getFilters(): array
            {
                return [new TwigFilter('format_date', static fn(): string => 'host-date')];
            }
        };
        $sg = Styleguide::fromYaml(self::YAML, ['twig_extensions' => [$host]]);

        self::assertSame('1. 2. 2026', trim($sg->renderTemplate('@component/host-helpers/date.twig')));
        self::assertSame([], $sg->diagnostics()['shadowed']);
    }

    #[Test]
    public function a_second_construction_on_one_environment_reports_nothing(): void
    {
        $twig = new Environment(new ArrayLoader());
        Styleguide::fromYaml(self::YAML, ['twig' => $twig]);
        $second = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        self::assertSame([], $second->diagnostics()['shadowed']);
    }

    #[Test]
    public function a_second_construction_keeps_reporting_a_host_function(): void
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addFunction(new TwigFunction('placeholder', static fn(): string => '/host/placeholder.svg'));
        Styleguide::fromYaml(self::YAML, ['twig' => $twig]);
        $second = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        self::assertSame(['placeholder()'], $second->diagnostics()['shadowed']);
    }

    #[Test]
    public function a_second_construction_keeps_a_host_extension_winning(): void
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new HostHelpersExtension());
        $first = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);
        $second = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        self::assertStringContainsString('data-placeholder="/host/placeholder.svg"', $second->renderTemplate(self::TEMPLATE));
        self::assertSame(['placeholder()', '|resizer'], $first->diagnostics()['shadowed']);
        self::assertSame(['placeholder()', '|resizer'], $second->diagnostics()['shadowed']);
    }

    #[Test]
    public function a_host_extension_added_between_two_constructions_is_not_reported(): void
    {
        // The first construction's helpers are already on the environment and
        // render; a later host extension cannot override staging.
        $twig = new Environment(new ArrayLoader());
        Styleguide::fromYaml(self::YAML, ['twig' => $twig]);
        $twig->addExtension(new HostHelpersExtension());
        $second = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        self::assertStringContainsString('data-placeholder="package"', $second->renderTemplate(self::TEMPLATE));
        self::assertSame([], $second->diagnostics()['shadowed']);
    }

    /**
     * README § "If your environment is already initialised": the host
     * registers StyleguideTwigExtension itself. Twig initialises extensions in
     * order, so the later definition renders, and the report must match.
     */
    #[Test]
    public function a_host_extension_before_the_pre_registered_package_extension_loses(): void
    {
        $twig = $this->lockedEnvironment(new HostHelpersExtension(), $this->packageExtension());
        $sg = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        self::assertStringContainsString('data-placeholder="package"', $sg->renderTemplate(self::TEMPLATE));
        self::assertSame([], $sg->diagnostics()['shadowed']);
    }

    #[Test]
    public function a_host_extension_after_the_pre_registered_package_extension_wins(): void
    {
        $twig = $this->lockedEnvironment($this->packageExtension(), new HostHelpersExtension());
        $sg = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        self::assertStringContainsString('data-placeholder="/host/placeholder.svg"', $sg->renderTemplate(self::TEMPLATE));
        self::assertSame(['placeholder()', '|resizer'], $sg->diagnostics()['shadowed']);
    }

    /**
     * #297 item 4. On a locked environment the package registers nothing, so
     * every name is refused and a host `addFunction()` / `addFilter()` looks
     * like the closed set. Twig initialises those last, so the host's version
     * renders; the report must say so.
     */
    #[Test]
    public function a_host_function_added_to_a_locked_environment_is_reported(): void
    {
        $twig = $this->lockedEnvironmentWith(
            static function (Environment $twig): void {
                $twig->addFunction(new TwigFunction('placeholder', static fn(): string => '/host/placeholder.svg'));
                $twig->addFilter(new TwigFilter('resizer', static fn(mixed $image): mixed => $image));
            },
            $this->packageExtension(),
        );
        $sg = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        self::assertStringContainsString('data-placeholder="/host/placeholder.svg"', $sg->renderTemplate(self::TEMPLATE));
        self::assertSame(['placeholder()', '|resizer'], $sg->diagnostics()['shadowed']);

        $notices = array_values(array_filter(
            (new Doctor())->runFor($sg, self::YAML),
            static fn($f): bool => str_starts_with($f->message, 'The host defines'),
        ));
        self::assertCount(2, $notices);
        foreach ($notices as $finding) {
            self::assertSame('twig', $finding->check);
            self::assertFalse($finding->severity->failsBuild());
        }
    }

    #[Test]
    public function an_extra_registered_after_the_package_extension_is_not_reported(): void
    {
        // Same locked shape, with IntlExtension after StyleguideTwigExtension:
        // `|format_date` renders from the extra, which is not a host definition.
        if (!class_exists(\Twig\Extra\Intl\IntlExtension::class)) {
            self::markTestSkipped('twig/intl-extra is not installed.');
        }
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new \Parisek\Twig\TypographyExtension(''));
        $twig->addExtension(new \Parisek\Twig\AttributeExtension());
        $twig->addExtension(new \Twig\Extra\String\StringExtension());
        $twig->addExtension(new \Symfony\Bridge\Twig\Extension\DumpExtension(
            new \Symfony\Component\VarDumper\Cloner\VarCloner(),
        ));
        $twig->addExtension($this->packageExtension());
        $twig->addExtension(new \Twig\Extra\Intl\IntlExtension());
        $twig->getFunctions();
        $sg = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        self::assertSame([], $sg->diagnostics()['shadowed']);
    }

    private function packageExtension(): StyleguideTwigExtension
    {
        return new StyleguideTwigExtension(['static_path' => dirname(self::YAML)]);
    }

    private function lockedEnvironment(\Twig\Extension\ExtensionInterface ...$extensions): Environment
    {
        return $this->lockedEnvironmentWith(null, ...$extensions);
    }

    /**
     * @param (callable(Environment): void)|null $before Runs after the extensions, before the lock.
     */
    private function lockedEnvironmentWith(?callable $before, \Twig\Extension\ExtensionInterface ...$extensions): Environment
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new \Parisek\Twig\TypographyExtension(''));
        $twig->addExtension(new \Parisek\Twig\AttributeExtension());
        $twig->addExtension(new \Twig\Extra\Intl\IntlExtension());
        $twig->addExtension(new \Twig\Extra\String\StringExtension());
        $twig->addExtension(new \Symfony\Bridge\Twig\Extension\DumpExtension(
            new \Symfony\Component\VarDumper\Cloner\VarCloner(),
        ));
        foreach ($extensions as $extension) {
            $twig->addExtension($extension);
        }
        if ($before !== null) {
            $before($twig);
        }
        $twig->getFunctions();

        return $twig;
    }

    #[Test]
    public function reading_host_names_leaves_the_environment_open(): void
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new HostHelpersExtension());
        Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        // An open environment still takes a function after construction.
        $twig->addFunction(new TwigFunction('late', static fn(): string => 'late'));
        self::assertSame('late', $twig->createTemplate('{{ late() }}')->render());
    }

    #[Test]
    public function doctor_reports_each_shadowed_helper_without_failing_a_build(): void
    {
        $sg = Styleguide::fromYaml(self::YAML, ['twig_extensions' => [new HostHelpersExtension()]]);
        $findings = (new Doctor())->runFor($sg, self::YAML);
        $shadowed = array_values(array_filter(
            $findings,
            static fn($f): bool => str_starts_with($f->message, 'The host defines'),
        ));

        self::assertCount(2, $shadowed);
        self::assertStringContainsString('placeholder()', $shadowed[0]->message);
        self::assertStringContainsString('|resizer', $shadowed[1]->message);
        foreach ($shadowed as $finding) {
            self::assertSame('twig', $finding->check);
            self::assertFalse($finding->severity->failsBuild());
        }
    }

    #[Test]
    public function doctor_reports_no_shadowed_helper_without_a_host_definition(): void
    {
        $sg = Styleguide::fromYaml(self::YAML, ['twig_extensions' => [new UrlExtension()]]);

        foreach ((new Doctor())->runFor($sg, self::YAML) as $finding) {
            self::assertStringStartsNotWith('The host defines', $finding->message);
        }
    }

    #[Test]
    public function a_concrete_host_component_function_makes_render_observed_refuse(): void
    {
        // Twig resolves `component_linked` before `component_*`, so the host
        // version renders and the observer never sees the call.
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new UrlExtension());
        $twig->addFunction(new TwigFunction('component_linked', static fn(): string => 'host:linked'));
        $sg = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        self::assertSame('host:linked', trim($sg->renderTemplate('@component/host-helpers/component-call.twig')));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('the host defines component_linked()');
        $sg->renderObserved('component', 'host-helpers');
    }

    #[Test]
    public function a_concrete_host_page_function_makes_render_observed_refuse(): void
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new UrlExtension());
        $twig->addFunction(new TwigFunction('page_landing', static fn(): string => 'host:landing'));
        $sg = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('the host defines page_landing()');
        $sg->renderObserved('component', 'linked');
    }

    #[Test]
    public function a_concrete_name_maps_underscores_to_the_hyphens_of_an_id(): void
    {
        // component_image_text() renders the `image-text` component.
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new UrlExtension());
        $twig->addFunction(new TwigFunction('component_image_text', static fn(): string => 'host'));
        $sg = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        $this->expectException(UnobservableRenderException::class);
        $this->expectExceptionMessage('the host defines component_image_text()');
        $sg->renderObserved('component', 'linked');
    }

    #[Test]
    public function a_concrete_name_of_a_hidden_component_still_counts(): void
    {
        // components.include hides image-text, but the listed `outer` calls it.
        $twig = new Environment(new ArrayLoader());
        $twig->addFunction(new TwigFunction('component_image_text', static fn(): string => 'host'));
        $sg = Styleguide::fromYaml(dirname(self::YAML) . '/styleguide-include.yaml', ['twig' => $twig]);

        $this->expectException(UnobservableRenderException::class);
        $this->expectExceptionMessage('the host defines component_image_text()');
        $sg->renderObserved('component', 'outer');
    }

    #[Test]
    public function a_concrete_name_of_an_entry_without_a_template_still_counts(): void
    {
        // ADR-0009: `only-yaml` is an entry with a marker file and no
        // `<id>.twig`, so the loader does not resolve it; the parser does.
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new UrlExtension());
        $twig->addFunction(new TwigFunction('page_only_yaml', static fn(): string => 'host'));
        $sg = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        $this->expectException(UnobservableRenderException::class);
        $this->expectExceptionMessage('the host defines page_only_yaml()');
        $sg->renderObserved('component', 'linked');
    }

    #[Test]
    public function doctor_reports_an_unobservable_render_as_a_notice(): void
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new UrlExtension());
        $twig->addFunction(new TwigFunction('component_*', static fn(string $name): string => 'host:' . $name));
        $sg = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        $findings = (new Doctor())->runFor($sg, self::YAML);
        $notChecked = array_values(array_filter(
            $findings,
            static fn($f): bool => str_starts_with($f->message, 'The render was not checked'),
        ));

        self::assertCount(1, $notChecked);
        self::assertSame('render', $notChecked[0]->check);
        foreach ($findings as $finding) {
            self::assertFalse($finding->severity->failsBuild(), $finding->message);
        }
    }

    #[Test]
    public function a_host_helper_that_names_no_entry_does_not_make_render_observed_refuse(): void
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new UrlExtension());
        $twig->addFunction(new TwigFunction('page_title', static fn(): string => 'Title'));
        $twig->addFunction(new TwigFunction('component_exists', static fn(): bool => true));
        $sg = Styleguide::fromYaml(self::YAML, ['twig' => $twig]);

        self::assertArrayHasKey('html', $sg->renderObserved('component', 'linked'));
    }

    #[Test]
    public function a_host_component_function_does_not_replace_the_render_path(): void
    {
        // component_* and page_* are the catalogue's render path (ADR-0011):
        // the package keeps its own over a host extension, and the trace stays
        // usable.
        $host = new class extends AbstractExtension {
            public function getFunctions(): array
            {
                return [
                    new TwigFunction('component_*', static fn(string $name): string => 'host:' . $name),
                    new TwigFunction('page_*', static fn(string $name): string => 'host:' . $name),
                ];
            }
        };
        $sg = Styleguide::fromYaml(self::YAML, ['twig_extensions' => [$host, new UrlExtension()]]);

        $html = trim($sg->renderTemplate('@component/host-helpers/component-call.twig'));
        self::assertStringNotContainsString('host:linked', $html);
        self::assertStringContainsString('<a href=', $html);
        self::assertSame([], $sg->diagnostics()['shadowed']);
        self::assertArrayHasKey('html', $sg->renderObserved('component', 'linked'));
    }
}
