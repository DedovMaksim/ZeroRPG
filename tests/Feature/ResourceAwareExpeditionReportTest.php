<?php

namespace Tests\Feature;

use App\Services\ExpeditionBalanceSimulator;
use App\Services\ResourceAwareExpeditionCycleSimulator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ResourceAwareExpeditionReportTest extends TestCase
{
    public function test_resource_aware_scenario_is_deterministic_and_capacity_bounded(): void
    {
        $simulator = app(ResourceAwareExpeditionCycleSimulator::class);
        $first = $simulator->simulate(3, 100, 42, 'xp_per_cycle_minute', 1000);
        $second = $simulator->simulate(3, 100, 42, 'xp_per_cycle_minute', 1000);

        $this->assertSame($first, $second);
        $this->assertGreaterThanOrEqual(0, $first['result']['ssd_used']);
        $this->assertLessThanOrEqual(32, $first['result']['ssd_used']);
        $this->assertIsInt($first['result']['remaining_scrap_metal']);
        $this->assertEqualsWithDelta(
            $first['result']['expedition_minutes'] + $first['result']['waiting_minutes'],
            $first['result']['elapsed_minutes'],
            0.02
        );
    }

    public function test_new_command_runs_without_changing_legacy_command(): void
    {
        $this->artisan('expeditions:resource-report', [
            '--target-level' => 3,
            '--runs' => 100,
            '--max-expeditions' => 1000,
        ])->assertExitCode(0);
    }

    #[DataProvider('exhaustingDamage')]
    public function test_zero_integrity_requires_repair_before_the_next_expedition(float $damage): void
    {
        $report = $this->simulateSingleRoute($damage, [], 2);

        $this->assertSame(1, $report['result']['expeditions']);
        $this->assertSame(0.0, $report['result']['remaining_integrity']);
        $this->assertSame(20.0, $report['result']['remaining_xp']);
        $this->assertSame(0, $report['result']['repairs']);
        $this->assertSame('insufficient_scrap_metal_for_repair', $report['result']['stop_reason']);
    }

    public static function exhaustingDamage(): array
    {
        return [
            'equals current integrity' => [100.0],
            'exceeds maximum integrity' => [100.1],
        ];
    }

    public function test_exact_reserve_is_enough_for_progression_and_repair_consumes_physical_metal(): void
    {
        $report = $this->simulateSingleRoute(55, [config('resources.scrap_metal.name') => 10], 2);

        $this->assertSame(2, $report['result']['expeditions']);
        $this->assertSame(1, $report['result']['repairs']);
        $this->assertSame(0.0, $report['result']['remaining_integrity']);
        $this->assertSame(15, $report['result']['remaining_scrap_metal']);
        $this->assertSame(['total' => 2, 'progression' => 1, 'farming' => 1], $report['route_usage']['drone_dump']);
    }

    public function test_persistent_reserve_fills_the_ssd_and_rejected_units_are_counted(): void
    {
        $report = $this->simulateSingleRoute(0, [
            config('resources.copper.name') => 10,
            config('resources.scrap_metal.name') => 1,
        ], 3);

        $this->assertSame(['scrap_metal' => 2, 'copper' => 10], $report['inventory']);
        $this->assertSame(32, $report['result']['ssd_used']);
        $this->assertSame(1, $report['result']['lost_loot_units']);
        $this->assertSame(2, $report['result']['unloads']);
    }

    private function simulateSingleRoute(float $damage, array $loot, int $limit): array
    {
        config(['locations' => ['drone_dump' => config('locations.drone_dump')]]);
        $this->mock(ExpeditionBalanceSimulator::class)->shouldReceive('simulate')->once()->andReturn([
            'carried_loot_per_run' => $loot,
            'effective_battery_cost' => 10,
            'xp_per_run' => 20,
            'integrity_loss_per_run' => $damage,
        ]);

        return app(ResourceAwareExpeditionCycleSimulator::class)->simulate(runs: 1, maxExpeditions: $limit);
    }
}
