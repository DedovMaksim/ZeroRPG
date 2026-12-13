<?php

namespace Tests\Feature;

use App\Models\ExpeditionReport;
use App\Models\Location;
use App\Models\Resource;
use App\Models\User;
use App\Services\BatteryProcessor;
use App\Services\ExpeditionLogGenerator;
use Database\Seeders\LocationSeeder;
use Database\Seeders\ResourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class GameTransactionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_expedition_log_does_not_leave_a_charge_or_an_expedition(): void
    {
        $this->seed(LocationSeeder::class);
        $location = Location::where('slug', 'drone_dump')->firstOrFail();
        $user = User::factory()->create();
        $battery = $user->robot->battery;
        $this->mock(ExpeditionLogGenerator::class)->shouldReceive('generate')->once()
            ->andThrow(new RuntimeException('Test failure while generating the log.'));

        $this->actingAs($user)->post(route('expeditions.start', $location), [
            '_game_submission' => (string) Str::uuid(),
        ])->assertServerError();

        $this->assertSame($battery, $user->robot->fresh()->battery);
        $this->assertDatabaseCount('expeditions', 0);
        $this->assertDatabaseCount('game_submissions', 0);
    }

    public function test_repeated_sale_form_is_applied_once_and_a_new_form_can_sell_again(): void
    {
        $this->seed(ResourceSeeder::class);
        $user = User::factory()->create();
        $resource = Resource::where('slug', 'scrap_metal')->firstOrFail();
        $inventory = $user->robot->inventories()->create(['resource_id' => $resource->id, 'amount' => 3]);
        $form = ['inventory_id' => $inventory->id, 'amount' => 1, '_game_submission' => (string) Str::uuid()];

        $this->actingAs($user)->post(route('market.sell'), $form)->assertSessionHas('success');
        $this->post(route('market.sell'), $form)->assertSessionHas('error', 'Этот запрос уже обработан.');
        $this->assertSame(2, $inventory->fresh()->amount);
        $this->assertSame($resource->scrap_value, $user->robot->fresh()->scraps);

        $form['_game_submission'] = (string) Str::uuid();
        $this->post(route('market.sell'), $form)->assertSessionHas('success');
        $this->assertSame(1, $inventory->fresh()->amount);
        $this->assertSame(2 * $resource->scrap_value, $user->robot->fresh()->scraps);
    }

    public function test_archive_paginates_owned_reports_with_stable_totals_and_order(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $time = now();
        $rows = [];
        for ($i = 1; $i <= 1002; $i++) {
            $rows[] = [
                'robot_id' => $user->robot->id, 'location_name' => "Own report $i",
                'resources' => json_encode([['resource' => 'Metal', 'amount' => 2]], JSON_THROW_ON_ERROR), 'xp_gained' => 5,
                'started_at' => $time, 'finished_at' => $time,
            ];
        }
        foreach (array_chunk($rows, 100) as $batch) {
            ExpeditionReport::insert($batch);
        }
        ExpeditionReport::create([
            'robot_id' => $other->robot->id, 'location_name' => 'Other report',
            'xp_gained' => 999, 'started_at' => $time, 'finished_at' => $time,
        ]);

        $this->actingAs($user)->get(route('archive.index', ['page' => 101]))
            ->assertOk()
            ->assertViewHas('totalReports', 1002)
            ->assertViewHas('totalXp', 5010)
            ->assertViewHas('totalResources', ['Metal' => 2004])
            ->assertViewHas('reports', fn ($reports) => $reports->pluck('location_name')->all() === ['Own report 2', 'Own report 1'])
            ->assertDontSee('Other report');
    }

    public function test_transfer_respects_both_capacity_limits_and_preserves_resources(): void
    {
        $this->seed(ResourceSeeder::class);
        $user = User::factory()->create();
        $robot = $user->robot;
        $warehouse = $robot->base->buildings()->create([
            'key' => 'warehouse', 'name' => 'Склад', 'status' => 'active', 'capacity' => 4,
        ]);
        $metal = Resource::where('slug', 'scrap_metal')->firstOrFail();
        $copper = Resource::where('slug', 'copper')->firstOrFail();
        $stock = $robot->inventories()->create(['resource_id' => $metal->id, 'amount' => 7]);

        $this->actingAs($user)->post(route('warehouse.deposit', $stock), ['amount' => 7])
            ->assertSessionHas('success');
        $stored = $warehouse->warehouseInventories()->sole();
        $this->assertSame(4, $stored->amount);
        $this->assertSame(3, $stock->fresh()->amount);
        $robot->inventories()->create(['resource_id' => $copper->id, 'amount' => 1]);

        $this->post(route('warehouse.withdraw', $stored), ['amount' => 4])->assertSessionHas('success');
        $this->assertSame(8, $robot->usedStorage());
        $this->assertSame(7, $stored->fresh()->amount + $stock->fresh()->amount);
        $this->post(route('warehouse.withdraw', $stored), ['amount' => 1])->assertSessionHas('error');
        $this->get(route('inventory'))->assertOk()->assertSee('Нет места на SSD');
    }

    public function test_charge_uses_fresh_timestamp_and_caps_long_absence(): void
    {
        $this->freezeTime();
        $robot = User::factory()->create()->robot;
        $robot->update(['battery' => 20, 'battery_updated_at' => now()->subMinutes(5)]);
        $stale = $robot->fresh();
        $processor = app(BatteryProcessor::class);
        $processor->process($robot);
        $processor->process($stale);
        $this->assertSame(40, $stale->battery);

        $this->travel(1)->hour();
        $processor->process($stale);
        $this->assertSame(100, $stale->battery);

        $stale->update(['battery' => 20, 'battery_updated_at' => now()->addMinutes(2)]);
        $processor->process($stale);
        $this->assertSame(20, $stale->battery);
    }

    public function test_exact_threshold_and_multiple_levels_preserve_characteristics_and_progress(): void
    {
        $robot = User::factory()->create()->robot;
        $robot->update(['xp' => 99, 'scraps' => 17, 'battery' => 80, 'integrity' => 70]);
        $this->assertSame([2], $robot->gainExpeditionXp(1));
        $this->assertSame(0, $robot->xp);
        $this->assertSame([3, 4], $robot->gainExpeditionXp(175 + 300 + 4));

        $robot->refresh();
        $this->assertSame(4, $robot->level);
        $this->assertSame(4, $robot->xp);
        $this->assertSame(4, $robot->cpu);
        $this->assertSame(32, $robot->ram);
        $this->assertSame(11, $robot->ssd);
        $this->assertSame(95, $robot->battery);
        $this->assertSame(85, $robot->integrity);
        $this->assertSame(115, $robot->maxBattery());
        $this->assertSame(115, $robot->maxIntegrity());
        $this->assertSame(17, $robot->scraps);
    }

    public function test_gameplay_routes_require_a_session_and_inventory_is_scoped_to_the_robot(): void
    {
        $this->get(route('archive.index'))->assertRedirect(route('login'));
        $this->post(route('robot.repair'))->assertRedirect(route('login'));

        $this->seed(ResourceSeeder::class);
        $owner = User::factory()->create();
        $player = User::factory()->create();
        $resource = Resource::where('slug', 'scrap_metal')->firstOrFail();
        $stock = $owner->robot->inventories()->create(['resource_id' => $resource->id, 'amount' => 3]);

        $this->actingAs($player)->post(route('warehouse.deposit', $stock), ['amount' => 1])->assertForbidden();
        $this->post(route('market.sell'), ['inventory_id' => $stock->id, 'amount' => 1])->assertNotFound();
        $this->assertSame(3, $stock->fresh()->amount);
    }

    public function test_expedition_reward_can_be_sold_after_one_completion(): void
    {
        $this->seed([ResourceSeeder::class, LocationSeeder::class]);
        $this->freezeTime();
        $location = Location::where('slug', 'drone_dump')->firstOrFail();
        $resource = Resource::where('slug', 'scrap_metal')->firstOrFail();
        config([
            'expedition_event_rules.max_events_by_difficulty.1' => 0,
            'locations.drone_dump.loot' => [[
                'resource' => $resource->name, 'chance' => 100, 'min' => 3, 'max' => 3,
            ]],
            'locations.drone_dump.xp' => ['min' => 5, 'max' => 5],
        ]);
        $user = User::factory()->create();
        $robot = $user->robot;

        $this->actingAs($user)->get(route('dashboard'))->assertOk();
        $this->post(route('expeditions.start', $location))->assertSessionHas('success');
        $this->post(route('expeditions.start', $location))->assertSessionHas('error');
        $this->assertSame(100 - $location->battery_cost, $robot->fresh()->battery);

        $this->travel($location->base_duration_minutes)->minutes();
        $this->get(route('dashboard'))->assertOk();
        $this->get(route('dashboard'))->assertOk();
        $this->assertSame(5, $robot->fresh()->xp);
        $this->assertDatabaseCount('expeditions', 1);
        $this->assertDatabaseCount('expedition_reports', 1);
        $stock = $robot->inventories()->sole();
        $this->assertSame(3, $stock->amount);

        $this->post(route('market.sell'), ['inventory_id' => $stock->id, 'amount' => 1])
            ->assertSessionHas('success');
        $this->assertSame(2, $stock->fresh()->amount);
        $this->assertSame($resource->scrap_value, $robot->fresh()->scraps);
    }
}
