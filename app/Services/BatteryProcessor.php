<?php

namespace App\Services;

use App\Models\Robot;

class BatteryProcessor
{
    public function process(Robot $robot): void
    {
        $robot->transaction(fn (Robot $lockedRobot) => $this->accrue($lockedRobot));
        $robot->refresh();
    }

    /** Apply accumulated charge to a robot already loaded inside a gameplay transaction. */
    public function accrue(Robot $robot): void
    {
        $maxBattery = $robot->stats()->maxBattery($robot);

        if ($robot->battery >= $maxBattery) {
            return;
        }

        if (! $robot->battery_updated_at) {
            return;
        }

        $now = now();
        $secondsPassed = max(0, $robot->battery_updated_at->diffInSeconds($now, false));

        if ($secondsPassed <= 0) {
            return;
        }

        $chargePerSecond = $this->chargePerSecond($robot);

        if ($chargePerSecond <= 0) {
            return;
        }

        $restoredBattery = (int) floor($secondsPassed * $chargePerSecond);

        if ($restoredBattery < 1) {
            return;
        }

        $newBattery = min(
            $maxBattery,
            $robot->battery + $restoredBattery
        );

        $robot->update([
            'battery' => $newBattery,
            // Retain unused elapsed time between page visits.
            'battery_updated_at' => $newBattery >= $maxBattery
                ? $now
                : $robot->battery_updated_at->copy()->addSeconds((int) ceil($restoredBattery / $chargePerSecond)),
        ]);
    }

    public function secondsUntilFull(Robot $robot, int $maxBattery): ?int
    {
        $rate = $this->chargePerSecond($robot);
        if ($rate <= 0 || ! $robot->battery_updated_at) {
            return null;
        }

        $elapsed = $robot->battery_updated_at->diffInSeconds(now(), false);

        return (int) ceil(max(0, ($maxBattery - $robot->battery) / $rate - $elapsed));
    }

    private function chargePerSecond(Robot $robot): float
    {
        return (100 / (25 * 60)) * max(0, 100 + $robot->stats()->chargeRatePercent($robot)) / 100;
    }
}
