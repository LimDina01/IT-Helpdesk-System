<?php

use App\Http\Controllers\Portal\PortalAdminController;
use App\Http\Controllers\Portal\PortalAssetController;
use App\Http\Controllers\Portal\PortalAuthController;
use App\Http\Controllers\Portal\PortalCockpitController;
use App\Http\Controllers\Portal\PortalDashboardController;
use App\Http\Controllers\Portal\PortalLinkRequestController;
use App\Http\Controllers\Portal\PortalOverviewController;
use App\Http\Controllers\Portal\PortalSoftwareLicenseController;
use App\Http\Controllers\Portal\PortalTicketController;
use App\Http\Controllers\Tma\TmaAuthController;
use App\Http\Controllers\Tma\TmaTicketController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('tma.index');
});

/*
|--------------------------------------------------------------------------
| Telegram Mini App (TMA) Requester Portal Routes
|--------------------------------------------------------------------------
*/

// TMA Main Container View
Route::get('/tma', function () {
    return response()
        ->view('tma.app')
        ->header('Cache-Control', 'no-cache, no-store, must-revalidate, max-age=0')
        ->header('Pragma', 'no-cache')
        ->header('Expires', '0');
})->name('tma.index');

// TMA API
Route::prefix('tma/api')->group(function () {
    Route::post('/auth', [TmaAuthController::class, 'authenticate'])->middleware('throttle:30,1')->name('tma.auth');
    Route::post('/login', [TmaAuthController::class, 'webLogin'])->middleware('throttle:15,1')->name('tma.web-login');
    Route::post('/link-request', [TmaAuthController::class, 'requestLink'])->middleware('throttle:15,1')->name('tma.link-request');
    Route::post('/logout', [TmaAuthController::class, 'logout'])->name('tma.logout');
    Route::get('/form-data', [TmaTicketController::class, 'getFormData'])->name('tma.form-data');

    // Authenticated Requester Endpoints
    Route::middleware('auth:tma')->group(function () {
        Route::get('/tickets', [TmaTicketController::class, 'index'])->name('tma.tickets.index');
        Route::post('/tickets', [TmaTicketController::class, 'store'])->name('tma.tickets.store');
        Route::get('/tickets/{ticket}', [TmaTicketController::class, 'show'])->name('tma.tickets.show');
        Route::post('/tickets/{ticket}/leave', [TmaTicketController::class, 'leaveChat'])->name('tma.tickets.leave');
        Route::post('/tickets/{ticket}/messages', [TmaTicketController::class, 'addMessage'])->name('tma.tickets.messages.store');
        Route::post('/tickets/{ticket}/confirm', [TmaTicketController::class, 'confirmResolution'])->name('tma.tickets.confirm');
        Route::post('/tickets/{ticket}/reopen', [TmaTicketController::class, 'reopenTicket'])->name('tma.tickets.reopen');
        Route::post('/approvals/{approval}/approve', [TmaTicketController::class, 'approveStep'])->name('tma.approvals.approve');
        Route::post('/approvals/{approval}/escalate', [TmaTicketController::class, 'escalateStep'])->name('tma.approvals.escalate');
        Route::post('/approvals/{approval}/forward', [TmaTicketController::class, 'forwardStep'])->name('tma.approvals.forward');
        Route::post('/approvals/{approval}/reject', [TmaTicketController::class, 'rejectStep'])->name('tma.approvals.reject');
    });
});

// Authorized Private Attachment Download for TMA (Supports TMA session, Web Portal session, or Temporary Signed URL)
Route::get('/tma/tickets/{ticket}/attachments/{attachment}/download', [TmaTicketController::class, 'downloadAttachment'])
    ->scopeBindings()
    ->name('tma.attachments.download');

/*
|--------------------------------------------------------------------------
| Operations & Management Web Portal (Help Desk, Technicians, HOD, Admin)
|--------------------------------------------------------------------------
*/

Route::get('/login', [PortalAuthController::class, 'showLogin'])->name('login');

