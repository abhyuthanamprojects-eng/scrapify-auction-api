<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Dispute;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WarrantyClaimGovernanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_normal_staff_can_acknowledge_and_update_but_cannot_decide(): void
    {
        $claim = $this->claim();
        $staff = $this->staff('operations');
        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/disputes/{$claim->code}/acknowledge")
            ->assertUnprocessable();

        $this->postJson("/api/v1/disputes/{$claim->code}/acknowledge", ['reason' => 'Initial review started.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'acknowledged');

        $assignee = $this->staff('warranty_manager');
        $this->postJson("/api/v1/disputes/{$claim->code}/assign", [
            'assigned_investigator_id' => $assignee->id,
            'reason' => 'Route the claim to the warranty queue.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'assigned');

        $this->patchJson("/api/v1/disputes/{$claim->code}", [
            'severity' => 'High',
            'reason' => 'Escalated after evidence review.',
        ])->assertOk();

        $this->postJson("/api/v1/disputes/{$claim->code}/approve", ['reason' => 'Should be blocked for operations.'])
            ->assertForbidden();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'CLAIM_ACKNOWLEDGED',
            'entity_id' => $claim->code,
            'user_id' => $staff->id,
        ]);
    }

    public function test_warranty_manager_can_decide_close_and_reopen_with_a_reason(): void
    {
        $claim = $this->claim(['status' => 'acknowledged']);
        $manager = $this->staff('warranty_manager');
        Sanctum::actingAs($manager);

        $this->postJson("/api/v1/disputes/{$claim->code}/approve", ['reason' => 'Evidence supports the claim.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->postJson("/api/v1/disputes/{$claim->code}/close", ['reason' => 'Decision completed and communicated.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');

        $this->patchJson("/api/v1/disputes/{$claim->code}", [
            'title' => 'Attempted silent edit',
            'reason' => 'This must not bypass reopen.',
        ])->assertUnprocessable();

        $this->postJson("/api/v1/disputes/{$claim->code}/reopen", ['reason' => 'New evidence received.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'reopened');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'CLAIM_REOPENED',
            'entity_id' => $claim->code,
            'user_id' => $manager->id,
        ]);
    }

    public function test_admin_can_override_or_revoke_and_financial_action_is_separately_approved(): void
    {
        $claim = $this->claim(['status' => 'approved']);
        $closedClaim = $this->claim(['status' => 'closed']);
        $admin = $this->staff('admin');
        $finance = $this->staff('finance_manager');
        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/disputes/{$closedClaim->code}/override", [
            'status' => 'approved',
            'reason' => 'Attempted direct edit of a closed claim.',
        ])->assertUnprocessable();

        $this->postJson("/api/v1/disputes/{$closedClaim->code}/reopen", ['reason' => 'Audited reopening before override.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'reopened');

        $this->postJson("/api/v1/disputes/{$claim->code}/financial-action", [
            'financial_action' => 'refund',
            'financial_amount' => 1250,
            'reason' => 'Approved claim requires refund review.',
        ])->assertOk()
            ->assertJsonPath('data.financial_status', 'requested');

        Sanctum::actingAs($finance);
        $this->postJson("/api/v1/disputes/{$claim->code}/financial-action/decision", [
            'decision' => 'approved',
            'reason' => 'Refund independently approved by finance.',
        ])->assertOk()
            ->assertJsonPath('data.financial_status', 'approved');

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/disputes/{$claim->code}/override", [
            'status' => 'reopened',
            'reason' => 'Emergency compliance override.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'reopened');

        $this->postJson("/api/v1/disputes/{$claim->code}/revoke", ['reason' => 'Claim revoked after fraud confirmation.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'revoked');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'CLAIM_STATUS_OVERRIDDEN',
            'entity_id' => $claim->code,
            'user_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'CLAIM_FINANCIAL_ACTION_APPROVED',
            'entity_id' => $claim->code,
            'user_id' => $finance->id,
        ]);
    }

    private function staff(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function claim(array $overrides = []): Dispute
    {
        $vendorUser = User::factory()->create([
            'role' => 'seller',
            'status' => 'active',
        ]);
        $vendor = Vendor::create([
            'code' => 'V-'.fake()->unique()->numerify('####'),
            'user_id' => $vendorUser->id,
            'company_name' => 'Test Vendor',
            'contact_name' => 'Test Contact',
            'email' => 'vendor-'.fake()->unique()->safeEmail(),
            'phone' => '9876543210',
            'status' => 'approved',
        ]);

        return Dispute::create(array_merge([
            'code' => 'DISP-'.fake()->unique()->numerify('####'),
            'vendor_id' => $vendor->id,
            'raised_by_user_id' => $vendorUser->id,
            'category' => 'Quality Mismatch',
            'severity' => 'Medium',
            'title' => 'Warranty claim',
            'description' => 'Test warranty claim.',
            'claim_amount' => 1000,
            'status' => 'new',
        ], $overrides));
    }
}
