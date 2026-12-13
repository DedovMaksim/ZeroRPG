<?php

namespace App\Services;

use App\Models\Expedition;
use App\Models\ExpeditionLog;
use App\Models\Resource;

class ExpeditionLootGenerator
{
    public function __construct(private LootPrioritySorter $sorter) {}

    public function generate(Expedition $expedition): array
    {
        $lootTable = $this->getLootTable($expedition->location->slug);
        $robot = $expedition->robot;
        $cpuBonus = $robot->stats()->lootBonus($robot);
        $lootMultiplier = 100 + $robot->stats()->lootPercent($robot);

        $generatedLoot = [];
        $reportLoot = [];

        foreach ($lootTable as $lootItem) {
            if (rand(1, 100) <= $lootItem['chance']) {
                $generatedLoot[] = [
                    'resource' => $lootItem['resource'],
                    'amount' => max(0, (int) round((rand($lootItem['min'], $lootItem['max']) + $cpuBonus) * $lootMultiplier / 100)),
                ];
            }
        }

        if (empty($generatedLoot)) {
            $guaranteedItem = $lootTable[array_rand($lootTable)];

            $generatedLoot[] = [
                'resource' => $guaranteedItem['resource'],
                'amount' => max(0, (int) round((rand($guaranteedItem['min'], $guaranteedItem['max']) + $cpuBonus) * $lootMultiplier / 100)),
            ];
        }

        $freeStorage = $robot->freeStorage();
        $resources = Resource::whereIn('name', array_column($generatedLoot, 'resource'))->get()->keyBy('name');

        foreach ($this->sorter->sort($generatedLoot) as $item) {
            if ($item['amount'] <= 0) {
                continue;
            }
            $resource = $resources->get($item['resource']);

            if (! $resource) {
                continue;
            }

            $requiredStorage = $item['amount'] * $resource->storage_size;

            if ($freeStorage <= 0) {
                ExpeditionLog::create([
                    'expedition_id' => $expedition->id,
                    'minute' => $expedition->duration_minutes,
                    'event_type' => 'storage_full',
                    'message' => 'Склад заполнен. Робот не смог унести: '
                        .$resource->name,
                    'event_time' => $expedition->finished_at,
                ]);

                continue;
            }

            if ($requiredStorage > $freeStorage) {
                $canTake = intdiv((int) $freeStorage, (int) $resource->storage_size);

                if ($canTake <= 0) {
                    ExpeditionLog::create([
                        'expedition_id' => $expedition->id,
                        'minute' => $expedition->duration_minutes,
                        'event_type' => 'storage_full',
                        'message' => 'Недостаточно места для ресурса: '
                            .$resource->name,
                        'event_time' => $expedition->finished_at,
                    ]);

                    continue;
                }

                $robot->inventories()->firstOrCreate(['resource_id' => $resource->id], ['amount' => 0])->increment('amount', $canTake);
                $freeStorage -= $canTake * $resource->storage_size;

                $reportLoot[] = [
                    'resource' => $resource->name,
                    'amount' => $canTake,
                ];

                ExpeditionLog::create([
                    'expedition_id' => $expedition->id,
                    'minute' => $expedition->duration_minutes,
                    'event_type' => 'loot_partial',
                    'message' => 'Получено: '
                        .$resource->name
                        .' +'
                        .$canTake
                        .'. Остальное не поместилось на складе.',
                    'event_time' => $expedition->finished_at,
                ]);

                continue;
            }

            $robot->inventories()->firstOrCreate(['resource_id' => $resource->id], ['amount' => 0])->increment('amount', $item['amount']);
            $freeStorage -= $requiredStorage;

            $reportLoot[] = [
                'resource' => $resource->name,
                'amount' => $item['amount'],
            ];

            ExpeditionLog::create([
                'expedition_id' => $expedition->id,
                'minute' => $expedition->duration_minutes,
                'event_type' => 'loot',
                'message' => 'Получено: '
                    .$resource->name
                    .' +'
                    .$item['amount'],
                'event_time' => $expedition->finished_at,
            ]);
        }

        return $reportLoot;
    }

    private function getLootTable(string $locationSlug): array
    {
        return config("locations.{$locationSlug}.loot", [
            [
                'resource' => 'Металлолом',
                'chance' => 100,
                'min' => 1,
                'max' => 3,
            ],
        ]);
    }
}
