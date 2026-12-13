<?php

namespace Tests\Feature;

use App\Models\ExpeditionReport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class SqliteRehearsalTest extends TestCase
{
    private ?string $directory = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->directory = realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'zero-rpg-rehearsal-'.bin2hex(random_bytes(16));
        $this->assertTrue(mkdir($this->directory, 0700));
    }

    protected function tearDown(): void
    {
        if ($this->directory !== null && is_dir($this->directory)) {
            DB::purge('sqlite');
            foreach (['source.sqlite', 'snapshot.sqlite', 'restored.sqlite', 'upgrade.sqlite', 'broken.sqlite'] as $name) {
                foreach (['-wal', '-shm', '-journal', ''] as $suffix) {
                    $path = $this->directory.'/'.$name.$suffix;
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    public function test_wal_snapshot_contains_committed_rows_and_restores_without_overwriting(): void
    {
        $path = $this->directory.'/source.sqlite';
        $source = new PDO('sqlite:'.$path);
        $source->exec('PRAGMA journal_mode=WAL; PRAGMA wal_autocheckpoint=0; PRAGMA foreign_keys=ON');
        $source->exec('CREATE TABLE parent (id INTEGER PRIMARY KEY, label TEXT);
            CREATE TABLE child (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES parent(id));
            INSERT INTO parent VALUES (1, \'committed\'); INSERT INTO child VALUES (1, 1);');
        $this->assertFileExists($path.'-wal');
        clearstatcache(true, $path.'-wal');
        $this->assertGreaterThan(32, filesize($path.'-wal'));
        $hashes = [hash_file('sha256', $path), hash_file('sha256', $path.'-wal')];
        $source->beginTransaction();
        $source->exec("INSERT INTO parent VALUES (2, 'uncommitted')");

        $snapshot = $this->directory.'/snapshot.sqlite';
        $restored = $this->directory.'/restored.sqlite';
        $read = $this->openReadOnly($path);
        $this->copy($read, $snapshot);
        $source->rollBack();
        $snapshotReader = $this->verified($snapshot);
        $this->assertSame(['committed'], $snapshotReader->query('SELECT label FROM parent ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $this->copy($snapshotReader, $restored);
        $restoreReader = $this->verified($restored);
        $this->assertSame([['id' => 1, 'parent_id' => 1]], $restoreReader->query('SELECT * FROM child')->fetchAll(PDO::FETCH_ASSOC));
        $this->assertSame('committed', $restoreReader->query('SELECT label FROM parent')->fetchColumn());
        $this->assertSame($hashes, [hash_file('sha256', $path), hash_file('sha256', $path.'-wal')]);

        foreach ([$snapshot, dirname($this->directory).'/outside-fixture.sqlite'] as $unsafe) {
            try {
                $this->copy($snapshotReader, $unsafe);
                $this->fail('Restore must require a new path in the owned directory.');
            } catch (InvalidArgumentException|RuntimeException $exception) {
                $this->assertContains($exception->getMessage(), ['Outside rehearsal directory.', 'Destination already exists.']);
            }
        }

        $broken = $this->directory.'/broken.sqlite';
        file_put_contents($broken, substr(file_get_contents($snapshot), 0, 100));
        $this->expectException(PDOException::class);
        $this->verified($broken);
    }

    public function test_old_schema_snapshot_upgrades_with_data_and_keeps_a_rollback_copy(): void
    {
        $source = $this->directory.'/source.sqlite';
        $upgraded = $this->directory.'/upgrade.sqlite';
        $this->assertTrue(touch($source));
        $this->connect($source);
        $all = glob(database_path('migrations/*.php'));
        $new = array_values(array_filter($all, fn (string $file): bool => str_starts_with(basename($file), '2026_12_07_')));
        $old = array_values(array_diff($all, $new));
        $this->assertCount(2, $new);
        $this->artisan('migrate', ['--path' => $old, '--realpath' => true])->assertSuccessful();

        $robot = User::factory()->create()->robot;
        $robot->update(['level' => 7, 'xp' => 37]);
        ExpeditionReport::create([
            'robot_id' => $robot->id,
            'location_name' => 'Synthetic route',
            'resources' => [['resource' => 'Synthetic scrap', 'amount' => 3]],
            'xp_gained' => 2,
            'started_at' => '2026-01-01 11:00:00',
            'finished_at' => '2026-01-01 11:05:00',
        ]);
        $pdo = $this->verified($source);
        $this->assertSame(0, $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name='game_submissions'")->fetchColumn());
        $expected = $pdo->query('SELECT * FROM expedition_reports')->fetchAll(PDO::FETCH_ASSOC);
        $this->copy($pdo, $upgraded);
        $this->connect($upgraded);
        $this->artisan('migrate', ['--path' => $new, '--realpath' => true])->assertSuccessful();
        $target = $this->verified($upgraded);
        $this->assertSame($expected, $target->query('SELECT * FROM expedition_reports')->fetchAll(PDO::FETCH_ASSOC));
        $this->assertSame(['level' => 7, 'xp' => 37], $target->query('SELECT level, xp FROM robots')->fetch(PDO::FETCH_ASSOC));
        $plan = $target->query('EXPLAIN QUERY PLAN SELECT * FROM expedition_reports WHERE robot_id = 1 ORDER BY finished_at DESC, id DESC')
            ->fetch(PDO::FETCH_ASSOC);
        $this->assertStringContainsString('expedition_reports_robot_finished', $plan['detail']);
        $token = ['robot_id' => $robot->id, 'token' => '11111111-1111-4111-8111-111111111111'];
        $this->assertSame(1, DB::table('game_submissions')->insertOrIgnore($token));
        $this->assertSame(0, DB::table('game_submissions')->insertOrIgnore($token));
        $this->assertSame(0, $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name='game_submissions'")->fetchColumn());
    }

    private function openReadOnly(string $path): PDO
    {
        return new PDO('sqlite:'.$path, options: [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
    }

    private function verified(string $path): PDO
    {
        $pdo = $this->openReadOnly($path);
        if ($pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok']
            || $pdo->query('PRAGMA foreign_key_check')->fetchAll() !== []) {
            throw new PDOException('SQLite snapshot verification failed.');
        }

        return $pdo;
    }

    private function copy(PDO $source, string $destination): void
    {
        if (realpath(dirname($destination)) !== $this->directory) {
            throw new InvalidArgumentException('Outside rehearsal directory.');
        }
        $file = @fopen($destination, 'x+b');
        if ($file === false) {
            throw new RuntimeException('Destination already exists.');
        }
        fclose($file);
        if (DIRECTORY_SEPARATOR === '/' && ! chmod($destination, 0600)) {
            throw new RuntimeException('Cannot restrict snapshot permissions.');
        }
        $source->exec('VACUUM INTO '.$source->quote($destination));
    }

    private function connect(string $database): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => $database,
        ]);
        DB::purge('sqlite');
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(realpath($database), realpath(DB::connection()->getDatabaseName()));
    }
}
