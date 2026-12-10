<?php

declare(strict_types=1);

use App\Http\Controllers\EmergencyPurchaseReceiptController;
use App\Http\Controllers\TrackingReportExportController;
use App\Livewire\Backup\Index as BackupIndex;
use App\Livewire\Integration\Status as IntegrationStatus;
use App\Livewire\Team\Index as TeamIndex;
use App\Livewire\Tracking;
use App\Livewire\Users\Profile;
use App\Livewire\Warehouses\Index as LocationsIndex;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

require __DIR__ . '/auth.php';

Route::get('/', fn () => redirect()->route('dashboard'));

// Receipt photos of emergency purchases, by signed link (also given to the existing system).
Route::get('/receipts/emergency/{purchase}', EmergencyPurchaseReceiptController::class)
    ->middleware('signed')->name('emergency-purchases.receipt');

// The scan station: workers, and admins.
Route::group(['prefix' => 'admin', 'middleware' => ['auth', 'auth.session', 'role:admin|branch-admin|worker']], function () {
    Route::livewire('/tracking/station', Tracking\Station::class)->name('tracking.station');
});

// Super admins and branch admins. Branch admins only ever see their own branches (App\Support\Branches).
Route::group(['prefix' => 'admin', 'middleware' => ['auth', 'auth.session', 'workers.station', 'role:admin|branch-admin']], function () {
    Route::livewire('/dashboard', Tracking\Overview::class)->name('dashboard');
    Route::livewire('/user/profile', Profile::class)->name('profile.index');

    Route::prefix('tracking')->name('tracking.')->group(function () {
        Route::livewire('/', Tracking\Overview::class)->name('overview');
        Route::livewire('/arrivals', Tracking\Arrivals::class)->name('arrivals');
        Route::livewire('/purchase-orders', Tracking\PurchaseOrders::class)->name('purchase-orders');
        Route::livewire('/transfers', Tracking\Transfers::class)->name('transfers');
        Route::livewire('/dispatch', Tracking\Dispatch::class)->name('dispatch');
        Route::livewire('/transfers/{transfer}/receive', Tracking\Receive::class)->name('receive');
        Route::livewire('/lookup', Tracking\Lookup::class)->name('lookup');
        Route::livewire('/history', Tracking\History::class)->name('history');
        Route::livewire('/reports', Tracking\Reports::class)->name('reports');
        Route::get('/reports/export', TrackingReportExportController::class)->name('reports.export');
        Route::livewire('/labels', Tracking\Labels::class)->name('labels');
        Route::livewire('/refills', Tracking\Refills::class)->name('refills');
        Route::livewire('/missing', Tracking\Missing::class)->name('missing');
        Route::livewire('/emergency-purchases', Tracking\EmergencyPurchases::class)->name('emergency');
        Route::livewire('/stock-takes', Tracking\StockTakes::class)->name('stocktake');
        Route::livewire('/client-requests', Tracking\ClientRequests::class)->name('client-requests');
    });
});

// Super admins only.
Route::group(['prefix' => 'admin', 'middleware' => ['auth', 'auth.session', 'workers.station', 'role:admin']], function () {
    // Who can sign in, their role and branch.
    Route::livewire('/team', TeamIndex::class)->name('team.index');

    // Locations: Head Office and the branches, with the email address their low-stock alerts go to.
    Route::livewire('/locations', LocationsIndex::class)->name('warehouses.index');

    // The link to the existing system: copied records and postings sent.
    Route::livewire('/integration', IntegrationStatus::class)->name('integration.status');

    Route::livewire('/backup', BackupIndex::class)->name('backup.index');
});

Livewire::setUpdateRoute(function ($handle, $path) {
    return Route::post($path, $handle);
});
