<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * scripts/ui-contract.py copies the UI contract into a receiver. Each test runs
 * it as a real subprocess on a small git history and a receiver folder.
 */
final class UiContractSyncTest extends TestCase
{
    private string $dir;
    private string $repo;
    private string $copy;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ui-contract-' . bin2hex(random_bytes(4));
        $this->repo = $this->dir . '/source';
        $this->copy = $this->dir . '/copy';
        mkdir($this->copy, 0777, true);
        mkdir($this->repo . '/frontend/ui-contract', 0777, true);
        $this->exec(['git', 'init', '-q', '-b', 'main', $this->repo]);
        file_put_contents($this->repo . '/LICENSE', "MIT\n");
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
        // No setting of the machine, such as signed commits, may change the result.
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
     * Commit a contract and put it on origin/main.
     *
     * @param array<string, string> $files
     * @param list<string>|null     $listed what contract.json lists, when not the files
     */
    private function contract(string $version, array $files, ?array $listed = null, bool $onMain = true): string
    {
        $folder = $this->repo . '/frontend/ui-contract/';
        foreach ($files as $name => $content) {
            file_put_contents($folder . $name, $content);
        }
        file_put_contents($folder . 'contract.json', json_encode(['version' => $version, 'files' => $listed ?? array_keys($files)], JSON_THROW_ON_ERROR));
        $this->git('add', '.');
        $this->git('commit', '-q', '-m', $version);
        if ($onMain) {
            $this->git('update-ref', 'refs/remotes/origin/main', 'HEAD');
        }

        return $this->git('rev-parse', 'HEAD');
    }

    /** @return array{int, string, string} */
    private function tool(string $command, string ...$args): array
    {
        return $this->exec(['python3', '-I', __DIR__ . '/../scripts/ui-contract.py', '--repo', $this->repo, $command, '--to', $this->copy, ...array_values($args)]);
    }

    private function sync(string ...$args): void
    {
        [$code, , $stderr] = $this->tool('sync', ...$args);
        self::assertSame(0, $code, $stderr);
    }

    /** @return array<string, string> name => content of the copy */
    private function copied(): array
    {
        $files = [];
        foreach (array_diff((array) scandir($this->copy), ['.', '..']) as $name) {
            $files[(string) $name] = (string) file_get_contents($this->copy . '/' . $name);
        }

        return $files;
    }

    private function assertStops(string $message, string $command = 'sync', string ...$args): void
    {
        $before = $this->copied();
        [$code, $stdout, $stderr] = $this->tool($command, ...$args);
        self::assertSame(1, $code, $stdout);
        self::assertStringContainsString($message, $stderr);
        self::assertStringNotContainsString('Traceback', $stderr);
        self::assertSame($before, $this->copied(), 'A refused run writes nothing.');
    }

