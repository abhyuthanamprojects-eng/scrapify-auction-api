<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Organization;
use App\Models\Order;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SellerWorkspaceScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_invited_auctions_are_scoped_to_the_verified_recipient(): void
    {
        $seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $buyer = User::factory()->create(['role' => 'buyer', 'status' => 'active', 'email_verified_at' => now()]);
        $other = User::factory()->create(['role' => 'buyer', 'status' => 'active']);
        foreach (['INVITED', 'OTHER', 'EXPIRED', 'DRAFT'] as $code) {
            $auction = Auction::create(['code' => $code, 'title' => $code, 'company' => 'Company',
                'status' => $code === 'DRAFT' ? 'draft' : 'published', 'submitted_by' => $seller->id]);
            VendorInvitation::create(['auction_id' => $auction->id, 'invited_by' => $seller->id,
                'email' => $code === 'OTHER' ? $other->email : $buyer->email,
                'token' => hash('sha256', $code), 'status' => 'pending',
                'expires_at' => $code === 'EXPIRED' ? now()->subDay() : now()->addDay()]);
        }
        $this->actingAs($buyer)->getJson('/api/v1/auctions?invited=true')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'INVITED')
            ->assertJsonPath('data.0.is_invited', true);
        $this->actingAs($other)->getJson('/api/v1/auctions?invited=true')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'OTHER');
    }

    public function test_seller_sees_owned_and_organisation_events_without_other_organisations(): void
    {
        $org = Organization::create(['company_name' => 'Seller company', 'location' => 'Pune']);
        $other = Organization::create(['company_name' => 'Other company', 'location' => 'Mumbai']);
        $seller = User::factory()->create(['role' => 'seller', 'status' => 'active', 'organization_id' => $org->id]);
        $creator = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        foreach ([['OWN', null, $seller->id], ['ORG', $org->id, $creator->id], ['OTHER', $other->id, $creator->id]] as [$code, $orgId, $owner]) {
            Auction::create(['code' => $code, 'title' => $code, 'company' => 'Company', 'status' => 'draft', 'organization_id' => $orgId, 'submitted_by' => $owner]);
        }

        $this->actingAs($seller->fresh())->getJson('/api/v1/my-auctions')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonFragment(['code' => 'OWN'])
            ->assertJsonFragment(['code' => 'ORG'])->assertJsonMissing(['code' => 'OTHER']);
        $this->getJson('/api/v1/auctions/OWN')->assertOk()->assertJsonPath('data.seller_workspace_access', true);
        $this->getJson('/api/v1/auctions/ORG')->assertOk()->assertJsonPath('data.seller_workspace_access', true);
        $this->getJson('/api/v1/auctions/OTHER')->assertNotFound();
        $this->patchJson('/api/v1/auctions/ORG', ['title' => 'Changed'])->assertForbidden();
    }

    public function test_seller_without_organisation_only_sees_their_own_events(): void
    {
        $seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $other = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        foreach ([$seller, $other] as $index => $owner) {
            Auction::create(['code' => 'A'.$index, 'title' => 'Event', 'company' => 'Company', 'status' => 'draft', 'submitted_by' => $owner->id]);
        }
        $this->actingAs($seller)->getJson('/api/v1/my-auctions')->assertOk()->assertJsonCount(1, 'data')->assertJsonFragment(['code' => 'A0']);
    }

    public function test_published_and_extended_events_are_visible_to_buyers_across_clients(): void
    {
        $seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $buyer = User::factory()->create(['role' => 'buyer', 'status' => 'active']);
        foreach (['draft', 'published', 'live', 'extended', 'paused'] as $status) {
            Auction::create(['code' => 'SYNC-'.$status, 'title' => 'Sync event', 'company' => 'Company',
                'status' => $status, 'submitted_by' => $seller->id]);
        }

        $this->actingAs($seller)->getJson('/api/v1/my-auctions')->assertOk()->assertJsonCount(5, 'data');
        $this->actingAs($buyer)->getJson('/api/v1/auctions?per_page=100')->assertOk()
            ->assertJsonCount(4, 'data')->assertJsonMissing(['code' => 'SYNC-draft'])
            ->assertJsonFragment(['code' => 'SYNC-published'])
            ->assertJsonFragment(['code' => 'SYNC-extended'])
            ->assertJsonFragment(['code' => 'SYNC-paused']);
        $this->getJson('/api/v1/auctions?segment=live&per_page=100')->assertOk()
            ->assertJsonCount(3, 'data')->assertJsonMissing(['code' => 'SYNC-published']);
        $this->getJson('/api/v1/auctions/SYNC-draft')->assertNotFound();
    }

    public function test_seller_order_metrics_are_scoped_to_their_auction_organisation(): void
    {
        $org = Organization::create(['company_name' => 'Seller company', 'location' => 'Pune']);
        $other = Organization::create(['company_name' => 'Other company', 'location' => 'Mumbai']);
        $seller = User::factory()->create(['role' => 'seller', 'status' => 'active', 'organization_id' => $org->id]);
        $buyer = User::factory()->create(['role' => 'buyer', 'status' => 'active']);
        $vendor = Vendor::create(['user_id' => $buyer->id, 'company_name' => 'Buyer', 'contact_name' => 'Buyer', 'email' => $buyer->email, 'phone' => '9000000001', 'status' => 'approved']);
        foreach ([$org, $other] as $index => $company) {
            $auction = Auction::create(['code' => 'ORDER-AUC-'.$index, 'title' => 'Event', 'company' => $company->company_name, 'status' => 'closed', 'organization_id' => $company->id]);
            $order = Order::create(['code' => 'ORDER-'.$index, 'auction_id' => $auction->id, 'vendor_id' => $vendor->id, 'user_id' => $buyer->id, 'winning_amount' => 100]);
            $order->gatePasses()->create(['pass_number' => 'PASS-'.$index, 'qr_token' => 'QR-'.$index, 'visitor_name' => 'Buyer', 'company_name' => 'Buyer', 'facility_name' => 'Yard']);
            $order->weighbridge()->create(['declared_kg' => 100, 'actual_kg' => $index ? 90 : 100]);
        }
        $this->actingAs($seller)->getJson('/api/v1/orders')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'ORDER-0')->assertJsonPath('data.0.gate_passes.0.pass_number', 'PASS-0')
            ->assertJsonPath('data.0.weighbridge.status', 'matched')->assertJsonMissing(['pass_number' => 'PASS-1']);
    }

    public function test_admin_can_link_a_seller_to_an_organisation_and_events_become_visible(): void
    {
        $org = Organization::create(['company_name' => 'Seller company', 'location' => 'Pune']);
        $seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Auction::create(['code' => 'LINKED', 'title' => 'Event', 'company' => 'Company', 'status' => 'draft', 'organization_id' => $org->id]);
        $this->actingAs($admin)->patchJson('/api/v1/admin/organisation/users/'.$seller->id, ['organization_code' => $org->code])->assertOk();
        $this->actingAs($seller->fresh())->getJson('/api/v1/my-auctions')->assertOk()
            ->assertJsonPath('seller_scope.organization_linked', true)
            ->assertJsonFragment(['code' => 'LINKED']);
    }
}
