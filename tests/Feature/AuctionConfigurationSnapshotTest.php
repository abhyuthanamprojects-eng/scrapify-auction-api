<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\AuctionConfigSnapshot;
use App\Models\AuctionTermsVersion;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AuctionEligibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuctionConfigurationSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_auction_configuration_is_validated_and_frozen_at_publish(): void
    {
        $admin = User::factory()->create(['role' => 'operations', 'status' => 'active']);
        $auction = Auction::create([
            'title' => 'Configurable auction', 'company' => 'Scrapify', 'status' => 'approved',
            'direction' => 'forward', 'bid_increment' => 1000, 'starting_price' => 50000,
            'reserve_na' => true, 'schedule_start' => now()->addHour(), 'schedule_end' => now()->addHours(2),
        ]);
        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/auctions/{$auction->code}/configuration", [
            'rfq_mode' => 'HYBRID', 'emd_type' => 'FIXED', 'emd_fixed_amount' => 15000,
            'minimum_participants' => 2, 'initial_slot_minutes' => 25, 'bid_cutoff_ms' => 500, 'bidder_privacy' => true,
        ])->assertOk();

        $this->postJson("/api/v1/auctions/{$auction->code}/publish")->assertOk();
        $auction->refresh();
        $snapshot = AuctionConfigSnapshot::findOrFail($auction->config_snapshot_id);
        $terms = AuctionTermsVersion::where('auction_id', $auction->id)->firstOrFail();

        $this->assertSame('HYBRID', $snapshot->config['rfq_mode']);
        $this->assertTrue($snapshot->config['bidder_privacy']);
        $this->assertSame(15000.0, (float) $snapshot->config['emd_fixed_amount']);
        $this->assertSame($snapshot->id, $terms->rules['config_snapshot_id']);

        GeneralSetting::updateOrCreate(['key' => 'initial_slot_minutes'], ['value' => '90']);
        $this->assertSame(25, (int) $snapshot->fresh()->config['initial_slot_minutes']);
    }

    public function test_invalid_auction_configuration_is_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'operations', 'status' => 'active']);
        $auction = Auction::create(['title' => 'Invalid config', 'company' => 'Scrapify', 'status' => 'draft']);
        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/auctions/{$auction->code}/configuration", [
            'rfq_mode' => 'INVALID', 'bid_cutoff_ms' => 999999,
        ])->assertStatus(422);
    }

    public function test_bid_extension_is_validated_and_final_after_submission(): void
    {
        $admin = User::factory()->create(['role' => 'operations', 'status' => 'active']);
        $auction = Auction::create(['title' => 'Timing config', 'company' => 'Scrapify', 'status' => 'draft']);
        Sanctum::actingAs($admin);
        $url = "/api/v1/auctions/{$auction->code}/configuration";
        $this->patchJson($url, ['bid_extension_minutes' => 4])->assertStatus(422);
        $this->patchJson($url, ['bid_extension_minutes' => 5])->assertOk();
        $auction->update(['submission_version' => 1, 'status' => 'sent_back']);
        $this->patchJson($url, ['bid_extension_minutes' => 5])->assertOk();
        $this->patchJson($url, ['bid_extension_minutes' => 10])->assertStatus(422);
        $this->assertSame(5, (int) $auction->fresh()->config_draft['bid_extension_minutes']);
    }

    public function test_bidder_privacy_is_validated_and_final_after_submission(): void
    {
        $admin = User::factory()->create(['role' => 'operations', 'status' => 'active']);
        $auction = Auction::create(['title' => 'Privacy config', 'company' => 'Scrapify', 'status' => 'draft']);
        Sanctum::actingAs($admin);
        $url = "/api/v1/auctions/{$auction->code}/configuration";
        $this->patchJson($url, ['bidder_privacy' => 'invalid'])->assertStatus(422);
        $this->patchJson($url, ['bidder_privacy' => true])->assertOk();
        $auction->update(['submission_version' => 1, 'status' => 'sent_back']);
        $this->patchJson($url, ['bidder_privacy' => true])->assertOk();
        $this->patchJson($url, ['bidder_privacy' => false])->assertStatus(422);
        $this->assertTrue($auction->fresh()->config_draft['bidder_privacy']);
    }

    public function test_readiness_reports_missing_locked_participants(): void
    {
        $auction = Auction::create(['title' => 'Readiness', 'company' => 'Scrapify', 'status' => 'published']);
        $this->getJson("/api/v1/auctions/{$auction->code}/readiness")
            ->assertOk()->assertJsonPath('data.ready', false)->assertJsonPath('data.eligible_participants', 0);
    }

    public function test_no_emd_readiness_counts_terms_participants(): void
    {
        $admin = User::factory()->create(['role' => 'operations', 'status' => 'active']);
        $buyers = User::factory()->count(2)->create(['role' => 'buyer', 'status' => 'active']);
        $auction = Auction::create([
            'title' => 'No EMD auction', 'company' => 'Scrapify', 'status' => 'published',
            'direction' => 'forward', 'schedule_start' => now()->addHour(),
        ]);
        $snapshot = AuctionConfigSnapshot::create([
            'auction_id' => $auction->id, 'version' => 1, 'frozen_by' => $admin->id,
            'frozen_at' => now(), 'config' => ['emd_required' => false, 'minimum_participants' => 2],
        ]);
        $version = AuctionTermsVersion::create([
            'auction_id' => $auction->id, 'version' => 1, 'published_by' => $admin->id,
            'terms_text' => 'Terms', 'rules' => ['config_snapshot_id' => $snapshot->id], 'published_at' => now(),
        ]);
        $auction->update(['config_snapshot_id' => $snapshot->id, 'current_terms_version_id' => $version->id]);
        foreach ($buyers as $buyer) {
            $vendor = Vendor::create(['user_id' => $buyer->id, 'company_name' => 'QA '.$buyer->id,
                'contact_name' => 'QA buyer', 'email' => $buyer->email, 'phone' => '9999999999', 'status' => 'approved']);
            $buyer->update(['vendor_id' => $vendor->id]);
            \App\Models\BusinessVerification::create(['user_id' => $buyer->id, 'vendor_id' => $vendor->id,
                'role_type' => 'buyer', 'gstin_status' => 'GSTIN_VERIFIED',
                'bank_verification_status' => 'BANK_VERIFIED', 'overall_kyb_status' => 'VERIFIED']);
            $auction->termsAcceptances()->create([
                'user_id' => $buyer->id, 'terms_version_id' => $version->id, 'accepted_at' => now(),
            ]);
        }

        $this->getJson("/api/v1/auctions/{$auction->code}/readiness")
            ->assertOk()
            ->assertJsonPath('data.eligible_participants', 2)
            ->assertJsonPath('data.checks.minimum_participants', true);
    }

    public function test_eligibility_returns_actionable_reason_codes(): void
    {
        $user = User::factory()->create(['role'=>'buyer','status'=>'active']);
        $vendor = Vendor::create(['user_id'=>$user->id,'company_name'=>'Test Vendor','contact_name'=>'Test User','email'=>'test@example.com','phone'=>'9999999999','status'=>'approved']);
        $auction = Auction::create(['title'=>'Eligibility','company'=>'Scrapify','status'=>'published']);
        $result = app(AuctionEligibilityService::class)->evaluate($auction, $vendor);
        $this->assertFalse($result['eligible']);
        $this->assertContains('EMD_NOT_SUBMITTED', $result['reasons']);
        $this->assertContains('TNC_VERSION_OUTDATED', $result['reasons']);
    }
}
