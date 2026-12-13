<?php

namespace Tests\Feature;

use App\Services\ExpeditionBalanceSimulator;
use App\Services\ResourceAwareExpeditionCycleSimulator;
use Tests\TestCase;

class RouteUsageReportTest extends TestCase
{
    public function test_progression_route_is_not_counted_as_farming_when_no_route_yields_metal(): void
    {
        $this->mock(ExpeditionBalanceSimulator::class)->shouldReceive('simulate')->andReturn([
            'carried_loot_per_run' => [],
            'effective_battery_cost' => 10,
            'xp_per_run' => 20,
            'integrity_loss_per_run' => 2.5,
        ]);

        $report = app(ResourceAwareExpeditionCycleSimulator::class)->simulate(maxExpeditions: 1);

        $this->assertSame(1, $report['result']['expeditions']);
        $this->assertSame(0, $report['result']['farming_expeditions']);
        $this->assertSame(['total' => 1, 'progression' => 1, 'farming' => 0], reset($report['route_usage']));
        $chosen = array_key_first($report['route_usage']);
        $this->assertSame(20.0, $report['route_metrics'][$chosen]['expected_xp']);
        $this->assertSame(2.5, $report['route_metrics'][$chosen]['expected_damage']);
    }

    public function test_route_counts_reconcile_with_expedition_totals(): void
    {
        $report = app(ResourceAwareExpeditionCycleSimulator::class)
            ->simulate(5, 100, 42, 'xp_per_cycle_minute', 10000);

        $total = 0;
        $farming = 0;
        foreach ($report['route_usage'] as $counts) {
            $this->assertSame($counts['total'], $counts['progression'] + $counts['farming']);
            $total += $counts['total'];
            $farming += $counts['farming'];
        }

        $this->assertSame($report['result']['expeditions'], $total);
        $this->assertSame($report['result']['farming_expeditions'], $farming);
        foreach (['expedition_minutes', 'waiting_minutes'] as $metric) {
            $this->assertEquals($report['result'][$metric], round(array_sum(array_column($report['route_metrics'], $metric)), 2));
        }
    }

    public function test_route_usage_command_runs(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zero-routes-');
        try {
            $this->artisan('expeditions:route-usage', [
                '--target-level' => 3,
                '--runs' => 100,
                '--max-expeditions' => 1000,
                '--output' => $path,
            ])->expectsOutputToContain('Expected XP')->assertSuccessful();

            $report = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $this->assertEqualsCanonicalizing(array_keys(config('locations')), array_keys($report['routes']));
            $this->assertSame($report['result']['expeditions'], array_sum(array_column($report['routes'], 'total')));
            $this->assertSame([
                'total' => 0,
                'progression' => 0,
                'farming' => 0,
                'required_level' => config('locations.old_network_node.required_level'),
                'expedition_minutes' => 0,
                'waiting_minutes' => 0,
                'expected_xp' => 0,
                'expected_damage' => 0,
            ], $report['routes']['old_network_node']);
        } finally {
            unlink($path);
        }
    }
}
