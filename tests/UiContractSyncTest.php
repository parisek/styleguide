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
        $this->copy = $this->dir . '/receiver/copy';
        mkdir($this->copy, 0777, true);
        mkdir($this->repo . '/frontend/ui-contract', 0777, true);
        $this->exec(['git', 'init', '-q', '-b', 'main', $this->repo]);
        $this->exec(['git', 'init', '-q', '-b', 'main', $this->dir . '/receiver']);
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
        // A git hook that runs the suite names its own repository here.
        unset($env['GIT_DIR'], $env['GIT_WORK_TREE'], $env['GIT_INDEX_FILE']);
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

    private function saveCopy(): void
    {
        $this->exec(['git', '-C', $this->dir . '/receiver', 'add', '-A']);
        $this->exec(['git', '-C', $this->dir . '/receiver', 'commit', '-q', '-m', 'copy']);
    }

    private function sync(string ...$args): void
    {
        $this->saveCopy();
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
        $this->saveCopy();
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

        $this->saveCopy();
        self::assertStringContainsString('0.1.0 -> 0.2.0', $said = $this->tool('sync')[1]);
        self::assertStringContainsString('removed old.css', $said);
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
    public function an_edit_with_a_new_hash_in_the_record_stops_both_commands(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        file_put_contents($this->copy . '/tokens.css', 'mine');
        $contract = hash('sha256', $this->copied()['contract.json']);
        $this->editProvenance(['sha256' => ['tokens.css' => hash('sha256', 'mine'), 'contract.json' => $contract]]);
        $this->contract('0.2.0', ['tokens.css' => 'b']);
        $this->assertStops('does not match commit', 'check');
        $this->assertStops('does not match commit');
    }

    #[Test]
    public function a_file_of_the_receiver_in_the_record_is_not_removed(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        file_put_contents($this->copy . '/mine.css', 'mine');
        $hashes = ['tokens.css' => hash('sha256', 'a'), 'contract.json' => hash('sha256', $this->copied()['contract.json'])];
        $this->editProvenance(['sha256' => $hashes + ['mine.css' => hash('sha256', 'mine')]]);
        $this->contract('0.2.0', ['tokens.css' => 'b']);
        $this->assertStops('does not match commit');
    }

    #[Test]
    public function a_new_file_does_not_replace_one_of_the_receiver(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        $this->contract('0.2.0', ['tokens.css' => 'b', 'own.css' => 'new']);
        foreach (['mine', 'new'] as $content) {
            file_put_contents($this->copy . '/own.css', $content);
            $this->assertStops('already there and not from the source: own.css');
        }
    }

    #[Test]
    public function a_name_that_changes_its_case_only_is_refused(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        $this->git('mv', 'frontend/ui-contract/tokens.css', 'frontend/ui-contract/Tokens.css');
        $this->contract('0.2.0', [], ['Tokens.css']);
        $this->assertStops('only the case');
    }

    #[Test]
    public function a_copy_that_git_cannot_bring_back_is_not_touched(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        $this->saveCopy();
        $this->contract('0.2.0', ['tokens.css' => 'b']);
        $copy = $this->copied();

        file_put_contents($this->copy . '/draft', 'x');
        self::assertStringContainsString('uncommitted changes', $this->tool('sync')[2]);
        unlink($this->copy . '/draft');
        $this->exec(['git', '-C', $this->copy, 'rm', '-q', '--cached', 'tokens.css']);
        file_put_contents($this->dir . '/receiver/.gitignore', "tokens.css\n");
        $this->saveCopy();
        self::assertStringContainsString('ls-files failed', $this->tool('sync')[2]);
        $this->exec(['rm', '-rf', $this->dir . '/receiver/.git']);
        self::assertStringContainsString('status failed', $this->tool('sync')[2]);
        self::assertSame($copy, $this->copied());
    }

    #[Test]
    public function only_the_named_checkout_and_its_real_commits_are_read(): void
    {
        $commit = $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->git('replace', $commit, $this->contract('0.1.0', ['tokens.css' => 'draft'], null, false));
        $this->saveCopy();
        [$code, , $stderr] = $this->exec(['env', 'GIT_DIR=' . $this->dir . '/none', 'python3', '-I', __DIR__ . '/../scripts/ui-contract.py', '--repo', $this->repo, 'sync', '--to', $this->copy]);
        self::assertSame(0, $code, $stderr);
        self::assertSame('a', $this->copied()['tokens.css']);
    }

    #[Test]
    public function another_name_of_a_replaced_file_keeps_its_content(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        link($this->copy . '/tokens.css', $this->dir . '/other-name');
        $this->contract('0.2.0', ['tokens.css' => 'b']);
        $this->sync();
        self::assertSame('b', $this->copied()['tokens.css']);
        self::assertSame('a', file_get_contents($this->dir . '/other-name'));
    }

    #[Test]
    public function a_folder_and_a_link_in_the_source_are_refused(): void
    {
        $folder = $this->repo . '/frontend/ui-contract';
        mkdir("$folder/sub");
        file_put_contents("$folder/sub/a", 'a');
        $this->contract('0.1.0', [], ['sub']);
        $this->assertStops('sub is not a regular file');
        symlink('contract.json', "$folder/link.css");
        $this->contract('0.2.0', [], ['link.css']);
        $this->assertStops('link.css is not a regular file');
    }

    #[Test]
    public function check_says_what_the_source_has_beyond_the_version(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        file_put_contents($this->repo . '/LICENSE', "MIT 2027\n");
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        self::assertStringContainsString('another LICENSE', $this->tool('check')[1]);
        $this->contract('0.1.0', ['tokens.css' => 'b']);
        self::assertStringContainsString('without a new version', $this->tool('check')[1]);
    }

    #[Test]
    public function listed_local_changes_stop_an_update(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        $this->editProvenance(['localChanges' => ['a wider pill']]);
        $this->contract('0.2.0', ['tokens.css' => 'b']);
        $this->assertStops('local changes');
        $this->assertStops('local changes', 'check');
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
    public function an_update_that_broke_off_can_be_restored_with_git(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a', 'old.css' => 'old']);
        $this->sync();
        $this->saveCopy();
        $before = $this->copied();
        $this->contract('0.2.0', ['tokens.css' => 'b', 'z.css' => 'z']);
        // The disk fails at the last file, which must be the record.
        $script = realpath(__DIR__ . '/../scripts/ui-contract.py');
        $run = <<<'PY'
            import importlib.util, os, sys
            spec = importlib.util.spec_from_file_location("tool", sys.argv.pop(1))
            tool = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(tool)
            real, done = os.replace, []
            def replace(source, target):
                if len(done) == 4:
                    raise OSError("full")
                done.append(target)
                real(source, target)
            os.replace = replace
            sys.exit(tool.main())
            PY;
        [$code, , $stderr] = $this->exec(['python3', '-I', '-B', '-c', $run, (string) $script, '--repo', $this->repo, 'sync', '--to', $this->copy]);
        self::assertSame([1, "ui-contract: full\n"], [$code, $stderr]);
        self::assertSame($before['provenance.json'], $this->copied()['provenance.json']);
        self::assertSame('b', $this->copied()['tokens.css']);

        [$code, , $stderr] = $this->tool('sync');
        self::assertSame(1, $code);
        self::assertStringContainsString('uncommitted changes', $stderr);
        $this->exec(['git', '-C', $this->copy, 'checkout', '-q', '.']);
        $this->exec(['git', '-C', $this->copy, 'clean', '-qfd', '.']);
        self::assertSame($before, $this->copied());
        $this->sync();
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badRecords(): iterable
    {
        yield 'a key of the receiver' => [['note' => 'mine'], 'would drop: note'];
        yield 'another source' => [['repository' => 'https://example.com/x'], 'another source'];
        yield 'a short commit' => [['commit' => 'abc1234'], 'no full commit'];
        yield 'another version' => [['contractVersion' => '0.0.9'], 'does not match commit'];
        yield 'the licence among the hashes' => [['sha256' => ['LICENSE' => 'x']], 'no list of hashes'];
        yield 'itself among the hashes' => [['sha256' => ['provenance.json' => 'x']], 'no list of hashes'];
    }

    /** @param array<string, mixed> $change */
    #[Test]
    #[DataProvider('badRecords')]
    public function a_wrong_record_stops_both_commands(array $change, string $message): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        $this->sync();
        $this->editProvenance($change);
        $this->assertStops($message);
        $this->assertStops($message, 'check');
    }

    #[Test]
    public function a_folder_that_is_a_link_is_refused(): void
    {
        $this->contract('0.1.0', ['tokens.css' => 'a']);
        rename($this->copy, $this->dir . '/real');
        symlink($this->dir . '/real', $this->copy);
        $this->assertStops('is not a folder');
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
        yield 'our record on a disk that ignores case' => [['Provenance.json']];
        yield 'the licence' => [['license']];
        yield 'the list itself' => [['Contract.json']];
        yield 'one file twice' => [['tokens.css', 'Tokens.css']];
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
