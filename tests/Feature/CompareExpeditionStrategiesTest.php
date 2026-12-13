<?php

namespace Tests\Feature;

use App\Services\ResourceAwareExpeditionCycleSimulator;
use Tests\TestCase;

class CompareExpeditionStrategiesTest extends TestCase
{
    public function test_command_exports_the_same_totals_as_individual_simulations(): void
    {
        $data = $this->runComparison();
        $this->assertSame(['targetLevel' => 3, 'runs' => 10, 'seed' => 42, 'maxExpeditions' => 100], $data['parameters']);
        $this->assertSame(['xp_per_cycle_minute', 'xp_per_minute', 'highest_unlocked'], array_keys($data['strategies']));

        foreach ($data['strategies'] as $strategy => $row) {
            $report = app(ResourceAwareExpeditionCycleSimulator::class)->simulate(3, 10, 42, $strategy, 100);
            $result = $report['result'];
            $this->assertEquals(array_intersect_key($result, $row), array_intersect_key($row, $result));
            $this->assertEquals(round($result['elapsed_minutes'] / 1440, 4), $row['elapsed_days']);
            $this->assertEquals(round(100 * $result['farming_expeditions'] / $result['expeditions'], 2), $row['farming_percent']);
            $this->assertSame(count($report['route_usage']), $row['locations_used']);
        }
    }

    public function test_command_reports_zero_farming_share_when_no_routes_are_available(): void
    {
        config(['locations' => []]);

        foreach ($this->runComparison()['strategies'] as $row) {
            $this->assertSame(0, $row['expeditions']);
            $this->assertSame(0, $row['farming_percent']);
            $this->assertSame(0, $row['locations_used']);
            $this->assertSame('no_battery_feasible_route', $row['stop_reason']);
        }
    }

    public function test_command_rejects_invalid_parameters(): void
    {
        foreach (['--runs' => '10junk', '--target-level' => 1, '--seed' => 'bad', '--max-expeditions' => 0] as $option => $value) {
            $this->artisan('expeditions:compare-strategies', [$option => $value])->assertFailed();
        }
    }

    private function runComparison(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'zero-comparison-');
        try {
            $this->artisan('expeditions:compare-strategies', [
                '--target-level' => 3,
                '--runs' => 10,
                '--max-expeditions' => 100,
                '--output' => $path,
            ])->assertSuccessful();

            return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            unlink($path);
        }
    }
}