Route::prefix('portal')->group(function () {
    // Guest Authentication
    Route::get('/login', [PortalAuthController::class, 'showLogin'])->name('portal.login');
    Route::post('/login', [PortalAuthController::class, 'login'])->middleware('throttle:5,1')->name('portal.login.submit');
    Route::post('/logout', [PortalAuthController::class, 'logout'])->name('portal.logout');

    // Protected Staff Routes
    Route::middleware(['auth', 'staff'])->group(function () {
        Route::get('/', [PortalDashboardController::class, 'index'])->name('portal.dashboard');
        Route::get('/overview', [PortalOverviewController::class, 'index'])->name('portal.overview');

        // Ticket Management
        Route::get('/tickets/{ticket}', [PortalTicketController::class, 'show'])->name('portal.tickets.show');
        Route::get('/tickets/{ticket}/poll', [PortalTicketController::class, 'poll'])->name('portal.tickets.poll');
        Route::post('/tickets/{ticket}/assign', [PortalTicketController::class, 'assign'])->name('portal.tickets.assign');
        Route::post('/tickets/{ticket}/assign-me', [PortalTicketController::class, 'assignToMe'])->name('portal.tickets.assign-me');
        Route::post('/tickets/{ticket}/priority', [PortalTicketController::class, 'updatePriority'])->name('portal.tickets.priority');
        Route::post('/tickets/{ticket}/accept', [PortalTicketController::class, 'acceptAndStart'])->name('portal.tickets.accept');
        Route::post('/tickets/{ticket}/clarify', [PortalTicketController::class, 'requestClarification'])->name('portal.tickets.clarify');
        Route::post('/tickets/{ticket}/done', [PortalTicketController::class, 'markDone'])->name('portal.tickets.done');
        Route::post('/tickets/{ticket}/block', [PortalTicketController::class, 'markBlocked'])->name('portal.tickets.block');
        Route::post('/tickets/{ticket}/block-approve', [PortalTicketController::class, 'approveHold'])->name('portal.tickets.block.approve');
        Route::post('/tickets/{ticket}/block-reject', [PortalTicketController::class, 'rejectHold'])->name('portal.tickets.block.reject');
        Route::post('/tickets/{ticket}/messages', [PortalTicketController::class, 'addMessage'])->name('portal.tickets.messages.store');
        Route::get('/tickets/{ticket}/attachments/{attachment}/download', [PortalTicketController::class, 'downloadAttachment'])->scopeBindings()->name('portal.attachments.download');
        Route::post('/tickets/{ticket}/approvals/{approval}/approve', [PortalTicketController::class, 'approveStep'])->scopeBindings()->name('portal.tickets.approvals.approve');
        Route::post('/tickets/{ticket}/approvals/{approval}/escalate', [PortalTicketController::class, 'escalateStep'])->scopeBindings()->name('portal.tickets.approvals.escalate');
        Route::post('/tickets/{ticket}/approvals/{approval}/forward', [PortalTicketController::class, 'forwardStep'])->scopeBindings()->name('portal.tickets.approvals.forward');
        Route::post('/tickets/{ticket}/approvals/{approval}/reject', [PortalTicketController::class, 'rejectStep'])->scopeBindings()->name('portal.tickets.approvals.reject');
        Route::post('/tickets/{ticket}/reclassify', [PortalTicketController::class, 'reclassify'])->name('portal.tickets.reclassify');

        // Ticket Asset Linkage
        Route::post('/tickets/{ticket}/assets/attach', [PortalTicketController::class, 'attachAsset'])->name('portal.tickets.assets.attach');
        Route::delete('/tickets/{ticket}/assets/{asset}/detach', [PortalTicketController::class, 'detachAsset'])->name('portal.tickets.assets.detach');
        Route::post('/tickets/{ticket}/assets/parts', [PortalTicketController::class, 'recordAssetPart'])->name('portal.tickets.assets.parts');

        // IT Asset & Component Inventory
        Route::prefix('assets')->group(function () {
            Route::get('/', [PortalAssetController::class, 'index'])->name('portal.assets.index');
            Route::get('/export', [PortalAssetController::class, 'exportCsv'])->name('portal.assets.export');
            Route::post('/', [PortalAssetController::class, 'store'])->name('portal.assets.store');

            // Software & Digital Licenses
            Route::post('/licenses', [PortalSoftwareLicenseController::class, 'store'])->name('portal.assets.licenses.store');
            Route::put('/licenses/{license}', [PortalSoftwareLicenseController::class, 'update'])->name('portal.assets.licenses.update');
            Route::delete('/licenses/{license}', [PortalSoftwareLicenseController::class, 'destroy'])->name('portal.assets.licenses.destroy');
            Route::post('/licenses/{license}/assign', [PortalSoftwareLicenseController::class, 'assignSeat'])->name('portal.assets.licenses.assign');
            Route::delete('/licenses/assignments/{assignment}', [PortalSoftwareLicenseController::class, 'removeSeat'])->name('portal.assets.licenses.unassign');

            Route::get('/{asset}', [PortalAssetController::class, 'show'])->name('portal.assets.show');
            Route::put('/{asset}', [PortalAssetController::class, 'update'])->name('portal.assets.update');
            Route::delete('/{asset}', [PortalAssetController::class, 'destroy'])->name('portal.assets.destroy');

            // Asset Components (RAM, SSDs, etc.)
            Route::post('/{asset}/components', [PortalAssetController::class, 'storeComponent'])->name('portal.assets.components.store');
            Route::delete('/{asset}/components/{component}', [PortalAssetController::class, 'destroyComponent'])->scopeBindings()->name('portal.assets.components.destroy');

            // Loose Spare Parts Stock
            Route::post('/spares/stock', [PortalAssetController::class, 'storeSpareComponent'])->name('portal.assets.spares.store');
        });

        // Option B: Telegram Account Link Requests
        Route::get('/link-requests', [PortalLinkRequestController::class, 'index'])->name('portal.link-requests.index');
        Route::post('/link-requests/{linkRequest}/approve', [PortalLinkRequestController::class, 'approve'])->name('portal.link-requests.approve');
        Route::post('/link-requests/{linkRequest}/reject', [PortalLinkRequestController::class, 'reject'])->name('portal.link-requests.reject');

        // Sprint 5: HOD Executive Operations Cockpit
        Route::get('/cockpit', [PortalCockpitController::class, 'index'])->name('portal.cockpit');
        Route::post('/cockpit/override-priority/{ticket}', [PortalCockpitController::class, 'overridePriority'])->name('portal.cockpit.override-priority');

        // Sprint 5: System Administration Workspace
        Route::prefix('admin')->group(function () {
            Route::get('/', [PortalAdminController::class, 'index'])->name('portal.admin.index');
            Route::post('/categories', [PortalAdminController::class, 'storeCategory'])->name('portal.admin.categories.store');
            Route::put('/categories/{category}', [PortalAdminController::class, 'updateCategory'])->name('portal.admin.categories.update');
            Route::post('/categories/{category}/toggle', [PortalAdminController::class, 'toggleCategory'])->name('portal.admin.categories.toggle');
            Route::delete('/categories/{category}', [PortalAdminController::class, 'destroyCategory'])->name('portal.admin.categories.destroy');

            Route::get('/holidays', [PortalAdminController::class, 'holidays'])->name('portal.admin.holidays');
            Route::post('/holidays', [PortalAdminController::class, 'storeHoliday'])->name('portal.admin.holidays.store');
            Route::delete('/holidays/{holiday}', [PortalAdminController::class, 'destroyHoliday'])->name('portal.admin.holidays.destroy');

            Route::get('/users', [PortalAdminController::class, 'users'])->name('portal.admin.users');
            Route::post('/users', [PortalAdminController::class, 'storeUser'])->name('portal.admin.users.store');
            Route::post('/users/tma', [PortalAdminController::class, 'storeTmaUser'])->name('portal.admin.users.tma.store');
            Route::put('/users/{user}', [PortalAdminController::class, 'updateUser'])->name('portal.admin.users.update');
            Route::post('/users/{user}/roles', [PortalAdminController::class, 'updateUserRoles'])->name('portal.admin.users.roles');
            Route::post('/users/{user}/toggle', [PortalAdminController::class, 'toggleUserActive'])->name('portal.admin.users.toggle');
            Route::post('/users/{user}/toggle-portal', [PortalAdminController::class, 'togglePortalAccess'])->name('portal.admin.users.toggle-portal');
            Route::post('/users/{user}/unlink-telegram', [PortalAdminController::class, 'unlinkTelegram'])->name('portal.admin.users.unlink-telegram');

            // Organization Management (Departments & Branches)
            Route::get('/organization', [PortalAdminController::class, 'organization'])->name('portal.admin.organization');
            Route::post('/departments', [PortalAdminController::class, 'storeDepartment'])->name('portal.admin.departments.store');
            Route::put('/departments/{department}', [PortalAdminController::class, 'updateDepartment'])->name('portal.admin.departments.update');
            Route::post('/departments/{department}/approver', [PortalAdminController::class, 'updateDepartmentApprover'])->name('portal.admin.departments.approver');
            Route::post('/departments/{department}/approvers', [PortalAdminController::class, 'storeDepartmentApprover'])->name('portal.admin.departments.approvers.store');
            Route::put('/departments/{department}/approvers/{approver}', [PortalAdminController::class, 'updateDepartmentApproverCard'])->name('portal.admin.departments.approvers.update');
            Route::delete('/departments/{department}/approvers/{approver}', [PortalAdminController::class, 'deleteDepartmentApprover'])->name('portal.admin.departments.approvers.destroy');
            Route::post('/departments/{department}/toggle', [PortalAdminController::class, 'toggleDepartment'])->name('portal.admin.departments.toggle');
            Route::delete('/departments/{department}', [PortalAdminController::class, 'destroyDepartment'])->name('portal.admin.departments.destroy');

            Route::post('/branches', [PortalAdminController::class, 'storeBranch'])->name('portal.admin.branches.store');
            Route::put('/branches/{branch}', [PortalAdminController::class, 'updateBranch'])->name('portal.admin.branches.update');
            Route::post('/branches/{branch}/manager', [PortalAdminController::class, 'updateBranchManager'])->name('portal.admin.branches.manager');
            Route::post('/branches/{branch}/approvers', [PortalAdminController::class, 'storeBranchDepartmentApprover'])->name('portal.admin.branches.approvers.store');
            Route::post('/branches/{branch}/toggle', [PortalAdminController::class, 'toggleBranch'])->name('portal.admin.branches.toggle');
            Route::delete('/branches/{branch}', [PortalAdminController::class, 'destroyBranch'])->name('portal.admin.branches.destroy');

            // Dedicated Approvers & Levels Tab
            Route::get('/approvers', [PortalAdminController::class, 'approvers'])->name('portal.admin.approvers');
            Route::post('/approvers', [PortalAdminController::class, 'storeApprover'])->name('portal.admin.approvers.store');
            Route::put('/approvers/{approver}', [PortalAdminController::class, 'updateApprover'])->name('portal.admin.approvers.update');
            Route::delete('/approvers/{approver}', [PortalAdminController::class, 'destroyApprover'])->name('portal.admin.approvers.destroy');
        });
    });
});
