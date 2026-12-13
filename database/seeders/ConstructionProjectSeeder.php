<?php

namespace Database\Seeders;

use App\Models\Base;
use App\Models\ConstructionProject;
use App\Models\ConstructionRequirement;
use App\Models\Resource;
use Illuminate\Database\Seeder;

class ConstructionProjectSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $base = Base::first();

        if (! $base) {
            return;
        }

        // Защита от повторного создания
        if (ConstructionProject::where('key', 'warehouse')->exists()) {
            return;
        }

        $warehouse = config('buildings.warehouse');
        $project = ConstructionProject::create([
            'base_id' => $base->id,
            'key' => 'warehouse',
            'name' => $warehouse['name'],
            'description' => $warehouse['description'],
            'status' => 'in_progress',
        ]);

        foreach ($warehouse['cost'] as $slug => $requiredAmount) {

            $resource = Resource::where('slug', $slug)->first();

            if (! $resource) {
                continue;
            }

            ConstructionRequirement::create([
                'construction_project_id' => $project->id,
                'resource_id' => $resource->id,
                'required_amount' => $requiredAmount,
                'delivered_amount' => 0,
            ]);
        }
    }
}
