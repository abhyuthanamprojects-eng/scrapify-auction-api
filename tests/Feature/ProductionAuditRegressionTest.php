<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Category;
use App\Models\Organization;
use App\Models\TermsCondition;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProductionAuditRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function makeStaff(): User
    {
        return User::create([
            'name' => 'Audit Admin',
            'email' => 'audit-admin@scrapifyauctions.com',
            'phone' => '9000000010',
            'password' => Hash::make('Admin@1234'),
            'role' => 'super_admin',
            'status' => 'active',
        ]);
    }

    private function makeApprovedSeller(): array
    {
        $user = User::create([
            'name' => 'Approved Seller',
            'email' => 'approved-seller@scrapifyauctions.com',
            'phone' => '9000000011',
            'password' => Hash::make('Seller@1234'),
            'role' => 'seller',
            'status' => 'active',
        ]);
        $org = Organization::create([
            'code' => 'ORG-TEST-01',
            'company_name' => 'Test Seller Materials Ltd',
            'location' => 'Pune',
            'status' => 'approved',
            'created_by' => $user->id,
        ]);
        $vendor = Vendor::create([
            'code' => 'V-TEST-SEL',
            'user_id' => $user->id,
            'company_name' => 'Test Seller Materials Ltd',
            'contact_name' => $user->name,
            'location' => 'Pune',
            'email' => $user->email,
            'phone' => $user->phone,
            'status' => 'approved',
        ]);
        $user->update(['vendor_id' => $vendor->id, 'organization_id' => $org->id]);

        return [$user->fresh(), $org];
    }

    public function test_draft_auction_returns_404_publicly_but_200_for_owner_and_admin(): void
    {
        $staff = $this->makeStaff();
        [$seller, $org] = $this->makeApprovedSeller();
        $category = Category::create(['name' => 'Ferrous', 'slug' => 'ferrous']);

        $draft = Auction::create([
            'code' => 'AUC-TEST-DRAFT-01',
            'title' => 'Private Draft Scrap',
            'organization_id' => $org->id,
            'company' => $org->company_name,
            'category_id' => $category->id,
            'lot_type' => 'single',
            'direction' => 'forward',
            'status' => 'draft',
            'submitted_by' => $seller->id,
            'submitted_by_name' => $seller->name,
            'schedule_start' => now()->addDay(),
            'schedule_end' => now()->addDay()->addHours(2),
        ]);

        // Public guest & unrelated user cannot view drafts via direct URL
        $this->getJson("/api/v1/auctions/{$draft->code}")->assertStatus(404);
        $this->getJson("/api/v1/auctions/{$draft->code}/live-state")->assertStatus(404);
        $this->getJson("/api/v1/auctions/{$draft->code}/readiness")->assertStatus(404);
        $this->getJson("/api/v1/auctions/{$draft->code}/lots")->assertStatus(404);

        // Owning seller & staff can view
        $this->actingAs($seller)
            ->getJson("/api/v1/auctions/{$draft->code}")
            ->assertOk()
            ->assertJsonPath('data.owner.name', 'Approved Seller')
            ->assertJsonPath('data.customer.company_name', 'Test Seller Materials Ltd');

        $this->actingAs($staff)
            ->getJson("/api/v1/auctions/{$draft->code}")
            ->assertOk();
    }

    public function test_schedule_validation_rejects_missing_equal_or_past_end_times(): void
    {
        $staff = $this->makeStaff();
        [, $org] = $this->makeApprovedSeller();
        $category = Category::create(['name' => 'Ferrous', 'slug' => 'ferrous']);

        $base = [
            'title' => 'Schedule Guard Test',
            'company' => $org->company_name,
            'category_id' => $category->id,
            'status' => 'draft',
        ];

        $same = now()->addHours(3)->toIso8601String();
        $this->actingAs($staff)->postJson('/api/v1/auctions', array_merge($base, [
            'schedule_start' => $same,
            'schedule_end' => $same,
        ]))->assertStatus(422);

        $this->actingAs($staff)->postJson('/api/v1/auctions', array_merge($base, [
            'schedule_start' => now()->addHours(3)->toIso8601String(),
        ]))->assertStatus(422);

        $this->actingAs($staff)->postJson('/api/v1/auctions', array_merge($base, [
            'schedule_start' => now()->subHours(3)->toIso8601String(),
            'schedule_end' => now()->subHours(1)->toIso8601String(),
        ]))->assertStatus(422);
    }

    public function test_admin_auction_notes_persistence_and_registration_terms_migration(): void
    {
        $staff = $this->makeStaff();
        [$seller, $org] = $this->makeApprovedSeller();
        $category = Category::create(['name' => 'Copper', 'slug' => 'copper']);

        $auction = Auction::create([
            'code' => 'AUC-TEST-NOTES-01',
            'title' => 'Notes Verification Lot',
            'organization_id' => $org->id,
            'company' => $org->company_name,
            'category_id' => $category->id,
            'lot_type' => 'single',
            'direction' => 'forward',
            'status' => 'published',
            'submitted_by' => $seller->id,
            'submitted_by_name' => $seller->name,
            'schedule_start' => now()->addHour(),
            'schedule_end' => now()->addHours(3),
        ]);

        // Unauthenticated cannot access admin notes
        $this->getJson("/api/v1/auctions/{$auction->code}/notes")->assertStatus(401);

        $this->actingAs($staff)
            ->withToken($staff->createToken('admin', ['admin:panel'])->plainTextToken)
            ->postJson("/api/v1/auctions/{$auction->code}/notes", ['note' => 'Verified weighbridge compliance.'])
            ->assertStatus(201)
            ->assertJsonPath('data.note', 'Verified weighbridge compliance.');

        $this->actingAs($staff)
            ->withToken($staff->createToken('admin', ['admin:panel'])->plainTextToken)
            ->getJson("/api/v1/auctions/{$auction->code}/notes")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Confirm default registration terms seed migration works
        $migration = require database_path('migrations/2026_12_14_000200_seed_default_registration_terms.php');
        $migration->up();

        $this->getJson('/api/v1/terms-conditions?type=registration&role=seller')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Confirm QA auction photo migration populates public storage when missing
        $photoMigration = require database_path('migrations/2026_12_16_000100_sync_qa_auction_images_to_public_storage.php');
        $photoMigration->up();
        $this->assertTrue(\Illuminate\Support\Facades\Storage::disk('public')->exists('auction-photos/qa/qa-hms-ferrous-scrap.png'));
        $this->assertTrue(\Illuminate\Support\Facades\Storage::disk('public')->exists('auction-photos/qa/qa-copper-wire-scrap.png'));

        // Null-safety on AccessToken / TokenResource
        $nullExpiryToken = new \App\Models\AccessToken([
            'code' => 'T-9999',
            'token' => 'tkn_NULLSAFE01',
            'type' => 'view_only',
            'status' => 'active',
            'expires_at' => null,
        ]);
        $this->assertSame('expired', $nullExpiryToken->effectiveStatus());
        $resolvedToken = (new \App\Http\Resources\TokenResource($nullExpiryToken))->resolve();
        $this->assertNull($resolvedToken['auction_code']);
        $this->assertStringContainsString('/join/tkn_NULLSAFE01', $resolvedToken['share_link']);

        // AuditLog role alias matching (slug -> label)
        \App\Models\AuditLog::create([
            'code' => 'AL-9001',
            'user_id' => $staff->id,
            'user_name' => $staff->name,
            'role' => 'Super Admin',
            'action' => 'ROLE_ALIAS_TEST',
            'entity_type' => 'Auction',
            'entity_id' => $auction->code,
            'ip' => '127.0.0.1',
            'created_at' => now()->addSecond(),
        ]);
        $this->actingAs($staff)
            ->withToken($staff->createToken('admin', ['admin:panel'])->plainTextToken)
            ->getJson('/api/v1/audit-logs?role=super_admin')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'ROLE_ALIAS_TEST');

        // Admin fulfilments accessible with admin token
        $this->actingAs($staff)
            ->withToken($staff->createToken('admin', ['admin:panel'])->plainTextToken)
            ->getJson('/api/v1/admin/fulfilments')
            ->assertOk();

        // Incomplete commercial / schedule draft blocked from submit/publish
        $incompleteDraft = Auction::create([
            'code' => 'AUC-TEST-INCOMPLETE',
            'title' => 'Incomplete Commercial Draft',
            'organization_id' => $auction->organization_id,
            'company' => $auction->company,
            'category_id' => $category->id,
            'lot_type' => 'single',
            'direction' => 'forward',
            'status' => 'draft',
            'submitted_by' => $seller->id,
            'submitted_by_name' => $seller->name,
            'reserve_price' => 0,
            'bid_increment' => 0,
            'schedule_start' => now()->addDay(),
            'schedule_end' => null,
        ]);
        $this->actingAs($staff)
            ->withToken($staff->createToken('admin', ['admin:panel'])->plainTextToken)
            ->postJson("/api/v1/auctions/{$incompleteDraft->code}/submit")
            ->assertStatus(422);
    }
}
