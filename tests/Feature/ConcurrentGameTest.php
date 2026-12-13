<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Resource;
use App\Models\Robot;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConcurrentGameTest extends TestCase
{
    private ?string $directory = null;

    private Robot $robot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'zero-rpg-concurrency-'.bin2hex(random_bytes(16));
        $this->assertTrue(mkdir($this->directory, 0700));
        $database = $this->directory.'/game.sqlite';
        $this->assertTrue(touch($database));

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => $database,
            'database.connections.sqlite.busy_timeout' => 250,
        ]);
        DB::purge();
        $this->assertSame(realpath($database), realpath(DB::connection()->getDatabaseName()));
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        DB::select('PRAGMA journal_mode = WAL');
        $this->artisan('migrate')->assertSuccessful();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo(Carbon::parse('2026-01-01 12:00:00'));
        $this->robot = User::factory()->create()->robot;
    }

    protected function tearDown(): void
    {
        if ($this->directory !== null && is_dir($this->directory)) {
            DB::purge();
            foreach (['game.sqlite-wal', 'game.sqlite-shm', 'game.sqlite', 'a.ready', 'b.ready'] as $name) {
                $path = $this->directory.'/'.$name;
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($this->directory);
        }

        parent::tearDown();
    }

    public function test_two_starts_charge_for_only_one_expedition(): void
    {
        $location = Location::where('slug', 'drone_dump')->firstOrFail();
        $results = $this->race('POST', "/expeditions/start/{$location->id}");

        $this->assertOneSuccess($results);
        $this->assertSame('in_progress', $this->robot->expeditions()->sole()->status);
        $this->assertSame(100 - $location->battery_cost, $this->robot->fresh()->battery);
    }

    public function test_two_completions_award_experience_and_loot_once(): void
    {
        $location = Location::where('slug', 'drone_dump')->firstOrFail();
        $expedition = $this->robot->expeditions()->create([
            'location_id' => $location->id,
            'status' => 'in_progress',
            'duration_minutes' => 5,
            'battery_cost_paid' => $location->battery_cost,
            'started_at' => now()->subMinutes(6),
            'finished_at' => now()->subMinute(),
        ]);

        $results = $this->race('GET', '/dashboard');
        $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
        $this->assertSame('completed', $expedition->fresh()->status);
        $this->assertSame(5, $this->robot->fresh()->xp);
        $this->assertDatabaseCount('expedition_reports', 1);
        $this->assertSame(3, $this->robot->inventories()->sole()->amount);
    }

    public function test_sale_and_repair_cannot_both_spend_the_same_material(): void
    {
        $resource = Resource::where('slug', 'scrap_metal')->firstOrFail();
        $cost = (int) config('repair.cost');
        $stock = $this->robot->inventories()->create(['resource_id' => $resource->id, 'amount' => $cost]);
        $this->robot->update(['integrity' => 50]);
        $this->robot->base->buildings()->create(config('buildings.repair_bay.building') + ['key' => 'repair_bay']);

        $results = $this->race('POST', '/market/sell', ['inventory_id' => $stock->id, 'amount' => $cost], '/robot/repair');
        if ($results[0]['status'] === 404) {
            $this->assertSame(302, $results[1]['status']);
            $this->assertTrue($results[1]['success']);
            $this->assertFalse($results[0]['success']);
        } else {
            $this->assertOneSuccess($results);
        }
        $this->assertSame(0, (int) $this->robot->inventories()->sum('amount'));
        $robot = $this->robot->fresh();
        $this->assertSame($results[0]['success'] ? $cost * $resource->scrap_value : 0, $robot->scraps);
        $this->assertSame($results[1]['success'] ? 50 + (int) config('repair.integrity_per_repair') : 50, $robot->integrity);
    }

    public function test_two_deposits_conserve_the_available_stock(): void
    {
        $resource = Resource::where('slug', 'scrap_metal')->firstOrFail();
        $stock = $this->robot->inventories()->create(['resource_id' => $resource->id, 'amount' => 4]);
        $this->createWarehouse();

        $this->assertOneSuccess($this->race('POST', "/warehouse/deposit/{$stock->id}", ['amount' => 4]));
        $this->assertSame(0, (int) $this->robot->inventories()->sum('amount'));
        $this->assertDatabaseHas('warehouse_inventories', ['resource_id' => $resource->id, 'amount' => 4]);
        $this->assertDatabaseCount('warehouse_inventories', 1);
    }

    public function test_repeated_construction_start_and_completion_keep_one_project_and_building(): void
    {
        $this->createWarehouse();
        $this->assertOneSuccess($this->race('POST', '/buildings/repair_bay/construct'));
        $base = $this->robot->base;
        $project = $base->constructionProjects()->sole();
        $requirements = $project->requirements()->orderBy('id')->get();
        $last = $requirements->pop();
        foreach ($requirements as $requirement) {
            $requirement->update(['delivered_amount' => $requirement->required_amount]);
        }
        $this->robot->inventories()->create([
            'resource_id' => $last->resource_id,
            'amount' => $last->required_amount + 1,
        ]);

        $this->assertOneSuccess($this->race('POST', "/construction/requirements/{$last->id}/transfer", [
            'amount' => $last->required_amount,
        ]));
        $this->assertSame('completed', $project->fresh()->status);
        $this->assertSame($last->required_amount, $last->fresh()->delivered_amount);
        $this->assertSame(1, $this->robot->inventories()->sole()->amount);
        $this->assertSame('active', $base->buildings()->where('key', 'repair_bay')->sole()->status);
    }

    private function createWarehouse(): void
    {
        $this->robot->base->buildings()->create([
            'key' => 'warehouse',
            'name' => 'Warehouse',
            'level' => 1,
            'status' => 'active',
            'capacity' => 40,
        ]);
    }

    public function test_persistent_write_lock_ends_with_bounded_failure_and_preserves_state(): void
    {
        $other = new PDO('sqlite:'.$this->directory.'/game.sqlite');
        $other->exec('BEGIN IMMEDIATE');
        $attempts = 0;
        $started = hrtime(true);

        try {
            $this->robot->transaction(function (Robot $robot) use (&$attempts): void {
                $attempts++;
                $robot->update(['battery' => 1]);
            });
            $this->fail('The independent writer still holds the SQLite lock.');
        } catch (PDOException $exception) {
            $this->assertSame(5, (int) $exception->errorInfo[1] & 0xFF);
            $this->assertSame(3, $attempts);
            $this->assertLessThan(3_000_000_000, hrtime(true) - $started);
        } finally {
            $other->exec('ROLLBACK');
        }

        $this->assertSame(100, $this->robot->fresh()->battery);
        $this->assertSame(0, DB::connection()->transactionLevel());
    }

    private function race(string $method, string $url, array $data = [], ?string $secondUrl = null): array
    {
        $processes = [];
        try {
            foreach (['a' => $url, 'b' => $secondUrl ?? $url] as $worker => $workerUrl) {
                $payload = $workerUrl === $url ? $data : [];
                if ($method === 'POST') {
                    $payload['_game_submission'] = (string) Str::uuid();
                }
                $process = new Process([
                    PHP_BINARY,
                    base_path('tests/Support/concurrent-game-worker.php'),
                    $this->directory,
                    $worker,
                    $method,
                    $workerUrl,
                    json_encode($payload, JSON_THROW_ON_ERROR),
                ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => false], timeout: 30);
                $processes[] = $process;
                $process->start();
            }

            return array_map(function (Process $process): array {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertTrue($result['overlap']);

                return $result;
            }, $processes);
        } finally {
            foreach ($processes as $process) {
                $process->stop(0);
            }
            foreach (['a', 'b'] as $worker) {
                $path = $this->directory.'/'.$worker.'.ready';
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    private function assertOneSuccess(array $results): void
    {
        $this->assertSame([302, 302], array_column($results, 'status'), json_encode($results));
        $this->assertSame(1, count(array_filter(array_column($results, 'success'))));
        $this->assertSame(1, count(array_filter(array_column($results, 'error'))));
    }
}
