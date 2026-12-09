<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Role;
use App\Models\TelegramLinkRequest;
use App\Models\User;
use App\Services\TelegramNotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class PortalLinkRequestController extends Controller
{
    /**
     * Display pending and reviewed Telegram link requests.
     */
    public function index(Request $request): View
    {
        abort_unless(Auth::user()->hasAnyRole(['helpdesk', 'hod', 'system_admin']), 403);

        $status = $request->input('status', 'pending');

        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [10, 15, 25, 50], true)) {
            $perPage = 15;
        }

        $requests = TelegramLinkRequest::with(['employee.branch', 'employee.department', 'reviewer'])
            ->where('status', $status)
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->withQueryString();

        $pendingCount = TelegramLinkRequest::where('status', 'pending')->count();
        $approvedCount = TelegramLinkRequest::where('status', 'approved')->count();
        $rejectedCount = TelegramLinkRequest::where('status', 'rejected')->count();

        return view('portal.link-requests', compact(
            'requests',
            'status',
            'pendingCount',
            'approvedCount',
            'rejectedCount',
            'perPage'
        ));
    }

    /**
     * Approve an employee Telegram account link request.
     */
    public function approve(TelegramLinkRequest $linkRequest): RedirectResponse
    {
        abort_unless(Auth::user()->hasAnyRole(['helpdesk', 'hod', 'system_admin']), 403);

        if ($linkRequest->status !== 'pending') {
            return back()->withErrors(['error' => 'This request has already been processed.']);
        }

        $employee = Employee::where('employee_code', $linkRequest->employee_code)->first();

        if (! $employee || ! $employee->is_active) {
            return back()->withErrors(['error' => 'Associated employee record was not found or is inactive.']);
        }

        $existingUser = User::where('employee_id', $employee->id)->first();
        if ($existingUser && ! $existingUser->is_active) {
            return back()->withErrors(['error' => 'Cannot approve link request for a suspended user account.']);
        }

        $user = Auth::user();

        DB::transaction(function () use ($linkRequest, $employee, $user) {
            // 1. Mark request as approved
            $linkRequest->update([
                'status' => 'approved',
                'reviewed_by_id' => $user->id,
                'reviewed_at' => now(),
            ]);

            // 2. Find or create the user record
            $appUser = User::firstOrNew(['employee_id' => $employee->id]);
            $appUser->name = $appUser->exists && $appUser->id === 1 ? $appUser->name : $employee->full_name;
            // Protect primary test admin email from being overwritten
            if (! $appUser->exists || ($appUser->id !== 1 && $appUser->email !== 'admin@cbvh.com.kh')) {
                $appUser->email = $employee->email;
            }
            $appUser->telegram_id = $linkRequest->telegram_id;
            $appUser->telegram_username = $linkRequest->telegram_username;
            $appUser->is_active = true;
            if (! $appUser->password) {
                $appUser->password = Hash::make('Password123!');
            }
            $appUser->save();

            // 3. Ensure requester role is assigned
            $requesterRole = Role::firstOrCreate(['name' => 'requester'], ['label' => 'Requester']);
            if (! $appUser->roles->contains($requesterRole->id)) {
                $appUser->roles()->attach($requesterRole->id);
            }
        });

        // Notify employee on Telegram that their account is activated
        try {
            app(TelegramNotificationService::class)->sendMessage(
                $linkRequest->telegram_id,
                "🎉 *Welcome to CBVH IT Help Desk!*\n\n"
                ."Your Telegram account has been approved and linked to Employee Code *{$linkRequest->employee_code}*.\n\n"
                .'You can now submit tickets, track status, and chat with IT support directly from Telegram.',
                [
                    [
                        ['text' => '📱 Open IT Help Desk', 'web_app' => ['url' => rtrim(config('app.url'), '/').'/tma']],
                    ],
                ],
                null,
                'account_linked'
            );
        } catch (\Throwable $e) {
            // Log but don't disrupt response
        }

        return back()->with('status', "Approved! {$employee->full_name} ({$linkRequest->employee_code}) is now linked and active on Telegram.");
    }

    /**
     * Reject an employee Telegram account link request.
     */
    public function reject(Request $request, TelegramLinkRequest $linkRequest): RedirectResponse
    {
        abort_unless(Auth::user()->hasAnyRole(['helpdesk', 'hod', 'system_admin']), 403);

        if ($linkRequest->status !== 'pending') {
            return back()->withErrors(['error' => 'This request has already been processed.']);
        }

        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:255',
        ]);

        $linkRequest->update([
            'status' => 'rejected',
            'reviewed_by_id' => Auth::id(),
            'reviewed_at' => now(),
            'rejection_reason' => $validated['rejection_reason'],
        ]);

        return back()->with('status', 'Link request rejected.');
    }
}
