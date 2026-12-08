<?php

namespace App\Models;

use App\Services\BusinessHoursService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Ticket extends Model
{
    use HasFactory;

    protected $fillable = [
        'ticket_code',
        'ticket_type',
        'requester_id',
        'branch_id',
        'category_id',
        'it_division',
        'current_helpdesk_id',
        'current_technician_id',
        'status',
        'priority',
        'subject',
        'description',
        'assigned_at',
        'acknowledged_at',
        'resolved_at',
        'closed_at',
        'auto_close_deadline',
        'blocked_reason',
        'blocked_at',
        'paused_minutes',
        'hold_requested_category',
        'hold_requested_reason',
        'hold_requested_at',
        'hold_requested_by_id',
        'cancellation_reason',
    ];

    protected $casts = [
        'assigned_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'resolved_at' => 'datetime',
        'closed_at' => 'datetime',
        'auto_close_deadline' => 'datetime',
        'blocked_at' => 'datetime',
        'hold_requested_at' => 'datetime',
        'paused_minutes' => 'integer',
    ];

    public static function generateTicketCode(): string
    {
        $prefix = 'IT-'.date('Ym').'-';
        $latest = self::where('ticket_code', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('ticket_code');

        if (! $latest) {
            return $prefix.'0001';
        }

        $number = (int) substr($latest, strlen($prefix)) + 1;

        return $prefix.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }

    // Relationships
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TicketCategory::class, 'category_id');
    }

    public function helpdesk(): BelongsTo
    {
        return $this->belongsTo(User::class, 'current_helpdesk_id');
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'current_technician_id');
    }

    public function holdRequestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hold_requested_by_id');
    }

    public function isHoldPending(): bool
    {
        return ! empty($this->hold_requested_at) && $this->status !== 'blocked';
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(TicketAssignment::class)->orderByDesc('id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class)->orderBy('created_at');
    }

    public function latestRequesterMessage(): HasOne
    {
        return $this->hasOne(TicketMessage::class)
            ->whereIn('visibility', ['requester_visible', 'system_event'])
            ->latestOfMany();
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(TicketAttachment::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(TicketAuditLog::class)->orderByDesc('id');
    }

    public function notificationLogs(): HasMany
    {
        return $this->hasMany(NotificationLog::class)->orderByDesc('id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(TicketApproval::class)->orderBy('step_number');
    }

    public function currentApproval(): ?TicketApproval
    {
        return $this->approvals()->where('status', 'pending')->first();
    }

    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class, 'ticket_assets')
            ->withPivot(['attached_by_user_id', 'notes'])
            ->withTimestamps();
    }

    public function assetParts(): HasMany
    {
        return $this->hasMany(TicketAssetPart::class, 'ticket_id')->orderByDesc('created_at');
    }

    // Lifecycle Status Helpers
    public function isServiceRequest(): bool
    {
        return $this->ticket_type === 'service_request';
    }

    public function isIncident(): bool
    {
        return $this->ticket_type === 'incident';
    }

    public function isPendingApproval(): bool
    {
        return $this->status === 'pending_approval';
    }

    public function isRejected(): bool
    {
        return $this->status === 'rejected';
    }

    public function isSubmitted(): bool
    {
        return $this->status === 'submitted';
    }

    public function isClarifying(): bool
    {
        return $this->status === 'clarifying';
    }

    public function isAssigned(): bool
    {
        return $this->status === 'assigned';
    }

    public function isInProgress(): bool
    {
        return $this->status === 'in_progress';
    }

    public function isBlocked(): bool
    {
        return $this->status === 'blocked';
    }

    public function isPendingConfirmation(): bool
    {
        return $this->status === 'pending_confirmation';
    }

    public function isResolved(): bool
    {
        return in_array($this->status, ['resolved_confirmed', 'resolved_auto_closed']);
    }

    public function isClosed(): bool
    {
        return in_array($this->status, ['resolved_confirmed', 'resolved_auto_closed', 'cancelled', 'rejected']);
    }

    public function isReopened(): bool
    {
        return $this->status === 'reopened';
    }

    /**
     * Whether IT work actions (assign, accept, clarify, hold) are blocked:
     * the ticket is still awaiting approval, or it has already been closed.
     */
    public function isLockedForWork(): bool
    {
        return $this->isPendingApproval() || $this->isClosed();
    }

    /**
     * Human-readable reason why IT work actions are blocked, or null when they are allowed.
     */
    public function workLockReason(): ?string
    {
        if ($this->isPendingApproval()) {
            return 'This ticket is awaiting multi-stage approval. IT work cannot start until all approvals are complete.';
        }

        if ($this->isClosed()) {
            return 'This ticket is already closed.';
        }

        return null;
    }

    /**
     * Total minutes this ticket has been on hold / paused (within business working hours).
     */
    public function getPausedMinutes(): int
    {
        $minutes = (int) ($this->paused_minutes ?? 0);
        $businessService = app(BusinessHoursService::class);

        if ($this->status === 'blocked' && $this->blocked_at) {
            $minutes += $businessService->getWorkingMinutesBetween($this->blocked_at, now());
        } elseif ($this->status === 'pending_approval' && $this->created_at) {
            $minutes += $businessService->getWorkingMinutesBetween($this->created_at, now());
        }

        return $minutes;
    }

    /**
     * Total hours this ticket has been on hold / paused.
     */
    public function getPausedHours(): int
    {
        return (int) round($this->getPausedMinutes() / 60);
    }

    /**
     * Active fulfillment minutes elapsed (CBVH working hours minus paused hold duration).
     * Automatically freezes outside banking hours (Mon-Sat 08:00-17:00), Sundays, and holidays.
     */
    public function getActiveMinutesElapsed(): int
    {
        $referenceEnd = $this->resolved_at ?? $this->closed_at ?? now();
        $businessService = app(BusinessHoursService::class);
        $totalWorkingMinutes = $businessService->getWorkingMinutesBetween($this->created_at, $referenceEnd);
        $paused = $this->getPausedMinutes();

        return max(0, $totalWorkingMinutes - $paused);
    }

    /**
     * Active fulfillment hours elapsed.
     */
    public function getActiveHoursElapsed(): int
    {
        return (int) floor($this->getActiveMinutesElapsed() / 60);
    }

    /**
     * Target resolution SLA hours based on the ticket's category and priority level.
     */
    public function getTargetResolveHours(): ?int
    {
        if (! $this->category) {
            return null;
        }

        return $this->category->getResolveHoursForPriority($this->priority);
    }

    /**
     * Remaining SLA target hours after factoring out paused hold duration and off-hours.
     */
    public function getSlaRemainingHours(): ?int
    {
        $targetHours = $this->getTargetResolveHours();
        if (! $targetHours) {
            return null;
        }

        return (int) ($targetHours - $this->getActiveHoursElapsed());
    }

    /**
     * Exact date and time when the resolution SLA target will be reached during business hours.
     */
    public function getSlaDeadline(): ?Carbon
    {
        $targetHours = $this->getTargetResolveHours();
        if (! $targetHours) {
            return null;
        }

        $businessService = app(BusinessHoursService::class);
        $pausedMinutes = $this->getPausedMinutes();
        $totalMinutesNeeded = (int) round(($targetHours * 60) + $pausedMinutes);

        return $businessService->addWorkingMinutes($this->created_at, $totalMinutesNeeded);
    }

    /**
     * Check if the SLA clock is currently paused on manual hold or waiting for approval.
     */
    public function isSlaPaused(): bool
    {
        return $this->status === 'blocked' || $this->status === 'pending_approval';
    }

    /**
     * Check if current time is during CBVH 12:00 PM - 01:00 PM lunch break.
     */
    public function isLunchBreak(): bool
    {
        return app(BusinessHoursService::class)->isLunchBreak();
    }

    /**
     * Check if current time is outside active banking business hours.
     */
    public function isOutsideBusinessHours(): bool
    {
        return ! app(BusinessHoursService::class)->isWorkingTime();
    }

    /**
     * Check if resolution SLA target has breached (only when NOT paused).
     */
    public function isSlaOverdue(): bool
    {
        if ($this->isSlaPaused() || in_array($this->status, ['resolved_confirmed', 'resolved_auto_closed', 'closed', 'rejected', 'cancelled'])) {
            return false;
        }

        $remaining = $this->getSlaRemainingHours();

        return $remaining !== null && $remaining < 0;
    }
}
