<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Admin\AreaController;
use App\Http\Controllers\Admin\TicketingController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\CableController;
use App\Http\Controllers\CableCoreController;
use App\Http\Controllers\CoreSpliceController;
use App\Http\Controllers\CoreTerminationController;
use App\Http\Controllers\CoverageController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataTransferController;
use App\Http\Controllers\DraftController;
use App\Http\Controllers\InstallRequestController;
use App\Http\Controllers\LiveTicketController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\OdcController;
use App\Http\Controllers\OdpController;
use App\Http\Controllers\OdpPortController;
use App\Http\Controllers\OltController;
use App\Http\Controllers\OltPortController;
use App\Http\Controllers\OnuMonitorController;
use App\Http\Controllers\PhotoController;
use App\Http\Controllers\PopController;
use App\Http\Controllers\SpliceBoxController;
use App\Http\Controllers\SpliceSheetController;
use App\Http\Controllers\TicketingCustomerController;
use App\Http\Middleware\EnsureAdministrator;
use App\Http\Middleware\EnsureNotSales;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\HoldForApproval;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/map')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    // Open to every role, including sales.
    Route::get('coverage', [CoverageController::class, 'index'])->name('coverage');
    Route::get('coverage/check', [CoverageController::class, 'check'])->name('coverage.check');
    Route::get('coverage/odps/{odp}', [CoverageController::class, 'odp'])->name('coverage.odp');
    Route::get('map/features', [MapController::class, 'features'])->name('map.features');
    Route::get('map/search', [MapController::class, 'search'])->name('map.search');
    Route::get('map/resolve-link', [MapController::class, 'resolveLink'])->middleware('throttle:30,1')->name('map.resolve-link');
    Route::get('install-requests', [InstallRequestController::class, 'index'])->name('install-requests.index');
    Route::get('install-requests/create', [InstallRequestController::class, 'create'])->name('install-requests.create');
    Route::post('install-requests', [InstallRequestController::class, 'store'])->middleware('throttle:10,1')->name('install-requests.store');
});

