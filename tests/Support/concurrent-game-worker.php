<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[$script, $directory, $worker, $method, $url, $payload] = $argv;
$directory = realpath($directory);
if ($directory === false || dirname($directory) !== realpath(sys_get_temp_dir())
    || ! preg_match('/^zero-rpg-concurrency-[a-f0-9]{32}$/D', basename($directory))
    || ! in_array($worker, ['a', 'b'], true)) {
    exit(2);
}

$database = $directory.'/game.sqlite';
if (is_link($database) || ! is_file($database)) {
    exit(2);
}

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
if (! $app->environment('testing') || $app->configurationIsCached()) {
    exit(2);
}

config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.url' => null,
    'database.connections.sqlite.database' => $database,
    'database.connections.sqlite.busy_timeout' => 250,
    'session.driver' => 'array',
    'cache.default' => 'array',
    'logging.default' => 'null',
    'expedition_event_rules.max_events_by_difficulty.1' => 0,
    'locations.drone_dump.xp' => ['min' => 5, 'max' => 5],
    'locations.drone_dump.loot' => [[
        'resource' => config('resources.scrap_metal.name'),
        'chance' => 100,
        'min' => 3,
        'max' => 3,
    ]],
]);
DB::purge();
if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== $database) {
    exit(2);
}

Carbon::setTestNow('2026-01-01 12:00:00');
Auth::guard()->setUser(User::query()->sole());
$diagnosis = null;
$app->make(ExceptionHandler::class)->reportable(function (Throwable $exception) use (&$diagnosis): void {
    $diagnosis = $exception::class;
    if ($exception instanceof PDOException) {
        $diagnosis .= ' SQLite code '.($exception->errorInfo[1] ?? 'unknown');
    }
});
$ready = false;
DB::listen(function (QueryExecuted $query) use ($directory, $worker, &$ready): void {
    if ($ready || $query->connection->transactionLevel() === 0
        || ! str_starts_with($query->sql, 'select * from "robots"')) {
        return;
    }

    $ready = true;
    touch($directory.'/'.$worker.'.ready');
    $peer = $directory.'/'.($worker === 'a' ? 'b' : 'a').'.ready';
    $deadline = hrtime(true) + 10_000_000_000;
    while (! is_file($peer)) {
        if (hrtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for overlapping robot transactions.');
        }
        usleep(10_000);
    }
});

$request = Request::create($url, $method, json_decode($payload, true, flags: JSON_THROW_ON_ERROR));
$response = $app->make(HttpKernel::class)->handle($request);
$session = $request->session();
echo json_encode([
    'overlap' => $ready,
    'status' => $response->getStatusCode(),
    'success' => $session->has('success'),
    'error' => $session->has('error'),
    'diagnosis' => $diagnosis,
], JSON_THROW_ON_ERROR);
