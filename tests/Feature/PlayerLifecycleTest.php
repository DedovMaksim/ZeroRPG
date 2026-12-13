<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Resource;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

class PlayerLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_account_can_restore_its_own_warehouse_with_existing_requirements(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->travelTo(Carbon::parse('2026-01-01 10:00:00'));

        Volt::test('pages.auth.register')
            ->set('name', 'New Player')
            ->set('email', 'new-player@example.test')
            ->set('password', 'password')
            ->set('password_confirmation', 'password')
            ->call('register')
            ->assertRedirect(route('dashboard', absolute: false));

        $robot = User::where('email', 'new-player@example.test')->sole()->robot;
        $this->assertDatabaseCount('robots', 1);
        $this->assertDatabaseCount('bases', 1);
        $this->assertSame([1, 1, 4, 8, 100, 100], [
            $robot->level, $robot->cpu, $robot->ram, $robot->ssd, $robot->battery, $robot->integrity,
        ]);
        $base = $robot->base;
        $this->post(route('buildings.construct', 'repair_bay'))->assertSessionHas('error');
        $this->get(route('central-ai'))->assertSee(route('buildings.construct', 'warehouse'));
        $this->post(route('buildings.construct', 'warehouse'))->assertSessionHas('success');
        $this->post(route('buildings.construct', 'warehouse'))->assertSessionHas('error');

        $project = $base->constructionProjects()->sole();
        $requirements = $project->requirements()->with('resource')->get()->keyBy('resource.slug');
        $this->assertSame(100, $requirements['scrap_metal']->required_amount);
        $this->assertSame(50, $requirements['copper']->required_amount);
        $this->assertSame(10, $requirements['electronics']->required_amount);
        $this->assertDatabaseCount('buildings', 0);

        $location = Location::where('slug', 'drone_dump')->sole();
        $scrap = Resource::where('slug', 'scrap_metal')->sole();
        config([
            'expedition_event_rules.max_events_by_difficulty.1' => 0,
            'locations.drone_dump.xp' => ['min' => 5, 'max' => 5],
            'locations.drone_dump.loot' => [
                ['resource' => $scrap->name, 'chance' => 100, 'min' => 3, 'max' => 3],
            ],
        ]);
        $this->post(route('expeditions.start', $location))->assertSessionHas('success');
        $this->assertSame(100 - $location->battery_cost, $robot->fresh()->battery);
        $this->travel(2)->hours();
        $this->get(route('dashboard'))->assertOk();
        $this->get(route('dashboard'))->assertOk();
        $this->assertDatabaseCount('expedition_reports', 1);
        $this->assertSame(5, $robot->fresh()->xp);
        $this->assertSame(3, $robot->inventories()->sole()->amount);
        $this->post(route('construction.transfer', $requirements['scrap_metal']), ['amount' => 3])
            ->assertSessionHas('success');
        $this->assertSame(3, $requirements['scrap_metal']->fresh()->delivered_amount);

        $this->travel(3)->days();
        $this->get(route('dashboard'))->assertOk();
        $this->get(route('central-ai'))->assertOk();
        $this->assertSame('in_progress', $project->fresh()->status);
        $this->assertSame(100, $robot->fresh()->battery);
        $this->assertDatabaseCount('expedition_reports', 1);

        foreach ($requirements as $requirement) {
            $capacity = intdiv($robot->totalStorage(), $requirement->resource->storage_size);
            while (($remaining = $requirement->fresh()->remainingAmount()) > 0) {
                $amount = min($remaining, $capacity);
                $robot->inventories()->create(['resource_id' => $requirement->resource_id, 'amount' => $amount]);
                $this->post(route('construction.transfer', $requirement), ['amount' => $amount])
                    ->assertSessionHas('success');
                $this->assertSame($remaining - $amount, $requirement->fresh()->remainingAmount());
            }
        }

        $warehouse = $base->buildings()->sole();
        $this->assertSame(['warehouse', 'active', 40], [$warehouse->key, $warehouse->status, $warehouse->capacity]);
        $this->assertSame('completed', $project->fresh()->status);
        $this->assertSame(0, $robot->inventories()->count());
        $this->post(route('buildings.construct', 'repair_bay'))->assertSessionHas('success');
        $this->assertDatabaseCount('construction_projects', 2);
    }

    public function test_level_fixtures_preserve_stats_and_route_gates_on_dashboard_reads(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->travelTo(Carbon::parse('2026-01-01 10:00:00'));
        $locations = Location::all();

        foreach ([5, 10, 15, 20] as $level) {
            $user = User::factory()->create();
            $robot = $user->robot;
            for ($currentLevel = 1; $currentLevel < $level; $currentLevel++) {
                $robot->gainExpeditionXp($robot->xpForNextLevel());
            }
            $robot->update(['xp' => 3]);
            $before = $robot->fresh()->only(['level', 'xp', 'cpu', 'ram', 'ssd', 'integrity']);

            $this->assertSame($level, $before['level']);
            foreach ($locations as $location) {
                $this->assertSame($location->required_level <= $level, $location->isUnlockedFor($level));
            }
            $this->actingAs($user)->get(route('dashboard'))->assertOk();
            $this->assertSame($before, $robot->fresh()->only(array_keys($before)));
        }
    }
}
