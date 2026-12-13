<?php

namespace App\Http\Controllers;

class InventoryController extends Controller
{
    public function index()
    {
        $robot = auth()->user()->robot;
        $robot->load(['inventories' => fn ($query) => $query->where('amount', '>', 0)->with('resource'), 'robotItems.item']);

        $warehouse = $robot->base
            ->buildings()
            ->with('warehouseInventories.resource')
            ->where('key', 'warehouse')
            ->where('status', 'active')
            ->first();

        return view('inventory', [
            'robot' => $robot,
            'warehouse' => $warehouse,
        ]);
    }
}
