<?php

namespace App\Console\Commands;

use App\Services\ResourceAwareExpeditionCycleSimulator;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

class CompareExpeditionStrategies extends Command
{
    protected $signature = 'expeditions:compare-strategies
        {--target-level=20}
        {--runs=100}
        {--seed=42}
        {--max-expeditions=100000}
        {--output= : Optional JSON output path}';

    protected $description = 'Compare expedition progression strategies using the same simulation parameters';

    public function handle(ResourceAwareExpeditionCycleSimulator $simulator): int
    {
        $targetLevel = filter_var($this->option('target-level'), FILTER_VALIDATE_INT);
        $runs = filter_var($this->option('runs'), FILTER_VALIDATE_INT);
        $seed = filter_var($this->option('seed'), FILTER_VALIDATE_INT);
        $maxExpeditions = filter_var($this->option('max-expeditions'), FILTER_VALIDATE_INT);
        if ($targetLevel === false || $runs === false || $seed === false || $maxExpeditions === false) {
            $this->error('Simulation parameters must be integers.');

            return self::FAILURE;
        }

        $strategies = [];
        try {
            foreach (ResourceAwareExpeditionCycleSimulator::STRATEGIES as $strategy) {
                $report = $simulator->simulate($targetLevel, $runs, $seed, $strategy, $maxExpeditions);
                $result = $report['result'];
                $strategies[$strategy] = [
                    'reached_level' => $result['reached_level'],
                    'elapsed_minutes' => $result['elapsed_minutes'],
                    'elapsed_days' => round($result['elapsed_minutes'] / 1440, 4),
                    'waiting_minutes' => $result['waiting_minutes'],
                    'expeditions' => $result['expeditions'],
                    'repairs' => $result['repairs'],
                    'farming_expeditions' => $result['farming_expeditions'],
                    'farming_percent' => $result['expeditions'] === 0
                        ? 0
                        : round(100 * $result['farming_expeditions'] / $result['expeditions'], 2),
                    'locations_used' => count($report['route_usage']),
                    'stop_reason' => $result['stop_reason'],
                ];
            }
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(
            ['Strategy', 'Level', 'Minutes', 'Days', 'Waiting (min)', 'Expeditions', 'Repairs', 'Farming', 'Farming %', 'Locations', 'Stop reason'],
            array_map(static fn ($strategy, $row) => [
                $strategy, ...array_values(array_replace($row, ['stop_reason' => $row['stop_reason'] ?? 'none'])),
            ], array_keys($strategies), $strategies)
        );
        $this->warn($report['limitations']);

        $path = $this->option('output');
        if ($path !== null && $path !== '') {
            $directory = dirname($path);
            if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
                $this->error('Cannot create output directory.');

                return self::FAILURE;
            }

            $data = ['parameters' => compact('targetLevel', 'runs', 'seed', 'maxExpeditions'), 'strategies' => $strategies];
            if (file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) === false) {
                $this->error('Cannot write JSON report.');

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
