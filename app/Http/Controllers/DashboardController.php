<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Services\BatteryProcessor;
use App\Services\ExpeditionProcessor;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(
        ExpeditionProcessor $processor,
        BatteryProcessor $batteryProcessor
    ): View {
        $robot = Auth::user()->robot;

        $processor->processCompletedExpeditions($robot);
        $robot->refresh();

        $batteryProcessor->process($robot);
        $robot->load([
            'robotItems.item',
            'effects' => fn ($query) => $query->where('expires_at', '>', now())->orderBy('expires_at'),
        ]);

        $activeExpedition = $robot->expeditions()
            ->with(['location', 'logs' => fn ($q) => $q->orderBy('event_time')->orderBy('id')])
            ->where('status', 'in_progress')
            ->latest()
            ->first();

        $lastCompletedExpedition = $robot->expeditions()
            ->with(['location', 'logs' => fn ($q) => $q->orderBy('event_time')->orderBy('id')])
            ->whereIn('status', ['completed', 'aborted'])
            ->latest()
            ->first();

        $stats = $robot->stats();
        $maxBattery = $stats->maxBattery($robot);
        $energyModifier = $stats->energyCostPercent($robot);
        $durationModifier = $stats->durationPercent($robot);
        $ram = $stats->ram($robot);
        $locations = Location::all()->map(fn (Location $location) => [
            'location' => $location,
            'energy' => $location->energyCost($energyModifier),
            'duration' => $location->durationSeconds($ram, $durationModifier),
        ]);

        return view('dashboard', [
            'robot' => $robot,
            'activeExpedition' => $activeExpedition,
            'lastCompletedExpedition' => $lastCompletedExpedition,
            'usedStorage' => $robot->usedStorage(),
            'inventories' => $robot->inventories()->with('resource')->where('amount', '>', 0)->get(),
            'locations' => $locations,
            'maxBattery' => $maxBattery,
            'secondsUntilFull' => $batteryProcessor->secondsUntilFull($robot, $maxBattery),
        ]);
    }
}
