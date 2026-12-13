<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Location extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
        'difficulty',
        'required_level',
        'base_duration_minutes',
        'battery_cost',
    ];

    public function isUnlockedFor(int $level): bool
    {
        return $level >= $this->required_level;
    }

    public function energyCost(int $modifier): int
    {
        return max(0, (int) ceil($this->battery_cost * (100 + $modifier) / 100));
    }

    public function durationSeconds(int $ram, int $modifier): int
    {
        $ramReduction = min(50, log(max(1, $ram) / 4, 2) * 1.1);
        $duration = (int) round($this->base_duration_minutes * 60 * (1 - $ramReduction / 100));

        return max(60, (int) round($duration * (100 + $modifier) / 100));
    }

    public function expeditions(): HasMany
    {
        return $this->hasMany(Expedition::class);
    }
}
