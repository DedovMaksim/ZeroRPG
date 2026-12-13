<?php

namespace App\Models;

use App\Services\RobotStatsCalculator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use PDOException;

class Robot extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'version',
        'cpu',
        'ram',
        'ssd',
        'battery',
        'integrity',
        'scraps',
        'battery_updated_at',
        'level',
        'xp',
        'logistics_level',
        'logistics_xp',
    ];

    protected $casts = [
        'battery_updated_at' => 'datetime',
    ];

    /** Reload the robot under the transaction's write coordination before making gameplay decisions. */
    public function transaction(callable $action): mixed
    {
        $connection = $this->getConnection();
        $callback = fn () => $action($this->newQuery()->whereKey($this->id)->lockForUpdate()->firstOrFail());

        if ($connection->getDriverName() !== 'sqlite' || $connection->transactionLevel() !== 0) {
            return $connection->transaction($callback, 3);
        }

        // A deferred SQLite transaction can lose its write upgrade after reading.
        // Restart the whole operation after giving the competing writer time to commit.
        $delays = [40_000, 120_000];
        foreach ($delays as $delay) {
            try {
                return $connection->transaction($callback);
            } catch (PDOException $exception) {
                $sqliteCode = (int) ($exception->errorInfo[1] ?? 0) & 0xFF;
                if (! in_array($sqliteCode, [5, 6], true) || $connection->transactionLevel() !== 0) {
                    throw $exception;
                }
                usleep($delay);
            }
        }

        return $connection->transaction($callback);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function robotItems(): HasMany
    {
        return $this->hasMany(RobotItem::class);
    }

    public function stats(): RobotStatsCalculator
    {
        return app(RobotStatsCalculator::class);
    }

    public function effects(): HasMany
    {
        return $this->hasMany(RobotEffect::class);
    }

    public function inventories(): HasMany
    {
        return $this->hasMany(Inventory::class);
    }

    public function expeditions(): HasMany
    {
        return $this->hasMany(Expedition::class);
    }

    public function xpForNextLevel(): int
    {
        return 100
            + (($this->level - 1) * 50)
            + (($this->level - 1) ** 2 * 25);
    }

    public function levelProgressPercent(): int
    {
        return min(
            100,
            (int) (($this->xp / $this->xpForNextLevel()) * 100)
        );
    }

    public function maxIntegrity(): int
    {
        return 100 + (($this->level - 1) * 5);
    }

    public function maxBattery(): int
    {
        return 100 + (($this->level - 1) * 5);
    }

    public function xpForNextLogisticsLevel(): int
    {
        return 50 + (($this->logistics_level - 1) * 25);
    }

    public function logisticsBonusSsd(): int
    {
        return ($this->logistics_level - 1) * 2;
    }

    public function maxSsd(): int
    {
        return $this->ssd + $this->logisticsBonusSsd();
    }

    /** @return list<int> Levels reached by this award, in order. */
    public function gainExpeditionXp(int $xp): array
    {
        $levels = [];
        $this->xp += max(0, $xp);

        while ($this->xp >= $this->xpForNextLevel()) {
            $this->xp -= $this->xpForNextLevel();
            $levels[] = ++$this->level;
            $this->cpu++;
            $this->ram = 4 * (2 ** ($this->level - 1));
            $this->ssd++;
            $this->battery += 5;
            $this->integrity += 5;
        }

        $this->save();

        return $levels;
    }

    public function gainLogisticsXp(int $xp): void
    {
        if ($xp <= 0) {
            return;
        }

        $this->logistics_xp += $xp;

        while ($this->logistics_xp >= $this->xpForNextLogisticsLevel()) {
            $this->logistics_xp -= $this->xpForNextLogisticsLevel();
            $this->logistics_level++;
        }

        $this->save();
    }

    public function usedStorage(): int
    {
        return (int) $this->inventories()
            ->join('resources', 'resources.id', '=', 'inventories.resource_id')
            ->sum($this->getConnection()->raw('inventories.amount * resources.storage_size'));
    }

    public function freeStorage(): int
    {
        return max(0, $this->totalStorage() - $this->usedStorage());
    }

    public function totalStorage(): int
    {
        return $this->stats()->maxSsd($this);
    }

    public function base(): HasOne
    {
        return $this->hasOne(Base::class);
    }
}
