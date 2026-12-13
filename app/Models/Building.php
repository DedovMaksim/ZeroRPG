<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Building extends Model
{
    protected $fillable = [
        'base_id',
        'key',
        'name',
        'level',
        'status',
        'capacity',
    ];

    public function base(): BelongsTo
    {
        return $this->belongsTo(Base::class);
    }

    public function warehouseInventories(): HasMany
    {
        return $this->hasMany(WarehouseInventory::class);
    }

    public function usedStorage(): int
    {
        return (int) $this->warehouseInventories()
            ->join('resources', 'resources.id', '=', 'warehouse_inventories.resource_id')
            ->sum($this->getConnection()->raw('warehouse_inventories.amount * resources.storage_size'));
    }

    public function freeStorage(): int
    {
        return max(0, $this->capacity - $this->usedStorage());
    }
}
