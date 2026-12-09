<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetComponent;
use App\Models\Ticket;
use App\Models\TicketApproval;
use App\Models\TicketAssetPart;
use App\Models\TicketAssignment;
use App\Models\TicketAttachment;
use App\Models\TicketAuditLog;
use App\Models\TicketCategory;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\BusinessHoursService;
use App\Services\TelegramNotificationService;
use App\Services\TicketApprovalService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class PortalTicketController extends Controller
{
    /**
     * Show ticket operational details and dual message stream.
     */
    public function show(Ticket $ticket): View
    {
        $ticket->load([
            'requester.employee.department',
            'branch',
            'category.parent',
            'technician',
            'helpdesk',
            'assignments.assignedBy',
            'assignments.technician',
            'auditLogs.actor',
            'approvals.approver',
            'assets.category',
            'assets.branch',
            'assets.assignedUser',
            'assets.tickets',
            'assetParts.component',
            'assetParts.recordedBy',
        ]);

        // Load all messages (Staff can see both requester-visible and internal notes)
        $messages = $ticket->messages()
            ->with(['sender.roles', 'attachments'])
            ->orderBy('created_at', 'asc')
            ->get();

        // Available technicians for reassignment
        $technicians = User::whereHas('roles', fn ($q) => $q->where('name', 'technician'))
            ->where('is_active', true)
            ->get();

        // 30-min acknowledgement SLA status
        $isOverdueAcknowledgement = false;
        if ($ticket->status === 'assigned' && ! $ticket->acknowledged_at && $ticket->assigned_at) {
            $isOverdueAcknowledgement = abs((int) now()->diffInMinutes($ticket->assigned_at)) > 30;
        }

        $approvalService = app(TicketApprovalService::class);
        $currentApproval = $ticket->currentApproval();
        $canApproveCurrent = $currentApproval ? $approvalService->canUserApprove(Auth::user(), $currentApproval) : false;

        $categoriesHierarchy = TicketCategory::where('is_active', true)
            ->whereNull('parent_id')
            ->with(['children' => function ($q) {
                $q->where('is_active', true)->orderBy('name');
            }])
            ->orderBy('name')
            ->get()
            ->map(function ($parent) {
                return [
                    'id' => $parent->id,
                    'name' => $parent->name,
                    'type' => $parent->type === 'service_request' ? 'service_request' : 'incident',
                    'it_division' => $parent->it_division ?? 'opr',
                    'children' => $parent->children->map(function ($c) use ($parent) {
                        return [
                            'id' => $c->id,
                            'name' => $c->name,
                            'type' => $c->type === 'service_request' ? 'service_request' : 'incident',
                            'it_division' => $c->it_division ?? $parent->it_division ?? 'opr',
                            'requires_approval' => (bool) $c->requires_approval,
                        ];
                    })->values()->all(),
                ];
            });

        $linkedAssetIds = $ticket->assets->pluck('id')->all();

        $availableAssets = Asset::with(['category', 'branch', 'assignedUser'])
            ->withCount([
                'tickets as prior_tickets_count' => fn ($q) => $q->where('tickets.id', '!=', $ticket->id),
                'tickets as recent_90d_count' => fn ($q) => $q->where('tickets.id', '!=', $ticket->id)
                    ->where('tickets.created_at', '>=', now()->subDays(90)),
            ])
            ->where('status', '!=', 'decommissioned')
            ->whereNotIn('id', $linkedAssetIds)
            ->orderBy('name')
            ->get(['id', 'asset_tag', 'name', 'category_id', 'branch_id', 'ownership_type', 'location_details', 'assigned_user_id', 'status']);

        $availableAssetsJson = $availableAssets->map(function ($a) use ($ticket) {
            return [
                'id' => $a->id,
                'asset_tag' => $a->asset_tag,
                'name' => $a->name,
                'ownership_type' => $a->ownership_type,
                'location_details' => $a->location_details ?? '',
                'status' => $a->status,
                'category_name' => $a->category?->name ?? 'Hardware',
                'category_icon' => $a->category?->icon ?? '🖥️',
                'branch_id' => $a->branch_id,
                'branch_name' => $a->branch?->name ?? 'HQ',
                'branch_code' => $a->branch?->code ?? 'HQ',
                'assigned_user_id' => $a->assigned_user_id,
                'owner_name' => $a->assignedUser?->name ?? '',
                'is_requester_asset' => $a->assigned_user_id && (int) $a->assigned_user_id === (int) $ticket->requester_id,
                'is_same_branch' => $a->branch_id && (int) $a->branch_id === (int) $ticket->branch_id,
                'prior_tickets_count' => (int) ($a->prior_tickets_count ?? 0),
                'recent_90d_count' => (int) ($a->recent_90d_count ?? 0),
            ];
        })->values();

        $spareComponents = AssetComponent::with('branch')
            ->where('status', 'in_stock')
            ->orderByRaw('CASE WHEN branch_id = ? THEN 0 ELSE 1 END', [$ticket->branch_id ?? 0])
            ->orderBy('component_type')
            ->orderBy('brand_model')
            ->get();

        return view('portal.ticket-detail', compact(
            'ticket',
            'messages',
            'technicians',
            'isOverdueAcknowledgement',
            'currentApproval',
            'canApproveCurrent',
            'categoriesHierarchy',
            'availableAssets',
            'availableAssetsJson',
            'spareComponents'
        ));
    }

    /**
     * Assign ticket to an individual technician.
     */
    public function assign(Request $request, Ticket $ticket, TelegramNotificationService $telegram): RedirectResponse
    {
        $validated = $request->validate([
            'technician_id' => 'required|exists:users,id',
            'priority' => 'nullable|in:low,medium,high,critical',
            'assignment_note' => 'nullable|string',
        ]);

        $user = Auth::user();

        if ($ticket->status === 'pending_approval') {
            return back()->withErrors(['error' => 'Cannot assign a ticket that is awaiting multi-stage approval.']);
        }

        if ($ticket->isClosed()) {
            return back()->withErrors(['error' => $ticket->workLockReason()]);
        }

        abort_if(! $user->hasAnyRole(['helpdesk', 'system_admin', 'hod']) && (int) $validated['technician_id'] !== (int) $user->id, 403, 'Technicians can only assign tickets to themselves.');

        $tech = User::findOrFail($validated['technician_id']);

        DB::transaction(function () use ($ticket, $user, $tech, $validated) {
            $oldTechId = $ticket->current_technician_id;

            $ticket->update([
                'current_technician_id' => $tech->id,
                'current_helpdesk_id' => $user->id,
                'status' => 'assigned',
                'assigned_at' => now(),
                'acknowledged_at' => null, // Reset acknowledgement on new assignment
                'priority' => $user->hasAnyRole(['helpdesk', 'system_admin', 'hod'])
                    ? ($validated['priority'] ?? $ticket->priority)
                    : $ticket->priority,
            ]);

            // Record assignment history
            TicketAssignment::create([
                'ticket_id' => $ticket->id,
                'assigned_by_id' => $user->id,
                'technician_id' => $tech->id,
                'assigned_at' => now(),
                'reassignment_reason' => $validated['assignment_note'] ?? null,
            ]);

            // Add system timeline event
            TicketMessage::create([
                'ticket_id' => $ticket->id,
                'sender_id' => $user->id,
                'visibility' => 'system_event',
                'message_type' => 'reassignment',
                'body' => "Ticket assigned to {$tech->name} by {$user->name}.",
            ]);

            // Audit Log
            TicketAuditLog::create([
                'ticket_id' => $ticket->id,
                'actor_id' => $user->id,
                'action' => 'ASSIGNED',
                'old_value' => $oldTechId ? (string) $oldTechId : null,
                'new_value' => (string) $tech->id,
                'metadata' => [
                    'technician_name' => $tech->name,
                    'note' => $validated['assignment_note'] ?? null,
                ],
                'created_at' => now(),
            ]);
        });

        // Trigger Telegram Bot alert to the assigned technician
        $telegram->sendAssignmentAlert($tech, $ticket);

        return back()->with('status', "Ticket assigned to {$tech->name}. 30-minute acknowledgement SLA timer started.");
    }

    /**
     * Quick action: Assign ticket directly to the logged-in staff member.
     */
    public function assignToMe(Ticket $ticket, TelegramNotificationService $telegram): RedirectResponse
    {
        $user = Auth::user();

        if ($ticket->status === 'pending_approval') {
            return back()->withErrors(['error' => 'Cannot self-assign a ticket that is awaiting multi-stage approval.']);
        }

        if ($ticket->isClosed()) {
            return back()->withErrors(['error' => $ticket->workLockReason()]);
        }

        DB::transaction(function () use ($ticket, $user) {
            $oldTechId = $ticket->current_technician_id;

            $ticket->update([
                'current_technician_id' => $user->id,
                'current_helpdesk_id' => $ticket->current_helpdesk_id ?? $user->id,
                'status' => 'assigned',
                'assigned_at' => now(),
                'acknowledged_at' => null,
            ]);

            TicketAssignment::create([
                'ticket_id' => $ticket->id,
                'assigned_by_id' => $user->id,
                'technician_id' => $user->id,
                'assigned_at' => now(),
                'reassignment_reason' => 'Self-assigned from ticket workspace',
            ]);

            TicketMessage::create([
                'ticket_id' => $ticket->id,
                'sender_id' => $user->id,
                'visibility' => 'system_event',
                'message_type' => 'reassignment',
                'body' => "Ticket assigned to {$user->name} (Self-assigned).",
            ]);

            TicketAuditLog::create([
                'ticket_id' => $ticket->id,
                'actor_id' => $user->id,
                'action' => 'ASSIGNED',
                'old_value' => $oldTechId ? (string) $oldTechId : null,
                'new_value' => (string) $user->id,
                'metadata' => [
                    'technician_name' => $user->name,
                    'note' => 'Self-assigned from ticket workspace',
                ],
                'created_at' => now(),
            ]);
        });

        return back()->with('status', 'Ticket successfully assigned to you.');
    }

    /**
     * Quick action: Update ticket priority.
     */
    public function updatePriority(Request $request, Ticket $ticket): RedirectResponse
    {
        abort_unless(Auth::user()->hasAnyRole(['helpdesk', 'system_admin', 'hod']), 403, 'Only Helpdesk, HOD, and Administrators can change ticket priority.');

        $validated = $request->validate([
            'priority' => 'required|in:low,medium,high,critical',
        ]);

        $oldPriority = $ticket->priority;
        $newPriority = $validated['priority'];

        if ($oldPriority !== $newPriority) {
            DB::transaction(function () use ($ticket, $oldPriority, $newPriority) {
                $ticket->update(['priority' => $newPriority]);

                TicketAuditLog::create([
                    'ticket_id' => $ticket->id,
                    'actor_id' => Auth::id(),
                    'action' => 'PRIORITY_CHANGED',
                    'old_value' => $oldPriority,
                    'new_value' => $newPriority,
                    'metadata' => ['priority' => $newPriority],
                    'created_at' => now(),
                ]);

                TicketMessage::create([
                    'ticket_id' => $ticket->id,
                    'sender_id' => Auth::id(),
                    'visibility' => 'system_event',
                    'message_type' => 'status_change',
                    'body' => 'Priority changed from '.strtoupper($oldPriority).' to '.strtoupper($newPriority).'.',
                ]);
            });
        }

        return back()->with('status', 'Ticket priority updated to '.strtoupper($newPriority).'.');
    }

    /**
     * Technician action: Accept & Start or Resume Work.
     */
    public function acceptAndStart(Ticket $ticket): RedirectResponse
    {
        $user = Auth::user();

        if ($ticket->status === 'pending_approval') {
            return back()->withErrors(['error' => 'Cannot accept or start work on a ticket that is awaiting multi-stage approval.']);
        }

        if (! in_array($ticket->status, ['assigned', 'reopened', 'blocked'], true)) {
            return back()->withErrors(['error' => $ticket->workLockReason() ?? 'This ticket cannot be accepted in its current status.']);
        }

        // Must be the assigned tech or an admin
        if ($ticket->current_technician_id !== $user->id && ! $user->hasRole(['system_admin', 'hod'])) {
            return back()->withErrors(['error' => 'Only the assigned technician can accept or resume this ticket.']);
        }

        $oldStatus = $ticket->status;

        DB::transaction(function () use ($ticket, $user, $oldStatus) {
            $now = now();

            $updateData = [
                'status' => 'in_progress',
                'acknowledged_at' => $ticket->acknowledged_at ?? $now,
            ];

            // If resuming from Blocked/Hold, accumulate paused working minutes
            if ($oldStatus === 'blocked' && $ticket->blocked_at) {
                $additionalPauseMinutes = app(BusinessHoursService::class)->getWorkingMinutesBetween($ticket->blocked_at, $now);
                $updateData['paused_minutes'] = ($ticket->paused_minutes ?? 0) + $additionalPauseMinutes;
                $updateData['blocked_at'] = null;
                $updateData['hold_requested_at'] = null;
                $updateData['hold_requested_reason'] = null;
                $updateData['hold_requested_category'] = null;
            }

            $ticket->update($updateData);

            // Stamp acknowledgement on latest assignment record
            $latestAssignment = $ticket->assignments()->latest('id')->first();
            if ($latestAssignment && ! $latestAssignment->acknowledged_at) {
                $latestAssignment->update(['acknowledged_at' => $now]);
            }

            if ($oldStatus === 'reopened') {
                $messageBody = "{$user->name} resumed work on this reopened ticket.";
            } elseif ($oldStatus === 'blocked') {
                $messageBody = "{$user->name} resumed work. SLA countdown active again.";
            } else {
                $messageBody = "{$user->name} accepted the ticket and started investigation.";
            }

            TicketMessage::create([
                'ticket_id' => $ticket->id,
                'sender_id' => $user->id,
                'visibility' => 'system_event',
                'message_type' => 'status_change',
                'body' => $messageBody,
            ]);

            TicketAuditLog::create([
                'ticket_id' => $ticket->id,
                'actor_id' => $user->id,
                'action' => $oldStatus === 'reopened' ? 'RESUMED' : ($oldStatus === 'blocked' ? 'UNBLOCKED' : 'ACKNOWLEDGED'),
                'old_value' => $oldStatus,
                'new_value' => 'in_progress',
                'metadata' => [
                    'acknowledged_at' => $now->toIso8601String(),
                    'previous_status' => $oldStatus,
                ],
                'created_at' => now(),
            ]);
        });

        if ($oldStatus === 'reopened') {
            $statusMsg = 'Work resumed on reopened ticket. Status is now In Progress.';
        } elseif ($oldStatus === 'blocked') {
            $statusMsg = 'Ticket resumed from hold. SLA clock unpaused and active.';
        } else {
            $statusMsg = 'Ticket accepted. Status is now In Progress.';
        }

        return back()->with('status', $statusMsg);
    }

    /**
     * Ask employee for clarification.
     */
    public function requestClarification(Request $request, Ticket $ticket, TelegramNotificationService $telegram): RedirectResponse
    {
        $validated = $request->validate([
            'question' => 'required|string|min:5',
        ]);

        if ($ticket->isLockedForWork()) {
            return back()->withErrors(['error' => $ticket->workLockReason()]);
        }

        $user = Auth::user();

        DB::transaction(function () use ($ticket, $user, $validated) {
            $ticket->update(['status' => 'clarifying']);

            TicketMessage::create([
                'ticket_id' => $ticket->id,
                'sender_id' => $user->id,
                'visibility' => 'requester_visible',
                'message_type' => 'text',
                'body' => '❓ CLARIFICATION REQUESTED: '.$validated['question'],
            ]);

            TicketAuditLog::create([
                'ticket_id' => $ticket->id,
                'actor_id' => $user->id,
                'action' => 'CLARIFICATION_REQUESTED',
                'old_value' => $ticket->getOriginal('status'),
                'new_value' => 'clarifying',
                'metadata' => ['question' => $validated['question']],
                'created_at' => now(),
            ]);
        });

        // Trigger Telegram alert to requester only if they are NOT active in chat right now
        $isRequesterActive = Cache::has("ticket_presence_{$ticket->id}_{$ticket->requester_id}");
        if (! $isRequesterActive && $ticket->requester) {
            $telegram->sendClarificationAlert($ticket->requester, $ticket, $validated['question']);
        }

        return back()->with('status', 'Clarification requested from employee.');
    }

    /**
     * Technician action: Mark as Done.
     */
    public function markDone(Ticket $ticket, BusinessHoursService $businessHours, TelegramNotificationService $telegram): RedirectResponse
    {
        $user = Auth::user();

        if ($ticket->status === 'pending_approval') {
            return back()->withErrors(['error' => 'Cannot resolve a ticket that is awaiting multi-stage approval.']);
        }

        if (! in_array($ticket->status, ['in_progress', 'blocked', 'reopened'], true)) {
            return back()->withErrors(['error' => 'Ticket cannot be marked done in its current status.']);
        }

        if ($ticket->current_technician_id !== $user->id && ! $user->hasRole(['system_admin', 'hod'])) {
            return back()->withErrors(['error' => 'Only the assigned technician or an administrator can mark this ticket as resolved.']);
        }

        DB::transaction(function () use ($ticket, $user, $businessHours) {
            $now = now();
            // Calculate 3 business days auto-close deadline (skipping Sundays and custom holidays)
            $deadline = $businessHours->calculateAutoCloseDeadline($now, 3);

            $updateData = [
                'status' => 'pending_confirmation',
                'resolved_at' => $now,
                'auto_close_deadline' => $deadline,
                'hold_requested_at' => null,
                'hold_requested_reason' => null,
                'hold_requested_category' => null,
            ];

            if ($ticket->status === 'blocked' && $ticket->blocked_at) {
                $additionalPauseMinutes = app(BusinessHoursService::class)->getWorkingMinutesBetween($ticket->blocked_at, $now);
                $updateData['paused_minutes'] = ($ticket->paused_minutes ?? 0) + $additionalPauseMinutes;
                $updateData['blocked_at'] = null;
            }

            $ticket->update($updateData);

            TicketMessage::create([
                'ticket_id' => $ticket->id,
                'sender_id' => $user->id,
                'visibility' => 'system_event',
                'message_type' => 'status_change',
                'body' => "{$user->name} marked the issue as resolved. Awaiting employee confirmation.",
            ]);

            TicketAuditLog::create([
                'ticket_id' => $ticket->id,
                'actor_id' => $user->id,
                'action' => 'RESOLVED_PENDING_CONFIRMATION',
                'old_value' => 'in_progress',
                'new_value' => 'pending_confirmation',
                'metadata' => [
                    'resolved_at' => $now->toIso8601String(),
                    'auto_close_deadline' => $deadline->toIso8601String(),
                ],
                'created_at' => now(),
            ]);
        });

        // Trigger Telegram alert to requester with confirmation button
        if ($ticket->requester) {
            $telegram->sendResolutionAlert($ticket->requester, $ticket);
        }

        return back()->with('status', 'Ticket marked as Done. Sent confirmation request to employee.');
    }

    /**
     * Technician action: Request or execute Hold / Blocked.
     */
    public function markBlocked(Request $request, Ticket $ticket, TelegramNotificationService $telegram): RedirectResponse
    {
        $validated = $request->validate([
            'hold_category' => 'nullable|string|max:100',
            'blocked_reason' => 'required|string|min:5|max:1000',
        ]);

        if ($ticket->isLockedForWork()) {
            return back()->withErrors(['error' => $ticket->workLockReason()]);
        }

        $user = Auth::user();
        $isItManagement = $user->hasRole(['system_admin', 'hod']);

        $category = ! empty($validated['hold_category']) ? trim($validated['hold_category']) : 'Waiting for Vendor / Hardware Delivery';
        $reason = trim($validated['blocked_reason']);

        if ($isItManagement) {
            // IT HOD / Admin can directly place ticket on hold
            DB::transaction(function () use ($ticket, $user, $category, $reason) {
                $ticket->update([
                    'status' => 'blocked',
                    'blocked_reason' => "[{$category}] {$reason}",
                    'blocked_at' => now(),
                    'hold_requested_at' => null,
                    'hold_requested_reason' => null,
                    'hold_requested_category' => null,
                ]);

                TicketMessage::create([
                    'ticket_id' => $ticket->id,
                    'sender_id' => $user->id,
                    'visibility' => 'system_event',
                    'message_type' => 'status_change',
                    'body' => "⏸️ Ticket placed on HOLD by {$user->name} [{$category}]: {$reason}. SLA countdown paused.",
                ]);

                TicketAuditLog::create([
                    'ticket_id' => $ticket->id,
                    'actor_id' => $user->id,
                    'action' => 'BLOCKED',
                    'old_value' => $ticket->getOriginal('status'),
                    'new_value' => 'blocked',
                    'metadata' => [
                        'category' => $category,
                        'reason' => $reason,
                        'placed_by' => $user->name,
                    ],
                    'created_at' => now(),
                ]);
            });

            return back()->with('status', 'Ticket placed on hold. SLA countdown paused.');
        }

        // Regular Technician: Submits hold request. SLA countdown continues until IT HOD approves!
        DB::transaction(function () use ($ticket, $user, $category, $reason) {
            $ticket->update([
                'hold_requested_category' => $category,
                'hold_requested_reason' => $reason,
                'hold_requested_at' => now(),
                'hold_requested_by_id' => $user->id,
            ]);

            TicketMessage::create([
                'ticket_id' => $ticket->id,
                'sender_id' => $user->id,
                'visibility' => 'system_event',
                'message_type' => 'status_change',
                'body' => "⏳ Hold requested by {$user->name} [{$category}]: {$reason}. Awaiting IT HOD approval. SLA timer remains active.",
            ]);

            TicketAuditLog::create([
                'ticket_id' => $ticket->id,
                'actor_id' => $user->id,
                'action' => 'HOLD_REQUESTED',
                'old_value' => $ticket->status,
                'new_value' => $ticket->status,
                'metadata' => [
                    'category' => $category,
                    'reason' => $reason,
                    'requested_by' => $user->name,
                ],
                'created_at' => now(),
            ]);
        });

        // Send instant notification to IT HOD / Admin approvers
        try {
            $telegram->sendHoldRequestAlertToItHod($ticket, $category, $reason, $user->name);
        } catch (\Throwable $e) {
            // Ignore notification failure to prevent blocking UX
        }

        return back()->with('status', 'Hold request submitted. Ticket remains in progress and SLA clock active until IT HOD approves.');
    }

    /**
     * IT HOD action: Approve Hold Request. Pauses SLA clock.
     */
    public function approveHold(Request $request, Ticket $ticket): RedirectResponse
    {
        $user = Auth::user();
        if (! $user->hasRole(['system_admin', 'hod'])) {
            return back()->withErrors(['error' => 'Only IT HOD or System Admin can approve a ticket hold.']);
        }

        if (! $ticket->isHoldPending()) {
            return back()->withErrors(['error' => 'This ticket does not have a pending hold request.']);
        }

        $now = now();
        $category = $ticket->hold_requested_category ?: 'Vendor / Procurement';
        $reason = $ticket->hold_requested_reason ?: 'Approved by IT HOD';

        DB::transaction(function () use ($ticket, $user, $now, $category, $reason) {
            $ticket->update([
                'status' => 'blocked',
                'blocked_reason' => "[{$category}] {$reason}",
                'blocked_at' => $now,
                'hold_requested_at' => null,
            ]);

            TicketMessage::create([
                'ticket_id' => $ticket->id,
                'sender_id' => $user->id,
                'visibility' => 'system_event',
                'message_type' => 'status_change',
                'body' => "⏸️ IT HOD {$user->name} APPROVED Hold Request [{$category}]: {$reason}. SLA countdown is now paused.",
            ]);

            TicketAuditLog::create([
                'ticket_id' => $ticket->id,
                'actor_id' => $user->id,
                'action' => 'HOLD_APPROVED',
                'old_value' => 'in_progress',
                'new_value' => 'blocked',
                'metadata' => [
                    'category' => $category,
                    'reason' => $reason,
                    'approved_by' => $user->name,
                ],
                'created_at' => $now,
            ]);
        });

        return back()->with('status', 'Hold request approved. Ticket is now on hold and SLA clock is paused.');
    }

    /**
     * IT HOD action: Reject Hold Request. Work continues.
     */
    public function rejectHold(Request $request, Ticket $ticket): RedirectResponse
    {
        $user = Auth::user();
        if (! $user->hasRole(['system_admin', 'hod'])) {
            return back()->withErrors(['error' => 'Only IT HOD or System Admin can reject a ticket hold.']);
        }

        $validated = $request->validate([
            'rejection_reason' => 'required|string|min:3',
        ]);

        $now = now();
        $reason = $validated['rejection_reason'];

        DB::transaction(function () use ($ticket, $user, $now, $reason) {
            $ticket->update([
                'hold_requested_at' => null,
                'hold_requested_reason' => null,
                'hold_requested_category' => null,
            ]);

            TicketMessage::create([
                'ticket_id' => $ticket->id,
                'sender_id' => $user->id,
                'visibility' => 'system_event',
                'message_type' => 'status_change',
                'body' => "❌ IT HOD {$user->name} REJECTED Hold Request: {$reason}. Work continues and SLA timer remains active.",
            ]);

            TicketAuditLog::create([
                'ticket_id' => $ticket->id,
                'actor_id' => $user->id,
                'action' => 'HOLD_REJECTED',
                'old_value' => 'in_progress',
                'new_value' => 'in_progress',
                'metadata' => [
                    'rejection_reason' => $reason,
                    'rejected_by' => $user->name,
                ],
                'created_at' => $now,
            ]);
        });

        return back()->with('status', 'Hold request rejected. Ticket remains active.');
    }

    /**
     * Add public reply or confidential internal note.
     */
    public function addMessage(Request $request, Ticket $ticket, TelegramNotificationService $telegram): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'body' => 'required_without:attachments|nullable|string',
            'visibility' => 'required|in:requester_visible,internal_staff_only',
            'attachments.*' => 'nullable|file|max:25600|mimes:jpeg,jpg,png,webp,gif,bmp,heic,heif,pdf,doc,docx,xls,xlsx,txt,zip,webm,weba,ogg,oga,mp4,m4a,mp3,wav,aac',
        ]);

        $user = Auth::user();
        $hasFiles = $request->hasFile('attachments');
        $bodyText = $validated['body'] ?? null;

        DB::transaction(function () use ($ticket, $user, $validated, $request, $hasFiles, $bodyText) {
            $msg = TicketMessage::create([
                'ticket_id' => $ticket->id,
                'sender_id' => $user->id,
                'visibility' => $validated['visibility'],
                'message_type' => $hasFiles && empty($bodyText) ? 'attachment' : 'text',
                'body' => $bodyText,
            ]);

            if ($request->hasFile('attachments')) {
                foreach ($request->file('attachments') as $file) {
                    $yearMonth = date('Y/m');
                    $storedName = (string) Str::uuid().'.'.$file->getClientOriginalExtension();
                    $storagePath = $file->storeAs("attachments/{$yearMonth}", $storedName, 'attachments');

                    TicketAttachment::create([
                        'ticket_id' => $ticket->id,
                        'message_id' => $msg->id,
                        'uploaded_by_id' => $user->id,
                        'original_filename' => $file->getClientOriginalName(),
                        'storage_path' => $storagePath,
                        'mime_type' => TicketAttachment::resolveMimeType($file),
                        'file_size_bytes' => $file->getSize(),
                    ]);
                }
            }

            // Audit internal note creation
            if ($validated['visibility'] === 'internal_staff_only') {
                TicketAuditLog::create([
                    'ticket_id' => $ticket->id,
                    'actor_id' => $user->id,
                    'action' => 'INTERNAL_NOTE_ADDED',
                    'old_value' => null,
                    'new_value' => null,
                    'metadata' => ['message_id' => $msg->id],
                    'created_at' => now(),
                ]);
            }
        });

        // Trigger Telegram alert to requester only if public and requester is NOT active in chat right now
        $isRequesterActive = Cache::has("ticket_presence_{$ticket->id}_{$ticket->requester_id}");
        if (! $isRequesterActive && $validated['visibility'] === 'requester_visible' && $ticket->requester?->telegram_id) {
            $hasAudio = $request->hasFile('attachments') && collect($request->file('attachments'))->contains(
                fn ($f) => str_starts_with((string) $f->getMimeType(), 'audio/')
            );
            $alertBody = ! empty($bodyText) ? $bodyText : ($hasAudio ? '🎤 Sent a voice message' : '📎 Sent an attachment');
            $telegram->sendStaffReplyAlert($ticket->requester, $ticket, $alertBody, $user->name);
        }

        $msgType = $validated['visibility'] === 'internal_staff_only' ? 'Internal note added.' : 'Reply sent to requester.';

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'status' => 'success',
                'message' => $msgType,
            ]);
        }

        return redirect()->to(route('portal.tickets.show', $ticket->id).'#chatPanel')->with('status', $msgType);
    }

    /**
     * Download or stream authorized attachment.
     */
    public function downloadAttachment(Ticket $ticket, TicketAttachment $attachment, Request $request): Response
    {
        $disk = Storage::disk('attachments');
        if (! $disk->exists($attachment->storage_path)) {
            abort(404, 'File not found on storage disk.');
        }

        if ($attachment->isAudio()) {
            $fullPath = $disk->path($attachment->storage_path);
            $streamMime = str_starts_with(strtolower((string) $attachment->mime_type), 'audio/')
                ? $attachment->mime_type
                : 'audio/webm';
            if (is_file($fullPath)) {
                return response()->file($fullPath, [
                    'Content-Type' => $streamMime,
                    'Content-Disposition' => 'inline; filename="'.$attachment->original_filename.'"',
                    'Accept-Ranges' => 'bytes',
                ]);
            }

            return $disk->response(
                $attachment->storage_path,
                $attachment->original_filename,
                ['Content-Type' => $streamMime]
            );
        }

        if ($request->has('preview') || str_starts_with($attachment->mime_type, 'image/')) {
            return $disk->response(
                $attachment->storage_path,
                $attachment->original_filename,
                ['Content-Type' => $attachment->mime_type]
            );
        }

        return $disk->download(
            $attachment->storage_path,
            $attachment->original_filename
        );
    }

    /**
     * Approve a pending approval step via Web Portal.
     */
    public function approveStep(Request $request, Ticket $ticket, TicketApproval $approval, TicketApprovalService $approvalService): RedirectResponse
    {
        $validated = $request->validate([
            'comments' => 'required|string|min:3|max:500',
        ]);
        $success = $approvalService->approve($approval, Auth::user(), $validated['comments']);

        if (! $success) {
            return back()->withErrors(['error' => 'Unauthorized or invalid approval step.']);
        }

        return back()->with('status', "{$approval->step_name} approved successfully!");
    }

    /**
     * Reject a pending approval step via Web Portal.
     */
    public function rejectStep(Request $request, Ticket $ticket, TicketApproval $approval, TicketApprovalService $approvalService): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);
        $success = $approvalService->reject($approval, Auth::user(), $validated['reason']);

        if (! $success) {
            return back()->withErrors(['error' => 'Unauthorized or invalid approval step.']);
        }

        return back()->with('status', "{$approval->step_name} rejected.");
    }

    /**
     * Escalate a pending approval step via Web Portal.
     */
    public function escalateStep(Request $request, Ticket $ticket, TicketApproval $approval, TicketApprovalService $approvalService): RedirectResponse
    {
        $validated = $request->validate([
            'comments' => 'required|string|min:3|max:500',
            'target_user_id' => 'nullable|integer',
        ]);

        $targetUserId = ! empty($validated['target_user_id']) ? (int) $validated['target_user_id'] : null;
        $success = $approvalService->escalate($approval, Auth::user(), $validated['comments'], $targetUserId);

        if (! $success) {
            return back()->withErrors(['error' => 'Unauthorized or invalid approval step for escalation.']);
        }

        return back()->with('status', "{$approval->step_name} escalated to supervisor successfully!");
    }

    /**
     * Forward / Delegate a pending approval step via Web Portal.
     */
    public function forwardStep(Request $request, Ticket $ticket, TicketApproval $approval, TicketApprovalService $approvalService): RedirectResponse
    {
        $validated = $request->validate([
            'target_user_id' => 'required|exists:users,id',
            'comments' => 'required|string|min:3|max:500',
        ]);

        $targetUser = User::findOrFail($validated['target_user_id']);
        $success = $approvalService->forward($approval, Auth::user(), $targetUser, $validated['comments']);

        if (! $success) {
            return back()->withErrors(['error' => 'Unauthorized or invalid approval step for forwarding.']);
        }

        return back()->with('status', "{$approval->step_name} forwarded to {$targetUser->name} successfully!");
    }

    /**
     * Reclassify ticket type (Incident <-> Service Request) and/or category.
     */
    public function reclassify(Request $request, Ticket $ticket, TicketApprovalService $approvalService): RedirectResponse
    {
        abort_unless(Auth::user()->hasAnyRole(['helpdesk', 'system_admin', 'hod']), 403, 'Only Helpdesk, HOD, and Administrators can reclassify tickets.');

        $validated = $request->validate([
            'ticket_type' => 'required|in:incident,service_request',
            'category_id' => 'required|exists:ticket_categories,id',
            'priority' => 'nullable|in:low,medium,high,critical',
            'reason' => 'nullable|string|max:500',
        ]);

        $user = Auth::user();
        $oldType = $ticket->ticket_type;
        $newType = $validated['ticket_type'];
        $oldCategoryId = (int) $ticket->category_id;
        $newCategoryId = (int) $validated['category_id'];
        $newCategory = TicketCategory::with('parent')->findOrFail($newCategoryId);
        $oldCategoryName = $ticket->category?->name ?? 'None';
        $oldPriority = $ticket->priority;
        $newPriority = $validated['priority'] ?? $oldPriority;
        $reason = trim($validated['reason'] ?? '');

        if ($ticket->isClosed()) {
            return back()->withErrors(['error' => 'Closed or rejected tickets cannot be reclassified.']);
        }

        if ($oldType === 'service_request' && $newType === 'incident' && $newCategory->requires_approval) {
            return back()->withErrors(['error' => 'Cannot reclassify to Incident while the selected category still requires approval.']);
        }

        $typeChanged = ($oldType !== $newType);
        $categoryChanged = ($oldCategoryId !== $newCategoryId);
        $priorityChanged = ($oldPriority !== $newPriority);

        if (! $typeChanged && ! $categoryChanged && ! $priorityChanged) {
            return back()->with('info', 'No changes made to ticket type, category, or priority.');
        }

        DB::transaction(function () use ($ticket, $user, $oldType, $newType, $newCategoryId, $newCategory, $oldCategoryName, $oldPriority, $newPriority, $typeChanged, $categoryChanged, $priorityChanged, $reason, $approvalService) {
            $ticket->ticket_type = $newType;
            $ticket->category_id = $newCategoryId;
            $ticket->it_division = $newCategory->it_division ?? 'opr';
            $ticket->priority = $newPriority;

            if ($typeChanged && $newType === 'service_request') {
                // Switching Incident -> Service Request
                // 1. Clear any old/dormant approvals
                $ticket->approvals()->delete();

                // 2. Set status to pending_approval and initiate approval chain
                $ticket->status = 'pending_approval';
                $ticket->save();

                $approvalService->createApprovalChain($ticket);
            } elseif ($typeChanged && $newType === 'incident') {
                // Switching Service Request -> Incident
                // 1. Cancel pending approvals
                $approvalStartRaw = $ticket->approvals()->min('created_at');
                $ticket->approvals()->where('status', 'pending')->update([
                    'status' => 'cancelled',
                    'comments' => 'Cancelled automatically due to ticket reclassification to Incident.',
                    'actioned_at' => now(),
                ]);

                // 2. Return to submitted (ready for assignment) or assigned if already has technician
                if ($ticket->status === 'pending_approval') {
                    $businessService = app(BusinessHoursService::class);
                    $approvalStart = $approvalStartRaw ? Carbon::parse($approvalStartRaw) : $ticket->created_at;
                    $approvalWaitMinutes = $businessService->getWorkingMinutesBetween($approvalStart, now());
                    $ticket->paused_minutes = (int) ($ticket->paused_minutes ?? 0) + $approvalWaitMinutes;
                    $ticket->status = $ticket->current_technician_id ? 'assigned' : 'submitted';
                }
                $ticket->save();
            } else {
                // Same type, but category or priority updated: only start an approval chain if none exists yet
                if ($newType === 'service_request' && $newCategory->requires_approval && $ticket->approvals()->doesntExist() && ! $ticket->isClosed()) {
                    $ticket->status = 'pending_approval';
                    $ticket->save();
                    $approvalService->createApprovalChain($ticket);
                } else {
                    $ticket->save();
                }
            }

            // Audit log
            TicketAuditLog::create([
                'ticket_id' => $ticket->id,
                'actor_id' => $user->id,
                'action' => 'TICKET_RECLASSIFIED',
                'old_value' => "Type: {$oldType}, Cat: {$oldCategoryName}, Pri: {$oldPriority}",
                'new_value' => "Type: {$newType}, Cat: {$newCategory->name}, Pri: {$newPriority}",
                'metadata' => [
                    'old_type' => $oldType,
                    'new_type' => $newType,
                    'old_category' => $oldCategoryName,
                    'new_category' => $newCategory->name,
                    'old_priority' => $oldPriority,
                    'new_priority' => $newPriority,
                    'reason' => $reason,
                ],
            ]);

            // System message on ticket conversation
            $systemMsg = "🔄 **Ticket Classification Updated by {$user->name}**\n";
            if ($typeChanged) {
                $fromLabel = $oldType === 'incident' ? 'Incident' : 'Service Request';
                $toLabel = $newType === 'incident' ? 'Incident' : 'Service Request';
                $systemMsg .= "• Type changed from **{$fromLabel}** to **{$toLabel}**\n";
            }
            if ($categoryChanged) {
                $systemMsg .= "• Category updated to **{$newCategory->name}**\n";
            }
            if ($priorityChanged) {
                $systemMsg .= '• Priority updated from **'.strtoupper($oldPriority).'** to **'.strtoupper($newPriority)."**\n";
            }
            if (! empty($reason)) {
                $systemMsg .= "• Reason: {$reason}\n";
            }
            if ($typeChanged && $newType === 'service_request') {
                $systemMsg .= '⏳ Request now routed to Department HOD / IT Manager for sign-off before fulfillment.';
            } elseif ($typeChanged && $newType === 'incident') {
                $systemMsg .= '✅ Approvals bypassed. Ticket ready for technical triage and assignment.';
            }

            TicketMessage::create([
                'ticket_id' => $ticket->id,
                'sender_id' => $user->id,
                'visibility' => 'requester_visible',
                'message_type' => 'status_change',
                'body' => $systemMsg,
            ]);
        });

        $changes = [];
        if ($typeChanged) {
            $changes[] = 'type converted to '.($newType === 'incident' ? 'Incident' : 'Service Request');
        }
        if ($categoryChanged) {
            $changes[] = "category set to '{$newCategory->name}'";
        }
        if ($priorityChanged) {
            $changes[] = 'priority set to '.strtoupper($newPriority);
        }

        $successMsg = 'Ticket successfully updated ('.implode(', ', $changes).')!';

        return back()->with('status', $successMsg);
    }

    /**
     * Polling endpoint for real-time ticket conversation and presence updates.
     */
    public function poll(Ticket $ticket): JsonResponse
    {
        $isRequesterActive = Cache::has("ticket_presence_{$ticket->id}_{$ticket->requester_id}");

        $messages = $ticket->messages()
            ->with(['sender.roles', 'attachments'])
            ->orderBy('created_at', 'asc')
            ->get()
            ->map(fn ($m) => [
                'id' => $m->id,
                'sender_name' => $m->sender->name,
                'is_staff' => $m->sender->isStaff(),
                'visibility' => $m->visibility,
                'body' => $m->body,
                'created_at_human' => $m->created_at->diffForHumans(),
                'created_at_full' => $m->created_at->format('M d, H:i'),
                'attachments' => $m->attachments->map(fn ($a) => [
                    'id' => $a->id,
                    'original_filename' => $a->original_filename,
                    'file_size' => $a->formatted_size,
                    'is_image' => str_starts_with($a->mime_type, 'image/'),
                    'download_url' => route('portal.attachments.download', ['ticket' => $ticket->id, 'attachment' => $a->id]),
                    'preview_url' => route('portal.attachments.download', ['ticket' => $ticket->id, 'attachment' => $a->id, 'preview' => 1]),
                ]),
            ]);

        return response()->json([
            'status' => $ticket->status,
            'is_requester_active' => $isRequesterActive,
            'messages_count' => $messages->count(),
            'messages' => $messages,
        ]);
    }

    /**
     * Attach an asset to this ticket.
     */
    public function attachAsset(Request $request, Ticket $ticket): RedirectResponse
    {
        $validated = $request->validate([
            'asset_id' => 'required|exists:assets,id',
            'notes' => 'nullable|string|max:255',
        ]);

        $asset = Asset::findOrFail($validated['asset_id']);

        $ticket->assets()->syncWithoutDetaching([
            $asset->id => [
                'attached_by_user_id' => Auth::id(),
                'notes' => $validated['notes'] ?? null,
            ],
        ]);

        TicketAuditLog::create([
            'ticket_id' => $ticket->id,
            'actor_id' => Auth::id(),
            'action' => 'ASSET_ATTACHED',
            'old_value' => null,
            'new_value' => $asset->asset_tag,
            'metadata' => [
                'asset_tag' => $asset->asset_tag,
                'asset_name' => $asset->name,
            ],
        ]);

        return back()->with('status', "Equipment '{$asset->asset_tag} ({$asset->name})' attached to ticket.");
    }

    /**
     * Detach an asset from this ticket.
     */
    public function detachAsset(Ticket $ticket, Asset $asset): RedirectResponse
    {
        $ticket->assets()->detach($asset->id);

        TicketAuditLog::create([
            'ticket_id' => $ticket->id,
            'actor_id' => Auth::id(),
            'action' => 'ASSET_DETACHED',
            'old_value' => $asset->asset_tag,
            'new_value' => null,
            'metadata' => [
                'asset_tag' => $asset->asset_tag,
                'asset_name' => $asset->name,
            ],
        ]);

        return back()->with('status', "Equipment '{$asset->asset_tag}' detached from ticket.");
    }

    /**
     * Record a hardware part replacement / service action on the ticket.
     */
    public function recordAssetPart(Request $request, Ticket $ticket): RedirectResponse
    {
        $validated = $request->validate([
            'asset_id' => 'required|exists:assets,id',
            'action' => 'required|in:replaced,installed,removed,serviced',
            'description' => 'nullable|string|max:255',
            'component_id' => 'nullable|exists:asset_components,id',
        ]);

        $asset = Asset::findOrFail($validated['asset_id']);
        $rawDescription = trim($validated['description'] ?? '');

        $result = DB::transaction(function () use ($ticket, $asset, $validated, $rawDescription) {
            $component = null;
            if (! empty($validated['component_id'])) {
                $component = AssetComponent::whereKey($validated['component_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($component->status !== 'in_stock') {
                    return ['error' => "Selected spare component '{$component->brand_model}' is no longer in stock (currently {$component->status})."];
                }
            }

            $description = $rawDescription;
            if ($description === '' && $component) {
                $specs = $component->capacity_or_specs ? " ({$component->capacity_or_specs})" : '';
                $actionLabel = ucfirst($validated['action']);
                $description = "{$actionLabel} {$component->brand_model}{$specs} from IT Spare Stock";
            }

            if ($description === '') {
                return ['error' => 'Please enter a part description or select a component from IT Spare Stock.'];
            }

            if ($component && in_array($validated['action'], ['replaced', 'installed'])) {
                $component->update([
                    'asset_id' => $asset->id,
                    'branch_id' => $asset->branch_id,
                    'status' => 'installed',
                    'installed_at' => now(),
                ]);
            }

            TicketAssetPart::create([
                'ticket_id' => $ticket->id,
                'asset_id' => $asset->id,
                'component_id' => $component?->id,
                'action' => $validated['action'],
                'description' => $description,
                'recorded_by_user_id' => Auth::id(),
            ]);

            TicketAuditLog::create([
                'ticket_id' => $ticket->id,
                'actor_id' => Auth::id(),
                'action' => 'ASSET_PART_LOGGED',
                'old_value' => $asset->asset_tag,
                'new_value' => strtoupper($validated['action']),
                'metadata' => [
                    'asset_tag' => $asset->asset_tag,
                    'action' => $validated['action'],
                    'description' => $description,
                    'component_id' => $component?->id,
                ],
                'created_at' => now(),
            ]);

            return [
                'status' => $component
                    ? "Installed '{$component->brand_model}' from IT stock and logged to {$asset->asset_tag} maintenance history."
                    : 'Component service action recorded in asset maintenance history.',
            ];
        });

        if (isset($result['error'])) {
            return back()->withErrors(['error' => $result['error']]);
        }

        return back()->with('status', $result['status']);
    }
}
