<?php

namespace App\Services;

use InvalidArgumentException;

final class PlayerSessionSchedule
{
    public const PROFILES = [
        'frequent' => [420, 540, 660, 840, 1020, 1200],
        'moderate' => [480, 1140],
        'rare' => [1140],
    ];

    public function __construct(
        public readonly array $starts,
        public readonly int $windowMinutes,
        public readonly int $days,
    ) {
        if ($starts === [] || $windowMinutes < 1 || $days < 1 || $days > 365) {
            throw new InvalidArgumentException('Use daily windows of positive length and 1–365 days.');
        }

        $previousEnd = 0;
        foreach ($starts as $start) {
            if (! is_int($start) || $start < $previousEnd || $start > 1440 - $windowMinutes) {
                throw new InvalidArgumentException('Daily windows must be sorted, disjoint, and end by midnight.');
            }
            $previousEnd = $start + $windowMinutes;
        }
    }

    public function horizon(): int
    {
        return $this->days * 1440;
    }

    public function nextInteraction(float $minute): float
    {
        $day = floor($minute / 1440) * 1440;
        foreach ($this->starts as $start) {
            if ($minute < $day + $start + $this->windowMinutes) {
                return max($minute, $day + $start);
            }
        }

        return $day + 1440 + $this->starts[0];
    }
}
