<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\Resource;
use App\Models\User;
use App\Services\FixtureDatabase;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class CreateGameFixture extends Command
{
    protected $signature = 'game:make-fixture
        {--database= : New isolated SQLite path}
        {--profile=new : new, advanced, repair-deficit, full-ssd, or active-expedition}
        {--level= : 1, 5, 10, 15, or 20}
        {--scrap= : Override physical scrap (limited by SSD capacity)}
        {--warehouse : Provide an active warehouse}';

    protected $description = 'Create one synthetic player in a new isolated SQLite database';

    public function handle(FixtureDatabase $guard): int
    {
        $profile = $this->option('profile');
        $level = filter_var($this->option('level') ?? ($profile === 'advanced' ? 10 : 1), FILTER_VALIDATE_INT);
        $scrap = $this->option('scrap') === null ? null : filter_var($this->option('scrap'), FILTER_VALIDATE_INT);
        if (! in_array($profile, ['new', 'advanced', 'repair-deficit', 'full-ssd', 'active-expedition'], true)
            || ! in_array($level, [1, 5, 10, 15, 20], true)
            || ($scrap === false || ($scrap !== null && ($scrap < 0 || ! in_array($profile, ['new', 'advanced', 'active-expedition'], true))))) {
            $this->error('Invalid fixture profile, level, or physical scrap override.');

            return self::INVALID;
        }

        try {
            $path = $guard->path((string) $this->option('database'));
            $guard->create($path);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        $original = config('database.connections.sqlite');
        config(['database.connections.sqlite.database' => $path]);
        DB::purge('sqlite');

        try {
            $connection = DB::connection('sqlite');
            if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== $path
                || realpath($connection->getDatabaseName()) !== realpath($path) || ! is_file($path)) {
                throw new RuntimeException('The effective connection does not match the new fixture.');
            }
            if ($this->callSilent('migrate', ['--database' => 'sqlite']) !== self::SUCCESS) {
                throw new RuntimeException('Fixture schema migration failed.');
            }
            $robot = $connection->transaction(function () use ($profile, $level, $scrap) {
                $this->laravel->make(DatabaseSeeder::class)->__invoke();
                $robot = User::factory()->create(['email' => 'fixture-'.Str::uuid().'@example.test', 'password' => Str::password()])->robot;
                while ($robot->level < $level) {
                    $robot->gainExpeditionXp($robot->xpForNextLevel());
                }
                if ($this->option('warehouse') || in_array($profile, ['advanced', 'repair-deficit'], true)) {
                    $robot->base->buildings()->create(config('buildings.warehouse.building') + ['key' => 'warehouse']);
                }
                if (in_array($profile, ['advanced', 'repair-deficit'], true)) {
                    $robot->base->buildings()->create(config('buildings.repair_bay.building') + ['key' => 'repair_bay']);
                }
                if ($profile === 'repair-deficit') {
                    $robot->update(['integrity' => 1]);
                }
                if ($profile === 'active-expedition') {
                    $location = Location::where('slug', 'drone_dump')->sole();
                    $started = now();
                    $cost = $location->energyCost($robot->stats()->energyCostPercent($robot));
                    $duration = $location->durationSeconds($robot->stats()->ram($robot), $robot->stats()->durationPercent($robot));
                    $robot->update(['battery' => $robot->battery - $cost, 'battery_updated_at' => $started]);
                    $robot->expeditions()->create([
                        'location_id' => $location->id,
                        'status' => 'in_progress',
                        'battery_cost_paid' => $cost,
                        'duration_minutes' => (int) ceil($duration / 60),
                        'started_at' => $started,
                        'finished_at' => $started->copy()->addSeconds($duration),
                    ]);
                }
                $amount = $scrap ?? ($profile === 'full-ssd' ? $robot->totalStorage() : 0);
                if ($amount > $robot->totalStorage()) {
                    throw new InvalidArgumentException('Requested scrap exceeds the fixture SSD capacity.');
                }
                if ($amount > 0) {
                    $resource = Resource::where('slug', 'scrap_metal')->sole();
                    $robot->inventories()->create(['resource_id' => $resource->id, 'amount' => $amount]);
                }

                return $robot;
            });
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error($exception instanceof InvalidArgumentException
                ? $exception->getMessage() : 'Fixture creation failed. The isolated file may contain an incomplete schema.');

            return self::FAILURE;
        } finally {
            DB::purge('sqlite');
            config(['database.connections.sqlite' => $original]);
        }

        $this->info(json_encode(['robot_id' => $robot->id, 'level' => $robot->level, 'profile' => $profile], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
