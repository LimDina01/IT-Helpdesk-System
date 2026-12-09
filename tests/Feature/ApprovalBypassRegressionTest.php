<?php

namespace Tests\Feature;

use App\Livewire\Portal\TicketQueueTable;
use App\Models\Branch;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\User;
use App\Services\TicketApprovalService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ApprovalBypassRegressionTest extends TestCase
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

    private function pendingServiceRequest(): Ticket
    {
        $ticket = Ticket::create([
            'ticket_code' => Ticket::generateTicketCode(),
            'ticket_type' => 'service_request',
            'requester_id' => $this->user('sokha.chan@cbvh.com.kh')->id,
            'branch_id' => Branch::firstOrFail()->id,
            'category_id' => TicketCategory::whereNotNull('parent_id')->firstOrFail()->id,
            'status' => 'submitted',
            'priority' => 'medium',
            'subject' => 'Want New Laptop',
            'description' => 'I would like a new laptop',
        ]);
        app(TicketApprovalService::class)->createApprovalChain($ticket);

        return $ticket->fresh();
    }

    public function test_queue_claim_is_blocked_while_awaiting_approval(): void
    {
        $ticket = $this->pendingServiceRequest();
        $tech = $this->user('tech1@cbvh.com.kh');

        Livewire::actingAs($tech)
            ->test(TicketQueueTable::class)
            ->set('viewTab', 'pending_approvals')
            ->assertDontSeeHtml("wire:click=\"assignToMe({$ticket->id})\"")
            ->call('assignToMe', $ticket->id);

        $ticket->refresh();
        $this->assertSame('pending_approval', $ticket->status);
        $this->assertNull($ticket->current_technician_id);
    }

    public function test_queue_accept_is_blocked_while_awaiting_approval(): void
    {
        $ticket = $this->pendingServiceRequest();
        $admin = $this->user('admin@cbvh.com.kh');

        Livewire::actingAs($admin)
            ->test(TicketQueueTable::class)
            ->call('acceptTicket', $ticket->id);

        $this->assertSame('pending_approval', $ticket->fresh()->status);
    }

    public function test_queue_claim_is_blocked_on_closed_ticket(): void
    {
        $ticket = $this->pendingServiceRequest();
        $ticket->update(['status' => 'resolved_confirmed', 'closed_at' => now()]);

        Livewire::actingAs($this->user('tech1@cbvh.com.kh'))
            ->test(TicketQueueTable::class)
            ->call('assignToMe', $ticket->id);

        $this->assertSame('resolved_confirmed', $ticket->fresh()->status);
    }

    public function test_queue_resume_from_hold_banks_paused_minutes(): void
    {
        $ticket = $this->pendingServiceRequest();
        $tech = $this->user('tech1@cbvh.com.kh');
        $this->travelTo(now()->next('Tuesday')->setTime(10, 0));
        $ticket->update([
            'status' => 'blocked',
            'current_technician_id' => $tech->id,
            'blocked_at' => now()->subHour(),
            'paused_minutes' => 0,
        ]);

        Livewire::actingAs($tech)
            ->test(TicketQueueTable::class)
            ->call('acceptTicket', $ticket->id);

        $ticket->refresh();
        $this->assertSame('in_progress', $ticket->status);
        $this->assertSame(60, $ticket->paused_minutes);
        $this->assertNull($ticket->blocked_at);
    }

    public function test_clarification_cannot_be_requested_while_awaiting_approval(): void
    {
        $ticket = $this->pendingServiceRequest();

        $this->actingAs($this->user('helpdesk@cbvh.com.kh'))
            ->post(route('portal.tickets.clarify', $ticket->id), ['question' => 'Which model do you need?'])
            ->assertSessionHasErrors('error');

        $this->assertSame('pending_approval', $ticket->fresh()->status);
    }

    public function test_hold_cannot_be_placed_while_awaiting_approval(): void
    {
        $ticket = $this->pendingServiceRequest();

        $this->actingAs($this->user('admin@cbvh.com.kh'))
            ->post(route('portal.tickets.block', $ticket->id), ['blocked_reason' => 'Waiting for vendor quote'])
            ->assertSessionHasErrors('error');

        $ticket->refresh();
        $this->assertSame('pending_approval', $ticket->status);
        $this->assertNull($ticket->blocked_at);
    }

    public function test_closed_ticket_cannot_be_reassigned_or_restarted(): void
    {
        $ticket = $this->pendingServiceRequest();
        $tech = $this->user('tech1@cbvh.com.kh');
        $ticket->update(['status' => 'resolved_confirmed', 'closed_at' => now(), 'current_technician_id' => $tech->id]);
        $admin = $this->user('admin@cbvh.com.kh');

        $this->actingAs($admin)
            ->post(route('portal.tickets.assign', $ticket->id), ['technician_id' => $tech->id])
            ->assertSessionHasErrors('error');
        $this->actingAs($admin)
            ->post(route('portal.tickets.accept', $ticket->id))
            ->assertSessionHasErrors('error');

        $this->assertSame('resolved_confirmed', $ticket->fresh()->status);
    }
}
