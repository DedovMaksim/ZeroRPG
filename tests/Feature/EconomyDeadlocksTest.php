<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Resource;
use App\Models\Robot;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class EconomyDeadlocksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo(Carbon::parse('2026-01-01 11:00:00'));
    }

    public function test_battery_recovers_but_zero_integrity_does_not_prevent_a_route(): void
    {
        $robot = $this->player(['battery' => 0, 'integrity' => 0]);
        $route = Location::where('slug', 'drone_dump')->sole();
        $expensive = Location::where('slug', 'old_substation')->sole();
        $this->post(route('expeditions.start', $route))->assertSessionHas('error');
        $this->assertDatabaseCount('expeditions', 0);

        $this->travel(20)->minutes();
        $this->post(route('expeditions.start', $expensive))->assertSessionHas('error');
        $this->assertSame(80, $robot->fresh()->battery);
        $this->assertSame(0, $robot->fresh()->integrity);
        $this->post(route('expeditions.start', $route))->assertSessionHas('success');
        $this->assertSame(0, $robot->fresh()->battery);
        $this->assertSame($route->id, $robot->expeditions()->sole()->location_id);
    }

    public function test_sold_scrap_cannot_pay_for_repair_but_warehouse_material_can(): void
    {
        $robot = $this->player(['integrity' => 0]);
        $warehouse = $robot->base->buildings()->create(config('buildings.warehouse.building') + ['key' => 'warehouse']);
        $robot->base->buildings()->create(config('buildings.repair_bay.building') + ['key' => 'repair_bay']);
        $scrap = Resource::where('slug', 'scrap_metal')->sole();
        $price = (int) config('repair.cost');
        $stock = $robot->inventories()->create(['resource_id' => $scrap->id, 'amount' => $price]);
        $stored = $warehouse->warehouseInventories()->create(['resource_id' => $scrap->id, 'amount' => $price]);

        $this->post(route('market.sell'), ['inventory_id' => $stock->id, 'amount' => $price])->assertSessionHas('success');
        $currency = $robot->fresh()->scraps;
        $this->assertSame($price * $scrap->scrap_value, $currency);
        $this->post(route('robot.repair'))->assertSessionHas('error');
        $this->assertSame(0, $robot->fresh()->integrity);

        $this->post(route('warehouse.withdraw', $stored), ['amount' => $price])->assertSessionHas('success');
        $this->post(route('robot.repair'))->assertSessionHas('success');
        $this->assertSame((int) config('repair.integrity_per_repair'), $robot->fresh()->integrity);
        $this->assertSame($currency, $robot->fresh()->scraps);
        $this->assertDatabaseCount('inventories', 0);
        $this->assertDatabaseCount('warehouse_inventories', 0);
    }

    public function test_two_full_stores_block_both_transfers_and_sale_frees_space(): void
    {
        $robot = $this->player();
        $warehouse = $robot->base->buildings()->create(config('buildings.warehouse.building') + ['key' => 'warehouse']);
        $scrap = Resource::where('slug', 'scrap_metal')->sole();
        $stock = $robot->inventories()->create(['resource_id' => $scrap->id, 'amount' => $robot->totalStorage()]);
        $stored = $warehouse->warehouseInventories()->create(['resource_id' => $scrap->id, 'amount' => $warehouse->capacity]);
        $total = $stock->amount + $stored->amount;

        $this->post(route('warehouse.deposit', $stock), ['amount' => 1])->assertSessionHas('error');
        $this->post(route('warehouse.withdraw', $stored), ['amount' => 1])->assertSessionHas('error');
        $this->assertSame($robot->totalStorage(), $stock->fresh()->amount);
        $this->assertSame($warehouse->capacity, $stored->fresh()->amount);
        $this->post(route('market.sell'), ['inventory_id' => $stock->id, 'amount' => 1])->assertSessionHas('success');
        $this->post(route('warehouse.withdraw', $stored), ['amount' => 1])->assertSessionHas('success');
        $this->assertSame($robot->totalStorage(), $stock->fresh()->amount);
        $this->assertSame($total - 1, $stock->fresh()->amount + $stored->fresh()->amount);
    }

    private function player(array $stats = []): Robot
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $user->robot->update($stats);

        return $user->robot;
    }
}
