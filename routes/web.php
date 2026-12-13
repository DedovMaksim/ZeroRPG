<?php

use App\Http\Controllers\ArchiveController;
use App\Http\Controllers\BuildingConstructionController;
use App\Http\Controllers\CentralAiController;
use App\Http\Controllers\ConstructionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExpeditionController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\MarketController;
use App\Http\Controllers\RobotItemController;
use App\Http\Controllers\RobotRepairController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\WarehouseUpgradeController;
use App\Http\Middleware\PreventDuplicateGameSubmission;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome');

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

Route::post('/expeditions/start/{location}', [ExpeditionController::class, 'start'])
    ->middleware(['auth', 'verified', PreventDuplicateGameSubmission::class])
    ->name('expeditions.start');

Route::get('/market', [MarketController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('market.index');

Route::post('/market/sell-all', [MarketController::class, 'sellAll'])
    ->middleware(['auth', 'verified', PreventDuplicateGameSubmission::class])
    ->name('market.sell-all');

Route::post('/market/sell', [MarketController::class, 'sell'])
    ->middleware(['auth', 'verified', PreventDuplicateGameSubmission::class])
    ->name('market.sell');

Route::get('/archive', [ArchiveController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('archive.index');

Route::get('/inventory', [InventoryController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('inventory');

Route::get('/central-ai', [CentralAiController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('central-ai');

Route::post('/construction/requirements/{requirement}/transfer', [ConstructionController::class, 'transfer'])
    ->middleware(['auth', 'verified', PreventDuplicateGameSubmission::class])
    ->name('construction.transfer');

Route::post('/warehouse/deposit/{inventory}', [WarehouseController::class, 'deposit'])
    ->middleware(['auth', 'verified', PreventDuplicateGameSubmission::class])
    ->name('warehouse.deposit');

Route::post('/warehouse/withdraw/{warehouseInventory}', [WarehouseController::class, 'withdraw'])
    ->middleware(['auth', 'verified', PreventDuplicateGameSubmission::class])
    ->name('warehouse.withdraw');

Route::middleware(['auth', 'verified', PreventDuplicateGameSubmission::class])->group(function () {
    Route::post('/items/{item}/buy', [RobotItemController::class, 'buy'])->name('items.buy');
    Route::post('/robot-items/{robotItem}/equip', [RobotItemController::class, 'equip'])->name('robot-items.equip');
    Route::post('/robot-items/{robotItem}/unequip', [RobotItemController::class, 'unequip'])->name('robot-items.unequip');
});

Route::post('/warehouse/upgrade', [WarehouseUpgradeController::class, 'store'])
    ->middleware(['auth', 'verified', PreventDuplicateGameSubmission::class])
    ->name('warehouse.upgrade');

Route::post('/buildings/{key}/construct', [BuildingConstructionController::class, 'store'])
    ->middleware(['auth', 'verified', PreventDuplicateGameSubmission::class])
    ->name('buildings.construct');

Route::post('/robot/repair', [RobotRepairController::class, 'store'])
    ->middleware(['auth', 'verified', PreventDuplicateGameSubmission::class])
    ->name('robot.repair');

require __DIR__.'/auth.php';
