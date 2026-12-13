<?php

namespace App\Console\Commands;

use App\Services\PlayerSessionSchedule;
use App\Services\ResourceAwareExpeditionCycleSimulator;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SimulatePlayerBehavior extends Command
{
    protected $signature = 'expeditions:simulate-player
        {--profile=moderate : frequent, moderate, or rare}
        {--windows= : Override daily start minutes, separated by commas}
        {--window-minutes=30}
        {--days=30}
        {--seed=42}
        {--runs=100 : Samples per route, maximum 1000}
        {--strategy=xp_per_cycle_minute : Existing strategy or random}
        {--json : Write JSON to stdout}';

    protected $description = 'Simulate expedition progression across synthetic daily player sessions';

    public function handle(ResourceAwareExpeditionCycleSimulator $simulator): int
    {
        $profile = $this->option('profile');
        $starts = PlayerSessionSchedule::PROFILES[$profile] ?? null;
        if ($starts === null) {
            $this->error('Unknown activity profile.');

            return self::INVALID;
        }

        try {
            $window = $this->integerOption('window-minutes');
            $days = $this->integerOption('days');
            $runs = $this->integerOption('runs');
            $seed = $this->integerOption('seed');
            if ($runs < 1 || $runs > 1000 || $seed < 0 || $seed > 2147483647) {
                throw new InvalidArgumentException('Use 1–1000 samples per route and a nonnegative 32-bit seed.');
            }
            if ($this->option('windows') !== null) {
                $starts = array_map(fn (string $value): int => $this->integer($value, 'windows'), explode(',', $this->option('windows')));
            }
            $report = $simulator->simulate(20, $runs, $seed, $this->option('strategy'), 20_000,
                new PlayerSessionSchedule($starts, $window, $days));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        $report['profile'] = $this->option('windows') === null ? $profile : 'custom';
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Measure', 'Value'], collect($report['result'])
                ->map(fn ($value, $key) => [$key, $value ?? 'target reached'])->values()->all());
            $this->line('Additional minutes waiting for a session: '.$report['schedule']['session_delay_minutes']);
            $this->line('Unclaimed route: '.($report['schedule']['unclaimed_route'] ?? 'none'));
            $this->line('Inventory: '.json_encode($report['inventory'], JSON_THROW_ON_ERROR));
            $this->table(['Route', 'Completed', 'Progression', 'Farming'], array_map(
                static fn ($route, $counts) => [$route, $counts['total'], $counts['progression'], $counts['farming']],
                array_keys($report['route_usage']),
                $report['route_usage'],
            ));
            $this->line($report['limitations']);
        }

        return self::SUCCESS;
    }

    private function integerOption(string $name): int
    {
        return $this->integer($this->option($name), $name);
    }

    private function integer(string $value, string $name): int
    {
        $number = filter_var(trim($value), FILTER_VALIDATE_INT);
        if ($number === false) {
            throw new InvalidArgumentException("Invalid integer for --{$name}.");
        }

        return $number;
    }
}
