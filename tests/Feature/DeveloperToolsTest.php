<?php

namespace Tests\Feature;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class DeveloperToolsTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'zero-rpg-fixture-'.bin2hex(random_bytes(16)).'.sqlite';
        $this->travelTo(Carbon::parse('2026-01-01 11:00:00'));
    }

    protected function tearDown(): void
    {
        if (isset($this->path) && is_file($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    public static function profiles(): array
    {
        return [
            ['new', 1], ['advanced', 5], ['repair-deficit', 10],
            ['full-ssd', 15], ['active-expedition', 20],
        ];
    }

    #[DataProvider('profiles')]
    public function test_profile_is_created_and_read_only_diagnostics_accept_it(string $profile, int $level): void
    {
        $this->artisan('game:make-fixture', [
            '--database' => $this->path, '--profile' => $profile, '--level' => $level,
        ])->assertSuccessful();

        $pdo = new PDO('sqlite:'.$this->path, options: [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        $robot = $pdo->query('SELECT * FROM robots')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($level, $robot['level']);
        $this->assertSame(1, $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $this->assertSame(1, $pdo->query('SELECT COUNT(*) FROM bases')->fetchColumn());
        if ($profile === 'repair-deficit') {
            $this->assertSame(1, $robot['integrity']);
            $this->assertSame(0, $pdo->query('SELECT COUNT(*) FROM inventories')->fetchColumn());
        }
        if ($profile === 'full-ssd') {
            $this->assertSame($robot['ssd'], $pdo->query('SELECT amount FROM inventories')->fetchColumn());
        }
        if ($profile === 'active-expedition') {
            $this->assertSame('in_progress', $pdo->query('SELECT status FROM expeditions')->fetchColumn());
            $this->assertSame($robot['battery'] + 80, 100 + 5 * ($level - 1));
        }
        $pdo = null;
        $before = hash_file('sha256', $this->path);
        $this->assertSame([0, ['violations' => 0, 'findings' => []]], $this->diagnose());
        $this->assertSame($before, hash_file('sha256', $this->path));
        $this->artisan('game:make-fixture', ['--database' => $this->path])->assertExitCode(2);
        $this->assertSame($before, hash_file('sha256', $this->path));
    }

    public function test_diagnostics_detect_corruption_and_distinguish_lazy_completion(): void
    {
        $this->artisan('game:make-fixture', [
            '--database' => $this->path, '--profile' => 'active-expedition', '--scrap' => 1,
        ])->assertSuccessful();
        $pdo = new PDO('sqlite:'.$this->path);
        $pdo->exec('UPDATE inventories SET amount = -1, resource_id = 987654');
        $pdo->exec('UPDATE robots SET battery = -10');
        $pdo = null;
        $this->travel(2)->hours();
        $before = hash_file('sha256', $this->path);
        [$exit, $data] = $this->diagnose();
        $this->assertSame(1, $exit);
        $this->assertSame(3, $data['violations']);
        $findings = array_column($data['findings'], 'confidence', 'reason');
        $this->assertSame('confirmed', $findings['negative_inventory']);
        $this->assertSame('confirmed', $findings['broken_foreign_key']);
        $this->assertSame('expected', $findings['awaiting_lazy_completion']);
        $this->assertSame($before, hash_file('sha256', $this->path));
    }

    public function test_fixture_commands_reject_unsafe_paths_and_ambient_file_database(): void
    {
        $this->artisan('game:make-fixture', ['--database' => database_path('database.sqlite')])->assertExitCode(2);
        $this->artisan('game:check-integrity', ['--database' => database_path('database.sqlite')])->assertExitCode(2);
        $this->artisan('game:make-fixture', ['--database' => $this->path, '--level' => 3])->assertExitCode(2);
        config(['database.connections.sqlite.database' => database_path('database.sqlite')]);
        $this->artisan('game:make-fixture', ['--database' => $this->path])->assertExitCode(2);
        $this->assertFileDoesNotExist($this->path);
    }

    private function diagnose(): array
    {
        $input = new ArrayInput(['command' => 'game:check-integrity', '--database' => $this->path, '--json' => true]);
        $output = new BufferedOutput;
        $status = app(Kernel::class)->handle($input, $output);

        return [$status, json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR)];
    }
}
