<?php

namespace App\Http\Controllers;

use App\Models\Expedition;
use App\Models\Location;
use App\Models\Robot;
use App\Services\BatteryProcessor;
use App\Services\ExpeditionLogGenerator;
use Illuminate\Http\RedirectResponse;

class ExpeditionController extends Controller
{
    public function start(
        Location $location,
        ExpeditionLogGenerator $logGenerator,
        BatteryProcessor $batteryProcessor,
    ): RedirectResponse {
        $robot = auth()->user()->robot;

        return $robot->transaction(function (Robot $robot) use ($location, $logGenerator, $batteryProcessor): RedirectResponse {
            if (! $location->isUnlockedFor($robot->level)) {
                return redirect()->route('dashboard')->with('error',
                    'Маршрут откроется на уровне '.$location->required_level.'.');
            }

            $activeExpedition = $robot->expeditions()
                ->where('status', 'in_progress')
                ->first();

            if ($activeExpedition) {
                return redirect()
                    ->route('dashboard')
                    ->with('error', 'Робот уже находится в экспедиции.');
            }

            $stats = $robot->stats();
            $batteryProcessor->accrue($robot);
            $energyCost = $location->energyCost($stats->energyCostPercent($robot));

            if ($robot->battery < $energyCost) {
                return redirect()
                    ->route('dashboard')
                    ->with(
                        'error',
                        'Недостаточно энергии. Требуется: '
                        .$energyCost
                        .'%, доступно: '
                        .$robot->battery
                        .'%.'
                    );
            }

            $startedAt = now();
            $robot->update([
                'battery' => $robot->battery - $energyCost,
                'battery_updated_at' => $startedAt,
            ]);

            $durationSeconds = $location->durationSeconds($stats->ram($robot), $stats->durationPercent($robot));

            $durationMinutes = (int) ceil($durationSeconds / 60);

            $expedition = Expedition::create([
                'robot_id' => $robot->id,
                'location_id' => $location->id,
                'status' => 'in_progress',
                'duration_minutes' => $durationMinutes,
                'battery_cost_paid' => $energyCost,
                'started_at' => $startedAt,
                'finished_at' => $startedAt->copy()->addSeconds($durationSeconds),
            ]);

            $logGenerator->generate($expedition);

            return redirect()
                ->route('dashboard')
                ->with('success', 'Робот отправлен в экспедицию.');
        });
    }
}
