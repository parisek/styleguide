<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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