    /** @param array<string, mixed> $change */
    private function editProvenance(array $change): void
    {
        $path = $this->copy . '/provenance.json';
        $data = (array) json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        file_put_contents($path, json_encode($change + $data, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function the_first_copy_holds_the_listed_files_the_licence_and_the_source(): void
    {
        $commit = $this->contract('0.1.0', ['tokens.css' => "a\r\n", 'notes.txt' => 'no'], ['tokens.css']);
        $this->sync();

        $files = $this->copied();
        self::assertSame(['LICENSE', 'contract.json', 'provenance.json', 'tokens.css'], array_keys($files));
        self::assertSame("a\r\n", $files['tokens.css']);
        self::assertSame("MIT\n", $files['LICENSE']);
        self::assertSame([
            'repository' => 'https://github.com/parisek/styleguide',
            'commit' => $commit,
            'contractVersion' => '0.1.0',
            'sha256' => ['tokens.css' => hash('sha256', "a\r\n"), 'contract.json' => hash('sha256', $files['contract.json'])],
            'localChanges' => [],
        ], json_decode($files['provenance.json'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->tool('check')[0]);
    }

    #[Test]
    public function the_working_tree_of_the_source_is_not_read(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'committed']);
        file_put_contents($this->repo . '/frontend/ui-contract/tokens.css', 'draft');
        $this->sync();
        self::assertSame('committed', $this->copied()['tokens.css']);
    }

    #[Test]
    public function an_update_replaces_adds_and_removes_and_is_repeatable(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a', 'old.css' => 'old']);
        $this->sync();
        file_put_contents($this->copy . '/own.css', 'of the receiver');
        $this->contract('0.2.0', ['tokens.css' => 'b', 'new.css' => 'new']);

        [$code, $stdout] = $this->tool('check');
        self::assertSame(0, $code, 'An older version is allowed.');
        self::assertStringContainsString('0.2.0 is available', $stdout);

        $this->sync();
        $files = $this->copied();
        self::assertSame(['LICENSE', 'contract.json', 'new.css', 'own.css', 'provenance.json', 'tokens.css'], array_keys($files));
        self::assertSame('b', $files['tokens.css']);
        self::assertSame('of the receiver', $files['own.css']);

        $this->sync();
        self::assertSame($files, $this->copied());
    }

    #[Test]
    public function a_later_commit_without_a_contract_change_keeps_the_copy(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        $files = $this->copied();
        file_put_contents($this->repo . '/other', 'x');
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        self::assertSame($files, $this->copied());
    }

    #[Test]
    public function an_edited_or_missing_file_stops_both_commands(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        $this->contract('0.2.0', ['tokens.css' => 'b']);

        file_put_contents($this->copy . '/tokens.css', 'mine');
        $this->assertStops('tokens.css');
        $this->assertStops('tokens.css is not the recorded file', 'check');
        unlink($this->copy . '/tokens.css');
        $this->assertStops('tokens.css');
        $this->assertStops('tokens.css', 'check');
    }

    #[Test]
    public function an_edit_with_a_new_hash_in_the_record_is_found_by_check(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        file_put_contents($this->copy . '/tokens.css', 'mine');
        $contract = hash('sha256', $this->copied()['contract.json']);
        $this->editProvenance(['sha256' => ['tokens.css' => hash('sha256', 'mine'), 'contract.json' => $contract]]);
        $this->assertStops('does not match commit', 'check');
    }

    #[Test]
    public function listed_local_changes_stop_an_update(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        $this->editProvenance(['localChanges' => ['a wider pill']]);
        $this->contract('0.2.0', ['tokens.css' => 'b']);
        $this->assertStops('local changes');
    }

    #[Test]
    public function files_that_nobody_recorded_are_not_replaced(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        file_put_contents($this->copy . '/tokens.css', 'mine');
        file_put_contents($this->copy . '/LICENSE', 'other');
        $this->assertStops('tokens.css, LICENSE');
        $this->assertStops('no provenance.json', 'check');
    }

    #[Test]
    public function the_licence_follows_the_source_unless_it_was_edited(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        file_put_contents($this->repo . '/LICENSE', "MIT 2027\n");
        $this->contract('0.2.0', ['tokens.css' => 'b']);

        file_put_contents($this->copy . '/LICENSE', 'other');
        $this->assertStops('LICENSE');
        $this->assertStops('LICENSE', 'check');
        file_put_contents($this->copy . '/LICENSE', "MIT\n");
        $this->sync();
        self::assertSame("MIT 2027\n", $this->copied()['LICENSE']);
    }

    #[Test]
    public function a_lower_version_and_a_change_without_a_new_version_are_refused(): void
    {
        $first = $this->contract('0.9.0', ['tokens.css' => 'a']);
        $this->contract('0.10.0', ['tokens.css' => 'b']);
        $this->sync();
        $this->assertStops('the copy has version 0.10.0', 'sync', '--ref', $first);
        $this->contract('0.10.0', ['tokens.css' => 'c']);
        $this->assertStops('version is still 0.10.0');
    }

    #[Test]
    public function a_commit_that_is_not_on_main_is_refused(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $draft = $this->contract('0.2.0', ['tokens.css' => 'b'], null, false);
        $this->assertStops('not on origin/main', 'sync', '--ref', $draft);
        $this->assertStops('rev-parse failed', 'sync', '--ref=--all');
    }

    /** @return iterable<string, array{list<string>}> */
    public static function unsafeNames(): iterable
    {
        yield 'a parent folder' => [['../tokens.css']];
        yield 'an absolute path' => [['/tmp/tokens.css']];
        yield 'a sub folder' => [['a/tokens.css']];
        yield 'our record' => [['provenance.json']];
        yield 'no file' => [[]];
    }

    /** @param list<string> $names */
    #[Test]
    #[DataProvider('unsafeNames')]
    public function a_list_that_leaves_the_folder_is_refused(array $names): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a'], $names);
        $this->assertStops('contract.json lists');
    }

    #[Test]
    public function a_record_cannot_name_a_file_outside_the_copy(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        file_put_contents($this->dir . '/victim', 'keep');
        $this->editProvenance(['sha256' => ['../victim' => hash('sha256', 'keep')]]);
        $this->contract('0.2.0', ['tokens.css' => 'b']);
        $this->assertStops('no list of hashes');
        self::assertFileExists($this->dir . '/victim');
    }

    #[Test]
    public function a_link_in_the_copy_is_not_written_through(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        file_put_contents($this->dir . '/victim', 'keep');
        symlink($this->dir . '/victim', $this->copy . '/tokens.css');
        $this->assertStops('not a regular file');
        self::assertSame('keep', file_get_contents($this->dir . '/victim'));
    }
}
