<?php

namespace App\Console\Commands;

use App\Services\FixtureDatabase;
use Illuminate\Console\Command;
use InvalidArgumentException;
use PDO;
use PDOException;

class CheckGameIntegrity extends Command
{
    protected $signature = 'game:check-integrity
        {--database= : Existing isolated SQLite fixture path}
        {--json : Write structured findings to stdout}';

    protected $description = 'Check an isolated fixture for invalid balances, links, and game states';

    public function handle(FixtureDatabase $guard): int
    {
        try {
            $path = $guard->path((string) $this->option('database'));
            if (! is_file($path)) {
                throw new InvalidArgumentException('The isolated fixture must already exist.');
            }
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        try {
            $pdo = new PDO('sqlite:'.$path, options: [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
            $pdo->beginTransaction();
            $findings = $this->findings($pdo);
            $pdo->commit();
        } catch (PDOException) {
            $this->error('Could not read the fixture schema as SQLite.');

            return self::INVALID;
        }

        $violations = count(array_filter($findings, fn (array $finding): bool => $finding['severity'] === 'error'));
        if ($this->option('json')) {
            $this->line(json_encode(['violations' => $violations, 'findings' => $findings], JSON_THROW_ON_ERROR));
        } else {
            $this->line("Violations: {$violations}");
            $this->table(['Table', 'ID', 'Severity', 'Confidence', 'Reason'], array_map('array_values', $findings));
        }

        return $violations > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function findings(PDO $pdo): array
    {
        $findings = [];
        $checks = [
            ['robots', 'invalid_robot_characteristics', 'level < 1 OR logistics_level < 1 OR cpu < 1 OR ram < 1 OR ssd < 1 OR battery < 0 OR integrity < 0 OR scraps < 0 OR xp < 0 OR logistics_xp < 0'],
            ['inventories', 'negative_inventory', 'amount < 0'],
            ['warehouse_inventories', 'negative_inventory', 'amount < 0'],
            ['expeditions', 'invalid_expedition_state', "status NOT IN ('in_progress','completed','aborted') OR finished_at < started_at OR duration_minutes < 0"],
            ['expeditions', 'multiple_active_expeditions', "status = 'in_progress' AND robot_id IN (SELECT robot_id FROM expeditions WHERE status = 'in_progress' GROUP BY robot_id HAVING COUNT(*) > 1)"],
            ['construction_requirements', 'invalid_requirement', 'required_amount <= 0 OR delivered_amount < 0 OR delivered_amount > required_amount'],
            ['construction_projects', 'invalid_construction_state', "status NOT IN ('in_progress','completed') OR (status = 'completed' AND EXISTS (SELECT 1 FROM construction_requirements WHERE construction_project_id = construction_projects.id AND delivered_amount < required_amount))"],
        ];
        foreach ($checks as [$table, $reason, $where]) {
            foreach ($pdo->query("SELECT id FROM {$table} WHERE {$where} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $findings[] = $this->finding($table, (int) $id, $reason);
            }
        }
        foreach ($pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $findings[] = $this->finding($row['table'], (int) $row['rowid'], 'broken_foreign_key');
        }
        $overdue = $pdo->prepare("SELECT id FROM expeditions WHERE status = 'in_progress' AND finished_at <= ? ORDER BY id");
        $overdue->execute([now()->toDateTimeString()]);
        foreach ($overdue->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $findings[] = $this->finding('expeditions', (int) $id, 'awaiting_lazy_completion', 'info', 'expected');
        }
        $unfinalized = $pdo->query("SELECT id FROM construction_projects
            WHERE status = 'in_progress' AND EXISTS
            (SELECT 1 FROM construction_requirements WHERE construction_project_id = construction_projects.id)
            AND NOT EXISTS (SELECT 1 FROM construction_requirements
                WHERE construction_project_id = construction_projects.id AND delivered_amount < required_amount)
            ORDER BY id");
        foreach ($unfinalized->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $findings[] = $this->finding('construction_projects', (int) $id, 'materials_complete_without_activation', 'warning', 'probable');
        }

        return $findings;
    }

    private function finding(string $table, int $id, string $reason, string $severity = 'error', string $confidence = 'confirmed'): array
    {
        return compact('table', 'id', 'severity', 'confidence', 'reason');
    }
}