Route::middleware(['auth', 'verified', EnsureNotSales::class])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    Route::inertia('bantuan', 'Help')->name('help');

    Route::get('map', [MapController::class, 'index'])->name('map');
    Route::get('map/nearest', [MapController::class, 'nearest'])->name('map.nearest');
    Route::get('map/tickets', [LiveTicketController::class, 'index'])->middleware('throttle:30,1')->name('map.tickets');
    Route::get('map/onus', [OnuMonitorController::class, 'map'])->middleware('throttle:30,1')->name('map.onus');
    Route::inertia('monitoring', 'Monitoring')->name('monitoring');
    Route::get('monitoring/onus', [OnuMonitorController::class, 'index'])->middleware('throttle:30,1')->name('monitoring.onus');
    Route::post('monitoring/onus/{onu}/refresh', [OnuMonitorController::class, 'refresh'])->middleware('throttle:10,1')->name('monitoring.onus.refresh');

    Route::get('pops/{pop}', [PopController::class, 'show'])->name('pops.show');
    Route::patch('pops/{pop}', [PopController::class, 'update'])->name('pops.update');
    Route::get('olts/options', [OltController::class, 'options'])->name('olts.options');
    Route::post('olts', [OltController::class, 'store'])->name('olts.store');
    Route::put('olts/{olt}', [OltController::class, 'update'])->name('olts.update');
    Route::delete('olts/{olt}', [OltController::class, 'destroy'])->name('olts.destroy');
    Route::patch('olt-ports/{port}', [OltPortController::class, 'update'])->name('olt-ports.update');
    Route::post('olt-ports/{port}/odcs', [OltPortController::class, 'connect'])->middleware(HoldForApproval::class)->name('olt-ports.connect');
    Route::delete('olt-ports/{port}/odcs/{odc}', [OltPortController::class, 'disconnect'])->middleware(HoldForApproval::class)->name('olt-ports.disconnect');

    Route::get('odcs/options', [OdcController::class, 'options'])->name('odcs.options');
    Route::apiResource('odcs', OdcController::class)->except('index')->middlewareFor(['store', 'update', 'destroy'], HoldForApproval::class);
    Route::apiResource('odps', OdpController::class)->except('index')->middlewareFor(['store', 'update', 'destroy'], HoldForApproval::class);
    Route::apiResource('joints', SpliceBoxController::class)->except('index')->middlewareFor(['store', 'update', 'destroy'], HoldForApproval::class);
    Route::patch('ports/{port}', [OdpPortController::class, 'update'])->middleware(HoldForApproval::class)->name('ports.update');
    Route::get('odps/{odp}/free-ports', [CustomerController::class, 'freePorts'])->name('odps.free-ports');
    Route::get('map/customers', [CustomerController::class, 'markers'])->name('map.customers');
    Route::get('ticketing-customers', [TicketingCustomerController::class, 'index'])->name('ticketing-customers.index');
    Route::get('customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
    Route::patch('customers/{customer}', [CustomerController::class, 'update'])->middleware(HoldForApproval::class)->name('customers.update');
    Route::post('customers/{customer}/move', [CustomerController::class, 'move'])->middleware(HoldForApproval::class)->name('customers.move');
    Route::get('cables/nearby', [CableController::class, 'nearby'])->name('cables.nearby');
    Route::patch('cable-cores/{core}', [CableCoreController::class, 'update'])->middleware(HoldForApproval::class)->name('cable-cores.update');
    Route::get('cable-cores/{core}/trace', [CoreSpliceController::class, 'trace'])->name('cable-cores.trace');
    Route::get('splices', [CoreSpliceController::class, 'index'])->name('splices.index');
    Route::post('splices', [CoreSpliceController::class, 'store'])->middleware(HoldForApproval::class)->name('splices.store');
    Route::delete('splices/{splice}', [CoreSpliceController::class, 'destroy'])->middleware(HoldForApproval::class)->name('splices.destroy');
    Route::get('splice-sheet/{kind}/{id}', [SpliceSheetController::class, 'show'])->whereNumber('id')->name('splice-sheet');
    Route::post('terminations', [CoreTerminationController::class, 'store'])->middleware(HoldForApproval::class)->name('terminations.store');
    Route::delete('terminations/{termination}', [CoreTerminationController::class, 'destroy'])->middleware(HoldForApproval::class)->name('terminations.destroy');
    Route::apiResource('cables', CableController::class)->except('index')->middlewareFor(['store', 'update', 'destroy'], HoldForApproval::class);
    Route::post('photos', [PhotoController::class, 'store'])->middleware(HoldForApproval::class)->name('photos.store');
    Route::get('photos/{photo}/file', [PhotoController::class, 'file'])->name('photos.file');
    Route::put('photos/{photo}', [PhotoController::class, 'update'])->middleware(HoldForApproval::class)->name('photos.update');
    Route::delete('photos/{photo}', [PhotoController::class, 'destroy'])->middleware(HoldForApproval::class)->name('photos.destroy');

    Route::get('data', [DataTransferController::class, 'index'])->name('data.index');
    Route::get('data/export/{format}', [DataTransferController::class, 'export'])->name('data.export');
    Route::get('data/template', [DataTransferController::class, 'template'])->name('data.template');
    Route::post('data/import', [DataTransferController::class, 'import'])->name('data.import');

    Route::get('activity', [ActivityLogController::class, 'index'])->name('activity.index');

    Route::get('approvals', [ApprovalController::class, 'index'])->name('approvals.index');
    Route::get('approvals/items/{changeRequest}', [ApprovalController::class, 'show'])->name('approvals.show');
    Route::get('approvals/items/{changeRequest}/files/{index}', [ApprovalController::class, 'file'])->whereNumber('index')->name('approvals.file');
    Route::get('approvals/{batch}/overlay', [ApprovalController::class, 'overlay'])->name('approvals.overlay');
    Route::post('approvals/{batch}/approve', [ApprovalController::class, 'approve'])->name('approvals.approve');
    Route::post('approvals/{batch}/reject', [ApprovalController::class, 'reject'])->name('approvals.reject');
    Route::post('approvals/{batch}/cancel', [ApprovalController::class, 'cancel'])->name('approvals.cancel');

    Route::get('drafts', [DraftController::class, 'index'])->name('drafts.index');
    Route::post('drafts/submit', [DraftController::class, 'submit'])->name('drafts.submit');
    Route::delete('drafts', [DraftController::class, 'destroyAll'])->name('drafts.destroy-all');
    Route::delete('drafts/{changeRequest}', [DraftController::class, 'destroy'])->name('drafts.destroy');

    Route::middleware(EnsureAdministrator::class)->prefix('admin')->name('admin.')->group(function () {
        Route::resource('areas', AreaController::class)->only(['index', 'store', 'update', 'destroy']);
        // The ODP-to-customer distance limit applies to everyone: super admin only, not helpdesk.
        Route::put('coverage-radius', [CoverageController::class, 'updateRadius'])->name('coverage-radius.update')
            ->middleware(EnsureSuperAdmin::class);

        Route::get('ticketing', [TicketingController::class, 'index'])->name('ticketing.index');
        Route::post('ticketing/sync', [TicketingController::class, 'sync'])->middleware('throttle:2,1')->name('ticketing.sync');
        Route::post('ticketing/link', [TicketingController::class, 'link'])->name('ticketing.link');
        Route::put('nms-olts/{nmsOlt}', [OnuMonitorController::class, 'mapOlt'])->name('nms-olts.update');
        // Documentation of the /api/v1 integration API, for the Ticketing team.
        Route::get('api-docs', [TicketingController::class, 'apiDocs'])->name('api-docs');

        // Helpdesk shares the admin menu but may not manage users.
        Route::resource('users', UserController::class)->only(['index', 'store', 'update', 'destroy'])
            ->middleware(EnsureSuperAdmin::class);
    });
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
