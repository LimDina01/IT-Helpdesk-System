<?php

namespace Tests\Feature;

use App\Livewire\Portal\HodCockpitBoard;
use App\Livewire\Portal\TicketQueueTable;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\Branch;
use App\Models\SoftwareLicense;
use App\Models\SoftwareLicenseAssignment;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\User;
use App\Services\TicketApprovalService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WorkflowAndLicenseAuditRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '']);
        $this->seed(DatabaseSeeder::class);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    public function test_approval_reject_cancels_remaining_steps_and_blocks_non_pending_ticket_status(): void
    {
        $requester = $this->user('sokha.chan@cbvh.com.kh');
        $opsHod = $this->user('hod.ops@cbvh.com.kh');
        $procurementCat = TicketCategory::where('name', 'Laptop / Desktop Procurement Request')->firstOrFail();

        $ticket = Ticket::create([
            'ticket_code' => Ticket::generateTicketCode(),
            'ticket_type' => 'service_request',
            'requester_id' => $requester->id,
            'branch_id' => Branch::firstOrFail()->id,
            'category_id' => $procurementCat->id,
            'status' => 'submitted',
            'priority' => 'medium',
            'subject' => 'Audit Reject Test',
            'description' => 'Testing rejection cancels step 2',
        ]);

        $service = app(TicketApprovalService::class);
        $service->createApprovalChain($ticket);
        $ticket->refresh();

        $step1 = $ticket->approvals()->where('step_number', 1)->firstOrFail();
        $step2 = $ticket->approvals()->where('step_number', 2)->firstOrFail();

        $this->assertTrue($service->reject($step1, $opsHod, 'Not approved this quarter'));

        $this->assertSame('rejected', $ticket->fresh()->status);
        $this->assertSame('cancelled', $step2->fresh()->status);
        $this->assertFalse($service->canUserApprove($opsHod, $step1->fresh()));
    }

    public function test_requester_cannot_self_approve_step_2_it_manager(): void
    {
        $opsHod = $this->user('hod.ops@cbvh.com.kh');
        $procurementCat = TicketCategory::where('name', 'Laptop / Desktop Procurement Request')->firstOrFail();

        $ticket = Ticket::create([
            'ticket_code' => Ticket::generateTicketCode(),
            'ticket_type' => 'service_request',
            'requester_id' => $opsHod->id,
            'branch_id' => Branch::firstOrFail()->id,
            'category_id' => $procurementCat->id,
            'status' => 'pending_approval',
            'priority' => 'medium',
            'subject' => 'Business HOD Step 2 Self-Approval Test',
            'description' => 'Should not allow non-IT-HOD self-approval on step 2',
        ]);

        $ticket->approvals()->create([
            'step_number' => 1,
            'step_name' => 'Department HOD Approval',
            'role_name' => 'department_hod',
            'approver_id' => $opsHod->id,
            'status' => 'approved',
            'actioned_at' => now(),
        ]);

        $step2 = $ticket->approvals()->create([
            'step_number' => 2,
            'step_name' => 'IT Manager Approval',
            'role_name' => 'it_manager',
            'approver_id' => $opsHod->id,
            'status' => 'pending',
        ]);

        $this->assertFalse(app(TicketApprovalService::class)->canUserApprove($opsHod, $step2));
    }

    public function test_reclassifying_approved_service_request_preserves_completed_approvals(): void
    {
        $requester = $this->user('sokha.chan@cbvh.com.kh');
        $helpdesk = $this->user('helpdesk@cbvh.com.kh');
        $procurementCat = TicketCategory::where('name', 'Laptop / Desktop Procurement Request')->firstOrFail();

        $ticket = Ticket::create([
            'ticket_code' => Ticket::generateTicketCode(),
            'ticket_type' => 'service_request',
            'requester_id' => $requester->id,
            'branch_id' => Branch::firstOrFail()->id,
            'category_id' => $procurementCat->id,
            'status' => 'in_progress',
            'priority' => 'medium',
            'subject' => 'Approved SR Priority Update',
            'description' => 'Already approved',
        ]);

        $ticket->approvals()->create([
            'step_number' => 1,
            'step_name' => 'Department HOD Approval',
            'role_name' => 'department_hod',
            'status' => 'approved',
            'actioned_at' => now(),
        ]);

        $this->actingAs($helpdesk)
            ->post(route('portal.tickets.reclassify', $ticket->id), [
                'ticket_type' => 'service_request',
                'category_id' => $procurementCat->id,
                'priority' => 'high',
                'reason' => 'Urgent executive need',
            ])
            ->assertRedirect();

        $ticket->refresh();
        $this->assertSame('in_progress', $ticket->status);
        $this->assertSame('high', $ticket->priority);
        $this->assertSame(1, $ticket->approvals()->where('status', 'approved')->count());
    }

    public function test_tma_store_forces_service_request_when_category_requires_approval(): void
    {
        $requester = $this->user('sokha.chan@cbvh.com.kh');
        $procurementCat = TicketCategory::where('name', 'Laptop / Desktop Procurement Request')->firstOrFail();

        $response = $this->actingAs($requester, 'tma')
            ->postJson('/tma/api/tickets', [
                'ticket_type' => 'incident', // Tampered client value
                'category_id' => $procurementCat->id,
                'priority' => 'medium',
                'subject' => 'Tampered Procurement Request',
                'description' => 'Trying to bypass approval via incident type',
            ]);

        $response->assertCreated();
        $ticket = Ticket::findOrFail($response->json('ticket_id'));

        $this->assertSame('service_request', $ticket->ticket_type);
        $this->assertSame('pending_approval', $ticket->status);
    }

    public function test_mark_done_clears_hold_request_and_reopen_clears_resolved_at(): void
    {
        $requester = $this->user('sokha.chan@cbvh.com.kh');
        $tech = $this->user('tech1@cbvh.com.kh');
        $admin = $this->user('admin@cbvh.com.kh');

        $ticket = Ticket::create([
            'ticket_code' => Ticket::generateTicketCode(),
            'ticket_type' => 'incident',
            'requester_id' => $requester->id,
            'branch_id' => Branch::firstOrFail()->id,
            'category_id' => TicketCategory::whereNotNull('parent_id')->firstOrFail()->id,
            'current_technician_id' => $tech->id,
            'status' => 'in_progress',
            'priority' => 'medium',
            'subject' => 'Hold and Reopen SLA Test',
            'description' => 'Testing hold cleanup and reopen SLA unfreeze',
            'hold_requested_at' => now(),
            'hold_requested_category' => 'Parts',
            'hold_requested_reason' => 'Waiting for cable',
        ]);

        // Technician marks done -> must clear pending hold request
        $this->actingAs($tech)
            ->post(route('portal.tickets.done', $ticket->id))
            ->assertRedirect();

        $ticket->refresh();
        $this->assertSame('pending_confirmation', $ticket->status);
        $this->assertNull($ticket->hold_requested_at);
        $this->assertNotNull($ticket->resolved_at);

        // HOD trying to approve stale hold must NOT pull resolved ticket into blocked
        Livewire::actingAs($admin)
            ->test(HodCockpitBoard::class)
            ->call('approveHold', $ticket->id);

        $this->assertSame('pending_confirmation', $ticket->fresh()->status);

        // Requester reopens ticket -> resolved_at & auto_close_deadline must be cleared
        $this->actingAs($requester, 'tma')
            ->postJson("/tma/api/tickets/{$ticket->id}/reopen", [
                'reason' => 'Issue is still occurring',
            ])
            ->assertOk();

        $ticket->refresh();
        $this->assertSame('reopened', $ticket->status);
        $this->assertNull($ticket->resolved_at);
        $this->assertNull($ticket->auto_close_deadline);
    }

    public function test_software_license_carbon3_expiry_and_seat_guards(): void
    {
        $admin = $this->user('admin@cbvh.com.kh');
        $requester = $this->user('sokha.chan@cbvh.com.kh');

        $futureLicense = SoftwareLicense::create([
            'name' => 'Office 365 Annual',
            'license_type' => 'subscription',
            'seats_total' => 2,
            'billing_cycle' => 'annual',
            'status' => 'active',
            'expiry_date' => now()->addDays(90)->toDateString(),
        ]);

        $expiringSoonLicense = SoftwareLicense::create([
            'name' => 'Adobe CC Monthly',
            'license_type' => 'subscription',
            'seats_total' => 1,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'expiry_date' => now()->addDays(15)->toDateString(),
        ]);

        $this->assertFalse($futureLicense->isExpiringSoon());
        $this->assertTrue($expiringSoonLicense->isExpiringSoon());

        // Assign 2 seats, then try shrinking seats_total to 1 -> must be rejected
        SoftwareLicenseAssignment::create([
            'software_license_id' => $futureLicense->id,
            'user_id' => $requester->id,
            'assigned_date' => now()->toDateString(),
        ]);
        SoftwareLicenseAssignment::create([
            'software_license_id' => $futureLicense->id,
            'user_id' => $admin->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $this->actingAs($admin)
            ->put(route('portal.assets.licenses.update', $futureLicense->id), [
                'name' => $futureLicense->name,
                'license_type' => 'subscription',
                'seats_total' => 1,
                'billing_cycle' => 'annual',
                'status' => 'active',
            ])
            ->assertSessionHas('error');

        $this->assertSame(2, $futureLicense->fresh()->seats_total);

        // Decommissioned asset cannot receive a seat
        $decommissionedAsset = Asset::create([
            'asset_tag' => 'DECOM-001',
            'name' => 'Old PC',
            'category_id' => AssetCategory::firstOrFail()->id,
            'branch_id' => Branch::firstOrFail()->id,
            'ownership_type' => 'shared',
            'status' => 'decommissioned',
        ]);

        $this->actingAs($admin)
            ->post(route('portal.assets.licenses.assign', $expiringSoonLicense->id), [
                'asset_id' => $decommissionedAsset->id,
            ])
            ->assertSessionHas('error');

        $this->assertSame(0, $expiringSoonLicense->assignments()->count());
    }

    public function test_ticket_queue_supports_reopened_view_and_critical_high_priority(): void
    {
        $admin = $this->user('admin@cbvh.com.kh');
        $requester = $this->user('sokha.chan@cbvh.com.kh');

        $reopenedTicket = Ticket::create([
            'ticket_code' => 'TICK-REOPEN-99',
            'ticket_type' => 'incident',
            'requester_id' => $requester->id,
            'branch_id' => Branch::firstOrFail()->id,
            'category_id' => TicketCategory::whereNotNull('parent_id')->firstOrFail()->id,
            'status' => 'reopened',
            'priority' => 'critical',
            'subject' => 'Critical Reopened Printer Issue',
            'description' => 'Still jamming',
        ]);

        Livewire::actingAs($admin)
            ->test(TicketQueueTable::class)
            ->set('viewTab', 'reopened')
            ->set('priorityFilter', 'critical_high')
            ->assertSee($reopenedTicket->ticket_code);
    }
}
