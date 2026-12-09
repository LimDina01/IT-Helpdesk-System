<?php

namespace Tests\Feature;

use App\Livewire\Portal\AssetInventoryBoard;
use App\Livewire\Portal\HodCockpitBoard;
use App\Livewire\Portal\TicketChat;
use App\Livewire\Portal\TicketQueueTable;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetComponent;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Role;
use App\Models\TelegramLinkRequest;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketCategory;
use App\Models\TicketMessage;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityAuditRegressionTest extends TestCase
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

    private function createTicket(User $requester): Ticket
    {
        return Ticket::create([
            'ticket_code' => Ticket::generateTicketCode(),
            'ticket_type' => 'incident',
            'requester_id' => $requester->id,
            'branch_id' => Branch::firstOrFail()->id,
            'category_id' => TicketCategory::whereNotNull('parent_id')->firstOrFail()->id,
            'status' => 'triage',
            'priority' => 'medium',
            'subject' => 'Security Test Ticket',
            'description' => 'Testing access controls',
        ]);
    }

    public function test_tma_cross_ticket_attachment_idor_is_blocked(): void
    {
        Storage::fake('local');

        $requesterA = $this->user('sokha.chan@cbvh.com.kh');
        $requesterB = $this->user('bopha.keo@cbvh.com.kh');

        $ticketA = $this->createTicket($requesterA);
        $ticketB = $this->createTicket($requesterB);

        $filePath = 'attachments/secret_b.txt';
        Storage::disk('local')->put($filePath, 'confidential');

        $attachmentB = TicketAttachment::create([
            'ticket_id' => $ticketB->id,
            'uploaded_by_id' => $requesterB->id,
            'original_filename' => 'secret_b.txt',
            'storage_path' => $filePath,
            'mime_type' => 'text/plain',
            'file_size_bytes' => 12,
        ]);

        // Requester A passes their own ticket A with Requester B's attachment ID
        $this->actingAs($requesterA, 'tma')
            ->get(route('tma.attachments.download', [$ticketA->id, $attachmentB->id]))
            ->assertNotFound();
    }

    public function test_business_hod_cannot_view_unrelated_ticket_or_internal_attachment(): void
    {
        Storage::fake('local');

        $requester = $this->user('sokha.chan@cbvh.com.kh');
        $businessHod = $this->user('hod.ops@cbvh.com.kh');
        $tech = $this->user('tech1@cbvh.com.kh');

        $ticket = $this->createTicket($requester);
        $filePath = 'attachments/internal_note.txt';
        Storage::disk('local')->put($filePath, 'internal IT only');

        $internalMsg = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'sender_id' => $tech->id,
            'visibility' => 'internal_staff_only',
            'message_type' => 'text',
            'body' => 'Internal IT note',
        ]);

        $internalAttachment = TicketAttachment::create([
            'ticket_id' => $ticket->id,
            'message_id' => $internalMsg->id,
            'uploaded_by_id' => $tech->id,
            'original_filename' => 'internal_note.txt',
            'storage_path' => $filePath,
            'mime_type' => 'text/plain',
            'file_size_bytes' => 16,
        ]);

        $this->assertFalse($businessHod->can('view', $ticket));
        $this->assertFalse($businessHod->can('addMessage', $ticket));
        $this->assertFalse($businessHod->can('downloadAttachment', [$ticket, $internalAttachment]));
    }

    public function test_asset_component_cross_asset_idor_and_dispose_role_guard(): void
    {
        $tech = $this->user('tech1@cbvh.com.kh');
        $category = AssetCategory::firstOrFail();
        $branch = Branch::firstOrFail();

        $assetA = Asset::create([
            'asset_tag' => 'SEC-ASSET-A',
            'name' => 'Laptop A',
            'category_id' => $category->id,
            'branch_id' => $branch->id,
            'ownership_type' => 'shared',
            'status' => 'active',
        ]);

        $assetB = Asset::create([
            'asset_tag' => 'SEC-ASSET-B',
            'name' => 'Laptop B',
            'category_id' => $category->id,
            'branch_id' => $branch->id,
            'ownership_type' => 'shared',
            'status' => 'active',
        ]);

        $compB = AssetComponent::create([
            'asset_id' => $assetB->id,
            'component_type' => 'ram',
            'brand_model' => 'Kingston 16GB',
            'status' => 'installed',
        ]);

        // Cross-asset IDOR must return 404
        $this->actingAs($tech)
            ->delete(route('portal.assets.components.destroy', [$assetA->id, $compB->id]), [
                'action' => 'return_to_stock',
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('asset_components', [
            'id' => $compB->id,
            'asset_id' => $assetB->id,
            'status' => 'installed',
        ]);

        // Technician must be blocked from permanent disposal (403)
        $this->actingAs($tech)
            ->delete(route('portal.assets.components.destroy', [$assetB->id, $compB->id]), [
                'action' => 'dispose',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('asset_components', ['id' => $compB->id]);
    }

    public function test_svg_category_icon_upload_is_rejected(): void
    {
        $admin = $this->user('admin@cbvh.com.kh');
        $svgFile = UploadedFile::fake()->create('xss.svg', 1, 'image/svg+xml');

        $this->actingAs($admin)
            ->post(route('portal.admin.categories.store'), [
                'name' => 'SVG Test Category',
                'icon_file' => $svgFile,
                'default_priority' => 'medium',
                'sla_response_minutes' => 30,
                'sla_resolution_minutes' => 240,
            ])
            ->assertSessionHasErrors('icon_file');
    }

    public function test_hod_cannot_escalate_to_or_modify_system_admin(): void
    {
        $admin = $this->user('admin@cbvh.com.kh');
        $tech = $this->user('tech1@cbvh.com.kh');

        $hodRole = Role::where('name', 'hod')->firstOrFail();
        $sysAdminRole = Role::where('name', 'system_admin')->firstOrFail();

        $hodOnly = User::create([
            'name' => 'IT HOD Only',
            'email' => 'hod.only@cbvh.com.kh',
            'password' => bcrypt('Password123!'),
            'is_active' => true,
            'can_access_portal' => true,
        ]);
        $hodOnly->roles()->sync([$hodRole->id]);

        // HOD cannot assign system_admin role to another user
        $this->actingAs($hodOnly)
            ->post(route('portal.admin.users.roles', $tech->id), [
                'roles' => [$sysAdminRole->id],
            ])
            ->assertForbidden();

        // HOD cannot edit a system_admin account
        $this->actingAs($hodOnly)
            ->put(route('portal.admin.users.update', $admin->id), [
                'name' => 'Hijacked Admin',
                'email' => $admin->email,
            ])
            ->assertForbidden();
    }

    public function test_technician_cannot_access_link_requests_and_suspended_user_cannot_be_linked(): void
    {
        $tech = $this->user('tech1@cbvh.com.kh');
        $helpdesk = $this->user('helpdesk@cbvh.com.kh');
        $requester = $this->user('sokha.chan@cbvh.com.kh');
        $employee = $requester->employee ?? Employee::where('email', $requester->email)->firstOrFail();

        $linkRequest = TelegramLinkRequest::create([
            'telegram_id' => 999888777,
            'telegram_username' => 'spoof_test',
            'telegram_first_name' => 'Test',
            'employee_code' => $employee->employee_code,
            'status' => 'pending',
        ]);

        // Technician cannot view or approve link requests
        $this->actingAs($tech)
            ->get(route('portal.link-requests.index'))
            ->assertForbidden();

        $this->actingAs($tech)
            ->post(route('portal.link-requests.approve', $linkRequest->id))
            ->assertForbidden();

        // Suspend requester and ensure Helpdesk cannot approve link for suspended user
        $requester->update(['is_active' => false]);

        $this->actingAs($helpdesk)
            ->post(route('portal.link-requests.approve', $linkRequest->id))
            ->assertSessionHasErrors('error');

        $this->assertSame('pending', $linkRequest->fresh()->status);
    }

    public function test_livewire_portal_components_enforce_authorization(): void
    {
        $requester = $this->user('sokha.chan@cbvh.com.kh');
        $tech = $this->user('tech1@cbvh.com.kh');
        $ticket = $this->createTicket($requester);

        Livewire::actingAs($requester)
            ->test(TicketQueueTable::class)
            ->assertForbidden();

        Livewire::actingAs($requester)
            ->test(TicketChat::class, ['ticket' => $ticket])
            ->assertForbidden();

        Livewire::actingAs($requester)
            ->test(AssetInventoryBoard::class)
            ->assertForbidden();

        Livewire::actingAs($tech)
            ->test(HodCockpitBoard::class)
            ->assertForbidden();
    }
}
