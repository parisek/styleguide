<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * scripts/release-guard.py holds the checks of the two release workflows. Each
 * test runs it as a real subprocess on a small git history with a bare remote.
 */
final class ReleaseGuardTest extends TestCase
{
    private string $dir;
    private string $repo;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/release-guard-' . bin2hex(random_bytes(4));
        $this->repo = $this->dir . '/work';
        mkdir($this->dir);
        $this->exec(['git', 'init', '-q', '--bare', '-b', 'main', $this->dir . '/remote.git']);
        $this->exec(['git', 'init', '-q', '-b', 'main', $this->repo]);
        $this->git('remote', 'add', 'origin', $this->dir . '/remote.git');
    }

    protected function tearDown(): void
    {
        $this->exec(['rm', '-rf', $this->dir]);
    }

    /**
     * @param list<string> $cmd
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function exec(array $cmd): array
    {
        // No setting of the machine, such as signed tags, may change the result.
        $env = ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1'] + getenv();
        foreach (['AUTHOR', 'COMMITTER'] as $role) {
            $env["GIT_{$role}_NAME"] = 'Test';
            $env["GIT_{$role}_EMAIL"] = 'test@example.com';
        }
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($proc);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($proc), $stdout, $stderr];
    }

    private function git(string ...$args): string
    {
        [$code, $stdout, $stderr] = $this->exec(['git', '-C', $this->repo, ...array_values($args)]);
        self::assertSame(0, $code, $stderr);

        return trim($stdout);
    }

    /**
     * @return array{int, string, string}
     */
    private function guard(string ...$args): array
    {
        return $this->exec(['python3', '-I', __DIR__ . '/../scripts/release-guard.py', '--repo', $this->repo, ...array_values($args)]);
    }

    private function commit(string $changelog): string
    {
        file_put_contents($this->repo . '/CHANGELOG.md', $changelog);
        $this->git('add', '.');
        $this->git('commit', '-q', '--allow-empty', '-m', 'change');

        return $this->git('rev-parse', 'HEAD');
    }

    /** A release as Stamp Release leaves it: the stamped file and its tag. */
    private function release(string $version, ?string $notes = null): void
    {
        $this->commit("# Changelog\n\n## [Unreleased]\n\n## [$version] - 2026-01-01\n\n" . ($notes ?? "- notes of $version") . "\n\n[$version]: https://example.com/$version\n");
        $this->git('tag', "v$version");
    }

    /** Work after a release, pushed to main with every tag. */
    private function unreleased(string $notes = "### Fixed\n\n- a fix"): string
    {
        $sha = $this->commit("# Changelog\n\n## [Unreleased]\n\n$notes\n\n## [1.0.0] - 2026-01-01\n\n- old\n");
        $this->push();

        return $sha;
    }

    private function push(): void
    {
        $this->git('push', '-q', '--tags', 'origin', 'HEAD:main');
        $this->git('fetch', '-q', 'origin');
    }

    /**
     * @param array<string, mixed> $run differences from the green run of $sha
     * @return array<string, mixed>
     */
    private static function ci(string $sha, array $run = []): array
    {
        return $run + ['head_sha' => $sha, 'head_branch' => 'main', 'event' => 'push', 'run_number' => 5, 'status' => 'completed', 'conclusion' => 'success'];
    }

    /**
     * @param list<array<string, mixed>> $runs
     * @return array{int, string, string}
     */
    private function stamp(string $version, string $sha, array $runs, string $ref = 'refs/heads/main'): array
    {
        file_put_contents($this->dir . '/runs.json', json_encode(['workflow_runs' => $runs], JSON_THROW_ON_ERROR));

        return $this->guard('stamp', '--version', $version, '--ref', $ref, '--sha', $sha, '--runs', $this->dir . '/runs.json');
    }

    /** @param array{int, string, string} $result */
    private static function assertRefused(string $message, array $result): void
    {
        self::assertSame(1, $result[0], $result[1]);
        self::assertStringStartsWith('::error::', $result[2]);
        self::assertStringContainsString($message, $result[2]);
        self::assertSame('', $result[1]);
    }

    #[Test]
    public function a_green_main_with_notes_can_be_stamped(): void
    {
        $this->release('1.0.0');
        $sha = $this->unreleased();

        self::assertSame([0, "1.1.0 can be stamped on $sha.\n", ''], $this->stamp('1.1.0', $sha, [self::ci($sha)]));
    }

    #[Test]
    public function a_tests_run_by_hand_on_main_counts(): void
    {
        $sha = $this->unreleased();

        self::assertSame(0, $this->stamp('1.1.0', $sha, [self::ci($sha, ['event' => 'workflow_dispatch'])])[0]);
        self::assertRefused('no Tests run', $this->stamp('1.1.0', $sha, [self::ci($sha, ['event' => 'workflow_dispatch', 'head_branch' => 'feature'])]));
    }

    #[Test]
    public function the_first_release_can_be_stamped(): void
    {
        $sha = $this->unreleased();

        self::assertSame(0, $this->stamp('0.1.0', $sha, [self::ci($sha)])[0]);
    }

    #[Test]
    public function another_branch_than_main_is_refused(): void
    {
        $sha = $this->unreleased();

        self::assertRefused('on main only', $this->stamp('1.1.0', $sha, [self::ci($sha)], 'refs/heads/feature'));
    }

    #[Test]
    public function a_checkout_of_another_commit_is_refused(): void
    {
        $sha = $this->unreleased();
        $this->commit('later');

        self::assertRefused('the checkout is at', $this->stamp('1.1.0', $sha, [self::ci($sha)]));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, string}>
     */
    public static function notGreen(): iterable
    {
        yield 'no run' => [[], 'no Tests run'];
        yield 'another commit' => [[['head_sha' => str_repeat('a', 40)]], 'no Tests run'];
        yield 'a pull request' => [[['event' => 'pull_request']], 'no Tests run'];
        yield 'another branch' => [[['head_branch' => 'feature']], 'no Tests run'];
        yield 'failed' => [[['conclusion' => 'failure']], '`failure`'];
        yield 'cancelled' => [[['conclusion' => 'cancelled']], '`cancelled`'];
        yield 'still running' => [[['status' => 'in_progress', 'conclusion' => null]], '`in_progress`'];
        yield 'green, then failed' => [[['run_number' => 5], ['run_number' => 6, 'conclusion' => 'failure']], '`failure`'];
    }

    /** @param list<array<string, mixed>> $runs */
    #[Test]
    #[DataProvider('notGreen')]
    public function a_commit_without_a_green_run_is_refused(array $runs, string $message): void
    {
        $sha = $this->unreleased();

        self::assertRefused($message, $this->stamp('1.1.0', $sha, array_map(static fn(array $run) => self::ci($sha, $run), $runs)));
    }

    #[Test]
    public function an_answer_that_is_not_a_list_of_runs_is_refused(): void
    {
        $sha = $this->unreleased();
        file_put_contents($this->dir . '/bad.json', '{"message": "Not Found"}');

        self::assertRefused('cannot read the Tests runs', $this->guard('stamp', '--version', '1.1.0', '--ref', 'refs/heads/main', '--sha', $sha, '--runs', $this->dir . '/bad.json'));
    }

    #[Test]
    #[DataProvider('badVersions')]
    public function a_version_of_another_form_is_refused(string $version): void
    {
        $sha = $this->unreleased();

        self::assertRefused('must be X.Y.Z', $this->stamp($version, $sha, [self::ci($sha)]));
        self::assertRefused('must be vX.Y.Z', $this->guard('resolve', '--tag', "v$version"));
    }

    /** @return iterable<array{string}> */
    public static function badVersions(): iterable
    {
        foreach (['v1.1.0', '1.1', '01.1.0', '1.1.0-beta', "1.1.0\n", "1.1.0\nprev_tag=x", '1.1.0 ', '١.1.0'] as $version) {
            yield json_encode($version, JSON_THROW_ON_ERROR) => [$version];
        }
    }

    #[Test]
    public function a_released_or_lower_version_is_refused(): void
    {
        $this->release('1.0.0');
        $this->release('1.10.0');
        $sha = $this->unreleased();

        self::assertRefused('already exists', $this->stamp('1.10.0', $sha, [self::ci($sha)]));
        self::assertRefused('not above the newest release v1.10.0', $this->stamp('1.9.0', $sha, [self::ci($sha)]));
        self::assertSame(0, $this->stamp('1.11.0', $sha, [self::ci($sha)])[0]);
    }

    #[Test]
    public function headings_and_links_alone_are_no_notes(): void
    {
        $sha = $this->unreleased("### Fixed\n\n[1.0.0]: https://example.com");

        self::assertRefused('`## [Unreleased]` section of CHANGELOG.md is empty', $this->stamp('1.1.0', $sha, [self::ci($sha)]));
    }

    /** Two runs start on the same commit; the first one pushes, then the second checks. */
    #[Test]
    public function the_second_of_two_runs_is_refused(): void
    {
        $sha = $this->unreleased();
        self::assertSame([0, '', ''], $this->guard('race', '--version', '1.1.0', '--sha', $sha));

        $this->release('1.1.0');
        $this->push();
        $this->git('tag', '-d', 'v1.1.0');

        self::assertRefused('tag v1.1.0 already exists', $this->guard('race', '--version', '1.1.0', '--sha', $sha));
        self::assertRefused('main moved', $this->guard('race', '--version', '1.2.0', '--sha', $sha));

        $this->git('checkout', '-q', $sha);
        self::assertRefused('main moved', $this->stamp('1.2.0', $sha, [self::ci($sha)]));
    }

    /** Another release line, or a tag by hand, while this run was going. */
    #[Test]
    public function a_higher_release_that_only_the_remote_has_is_refused(): void
    {
        $this->release('1.0.0');
        $sha = $this->unreleased();
        $this->git('push', '-q', 'origin', 'HEAD:refs/tags/v2.0.0');

        self::assertRefused('not above the newest release v2.0.0', $this->guard('race', '--version', '1.1.0', '--sha', $sha));
        self::assertRefused('not above the newest release v2.0.0', $this->stamp('1.1.0', $sha, [self::ci($sha)]));
        self::assertSame(0, $this->guard('race', '--version', '2.1.0', '--sha', $sha)[0]);
    }

    #[Test]
    public function a_tag_name_with_a_space_character_is_not_two_tags(): void
    {
        $this->release('1.0.0');
        $this->git('tag', "vodd\u{00A0}x1.0.5");
        $this->release('1.1.0');
        $this->push();

        self::assertSame([0, "tag=v1.1.0\nprev_tag=v1.0.0\n", ''], $this->guard('resolve', '--tag', 'v1.1.0'));
    }

    /** @return array<string, array<string, mixed>> the steps of a workflow with one job, by name or action */
    private static function steps(string $workflow): array
    {
        $data = Yaml::parseFile(__DIR__ . "/../.github/workflows/$workflow");
        self::assertIsArray($data);
        self::assertCount(1, $data['jobs']);
        $steps = [];
        foreach (current($data['jobs'])['steps'] as $step) {
            $steps[$step['name'] ?? explode('@', $step['uses'])[0]] = $step;
        }

        return $steps;
    }

    #[Test]
    public function the_workflows_ask_the_guard_before_they_write_and_install_nothing(): void
    {
        $steps = self::steps('release-stamp.yml');
        $names = array_keys($steps);
        self::assertSame(['actions/checkout', 'Check the version, the revision, its CI and the notes'], array_slice($names, 0, 2));
        self::assertSame('${{ github.sha }}', $steps['actions/checkout']['with']['ref']);
        self::assertStringContainsString('release-guard.py stamp ', $steps[$names[1]]['run']);
        self::assertSame(['Resolve tag and previous tag'], array_slice(array_keys(self::steps('release.yml')), 1, 1));
        self::assertStringContainsString('release-guard.py resolve ', self::steps('release.yml')['Resolve tag and previous tag']['run']);
        foreach ([$steps, self::steps('release.yml')] as $all) {
            self::assertCount(1, array_filter($all, static fn(array $step) => isset($step['uses'])), 'Only the checkout is an action.');
            self::assertDoesNotMatchRegularExpression('/\b(composer|npm|npx|pip|apt-get)\b/', implode("\n", array_column($all, 'run')));
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function mainAtThePush(): iterable
    {
        yield 'still there' => ['', true];
        yield 'gone back' => ['git push -q -f origin HEAD~2:refs/heads/main', false];
        yield 'gone on' => ['git push -q origin $(git commit-tree -p HEAD~1 -m other HEAD~1^{tree}):refs/heads/main', false];
        yield 'the tag came' => ['git push -q origin HEAD~1:refs/tags/v1.1.0', false];
    }

    /** Runs the real push step; the last moment before the push is ours. */
    #[Test]
    #[DataProvider('mainAtThePush')]
    public function the_push_lands_only_on_the_checked_commit(string $moment, bool $lands): void
    {
        $this->release('1.0.0');
        $sha = $this->unreleased();
        file_put_contents($this->repo . '/CHANGELOG.md', 'stamped');
        $bin = $this->dir . '/bin';
        mkdir($bin);
        file_put_contents("$bin/python3", "#!/bin/sh\nset -e\necho \"\$@\" > '{$this->dir}/guard'\n$moment\n");
        chmod("$bin/python3", 0755);
        $refs = fn(): string => $this->exec(['git', '-C', $this->dir . '/remote.git', 'show-ref'])[1];
        $run = self::steps('release-stamp.yml')['Commit, tag, push']['run'];

        // The shell that GitHub uses for a run step.
        [$code, $stdout, $stderr] = $this->exec(['env', "PATH=$bin:" . getenv('PATH'), 'VERSION=1.1.0', "SHA=$sha", 'bash', '-e', '-c', "cd '{$this->repo}'\n$run"]);

        self::assertSame("scripts/release-guard.py race --version 1.1.0 --sha $sha\n", file_get_contents($this->dir . '/guard'));
        $release = $this->git('rev-parse', 'HEAD');
        self::assertSame($lands, $code === 0, $stderr);
        self::assertSame($lands, str_contains($refs(), "$release refs/heads/main"));
        self::assertSame($lands, str_contains($refs(), "$release refs/tags/v1.1.0"));
        if (!$lands) {
            self::assertStringContainsString('::error::the push was refused', $stdout);
        }
    }

    #[Test]
    public function the_previous_tag_is_the_highest_one_below_in_the_history(): void
    {
        $this->release('1.9.0');
        $this->release('1.10.0');
        $this->git('tag', 'v1.10.1-rc.1');
        $this->release('1.11.0');
        // A release of another line: not in the history of 1.11.0.
        $this->git('checkout', '-q', '-b', 'old', 'v1.10.0');
        $this->release('1.10.5');
        $this->git('checkout', '-q', 'main');
        $this->push();

        self::assertSame([0, "tag=v1.9.0\nprev_tag=\n", ''], $this->guard('resolve', '--tag', 'v1.9.0'));
        self::assertSame([0, "tag=v1.10.0\nprev_tag=v1.9.0\n", ''], $this->guard('resolve', '--tag', 'v1.10.0'));
        self::assertSame([0, "tag=v1.11.0\nprev_tag=v1.10.0\n", ''], $this->guard('resolve', '--tag', 'v1.11.0'));
        self::assertRefused('v1.10.5 is not on main', $this->guard('resolve', '--tag', 'v1.10.5'));
        self::assertRefused('v1.12.0 does not exist', $this->guard('resolve', '--tag', 'v1.12.0'));
    }

    #[Test]
    public function the_notes_are_those_of_the_tag(): void
    {
        $this->release('1.0.0', "### Added\n\n- first");
        $this->release('1.1.0');
        // 1.1.10 starts with the same text as 1.1.1.
        $this->release('1.1.10', '- ten');
        $this->git('tag', 'v1.1.1');
        $this->release('1.2.0', '### Fixed');
        $this->push();

        self::assertSame([0, "### Added\n\n- first\n", ''], $this->guard('notes', '--tag', 'v1.0.0'));
        self::assertRefused('no `## [1.1.1]` section', $this->guard('resolve', '--tag', 'v1.1.1'));
        self::assertRefused('`## [1.2.0]` section of CHANGELOG.md is empty', $this->guard('resolve', '--tag', 'v1.2.0'));
    }

    #[Test]
    public function a_shallow_checkout_is_refused(): void
    {
        $this->release('1.0.0');
        $this->release('1.1.0');
        $this->push();
        $this->exec(['git', 'clone', '-q', '--depth', '1', 'file://' . $this->dir . '/remote.git', $this->dir . '/shallow']);
        $this->repo = $this->dir . '/shallow';

        self::assertRefused('shallow', $this->guard('resolve', '--tag', 'v1.1.0'));
    }
}
