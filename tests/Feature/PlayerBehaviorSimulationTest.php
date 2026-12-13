<?php

namespace Tests\Feature;

use App\Services\ExpeditionBalanceSimulator;
use App\Services\PlayerSessionSchedule;
use App\Services\ResourceAwareExpeditionCycleSimulator;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class PlayerBehaviorSimulationTest extends TestCase
{
    public function test_window_boundaries_and_overnight_gap(): void
    {
        $schedule = new PlayerSessionSchedule([60, 1200], 15, 2);

        $this->assertSame(60.0, $schedule->nextInteraction(0));
        $this->assertSame(74.5, $schedule->nextInteraction(74.5));
        $this->assertSame(1200.0, $schedule->nextInteraction(75));
        $this->assertSame(1500.0, $schedule->nextInteraction(1215));
    }

    public function test_a_run_is_claimed_at_the_next_session_and_calendar_minutes_reconcile(): void
    {
        $routes = ['drone_dump' => ['required_level' => 1, 'base_duration_minutes' => 5]];
        config(['locations' => $routes]);
        $this->mock(ExpeditionBalanceSimulator::class)->shouldReceive('simulate')->andReturn([
            'carried_loot_per_run' => ['Металлолом' => 3],
            'effective_battery_cost' => 80,
            'xp_per_run' => 2,
            'integrity_loss_per_run' => 0,
        ]);
        $simulator = app(ResourceAwareExpeditionCycleSimulator::class);
        $oneDay = $simulator->simulate(schedule: new PlayerSessionSchedule([1200], 1, 1));
        $this->assertSame(0, $oneDay['result']['expeditions']);
        $this->assertSame([], $oneDay['inventory']);
        $this->assertSame('drone_dump', $oneDay['schedule']['unclaimed_route']);
        $twoDays = $simulator->simulate(schedule: new PlayerSessionSchedule([1200], 1, 2));
        $result = $twoDays['result'];
        $this->assertSame('calendar_horizon', $result['stop_reason']);
        $this->assertSame(1, $result['expeditions']);
        $this->assertSame(2.0, $result['remaining_xp']);
        $this->assertSame(3, $twoDays['inventory']['scrap_metal']);
        $this->assertSame(2880.0, $result['elapsed_minutes']);
        $this->assertEquals($result['elapsed_minutes'], $result['expedition_minutes']
            + $result['waiting_minutes'] + $twoDays['schedule']['session_delay_minutes']);
    }

    public function test_cli_emits_reproducible_json_and_rejects_overlapping_windows(): void
    {
        $kernel = app(Kernel::class);
        $arguments = new ArrayInput(['command' => 'expeditions:simulate-player', '--days' => 2,
            '--runs' => 10, '--seed' => 7, '--strategy' => 'random', '--json' => true]);
        $first = new BufferedOutput;
        $second = new BufferedOutput;
        $this->assertSame(0, $kernel->handle(clone $arguments, $first));
        $this->assertSame(0, $kernel->handle(clone $arguments, $second));
        $json = $first->fetch();
        $this->assertSame($json, $second->fetch());
        $result = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(7, $result['parameters']['seed']);
        $this->assertSame('moderate', $result['profile']);
        $this->artisan('expeditions:simulate-player', ['--windows' => '40,41'])->assertExitCode(2);
    }
}
