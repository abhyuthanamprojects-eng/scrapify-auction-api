<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\AuctionConfigSnapshot;
use App\Models\AuctionTermsAcceptance;
use App\Models\AuctionTermsVersion;
use App\Models\BusinessVerification;
use App\Models\RfqSubmission;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AuctionEligibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RfqWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function buyer(): array
    {
        $user = User::factory()->create(['role' => 'buyer', 'status' => 'active']);
        $vendor = Vendor::create(['user_id' => $user->id, 'company_name' => 'Buyer '.$user->id,
            'contact_name' => 'QA Buyer', 'email' => $user->email, 'phone' => '9999999999', 'status' => 'approved']);
        $user->update(['vendor_id' => $vendor->id]);
        BusinessVerification::create(['user_id' => $user->id, 'vendor_id' => $vendor->id, 'role_type' => 'buyer',
            'gstin_status' => 'GSTIN_VERIFIED', 'bank_verification_status' => 'BANK_VERIFIED', 'overall_kyb_status' => 'VERIFIED']);
        return [$user->fresh(), $vendor];
    }

    private function auction(): Auction
    {
        $auction = Auction::create(['title' => 'RFQ QA', 'company' => 'Scrapify', 'status' => 'published',
            'schedule_start' => now()->addDay(), 'registration_end' => now()->addHours(12)]);
        $snapshot = AuctionConfigSnapshot::create(['auction_id' => $auction->id, 'version' => 1,
            'frozen_at' => now(), 'config' => ['rfq_required' => true, 'emd_required' => false]]);
        $terms = AuctionTermsVersion::create(['auction_id' => $auction->id, 'version' => 1, 'rules' => [], 'published_at' => now()]);
        $auction->update(['config_snapshot_id' => $snapshot->id, 'current_terms_version_id' => $terms->id]);
        return $auction->fresh();
    }

    private function accept(Auction $auction, User $user): void
    {
        AuctionTermsAcceptance::create(['auction_id' => $auction->id, 'user_id' => $user->id,
            'terms_version_id' => $auction->current_terms_version_id, 'accepted_at' => now()]);
    }

    private function pdf(string $label): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('quotation.pdf', "%PDF-1.4\n".$label."\n%%EOF");
    }

    public function test_buyer_submission_is_private_and_admin_approval_controls_eligibility(): void
    {
        Storage::fake(config('filesystems.default'));
        $this->app->instance(\App\Services\RfqExtractionService::class, new class {
            public function extract(string $path, float $threshold = 0.85): array
            {
                return ['status' => 'review_required', 'method' => 'TEST', 'amount' => null,
                    'quantity' => null, 'unit_amount' => null, 'calculated_total' => null,
                    'confidence' => 0.0, 'warnings' => ['EXTRACTION_FAILED']];
            }
        });
        [$buyer, $vendor] = $this->buyer();
        [$other] = $this->buyer();
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $auction = $this->auction();
        $url = "/api/v1/auctions/{$auction->code}/rfq-submissions";
        Sanctum::actingAs($buyer, ['public:web']);
        $this->postJson($url, ['file' => $this->pdf('first'), 'template_version' => '1'])->assertStatus(422);
        $this->accept($auction, $buyer);
        $response = $this->postJson($url, ['file' => $this->pdf('first'), 'template_version' => '1'])->assertCreated();
        $id = $response->json('data.id');
        $this->assertContains('RFQ_NOT_APPROVED', app(AuctionEligibilityService::class)->evaluate($auction, $vendor)['reasons']);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->get("$url/$id/download")->assertOk();
        $this->postJson("$url/$id/review", ['action' => 'APPROVE'])->assertForbidden();

        Sanctum::actingAs($other, ['public:web']);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("$url/$id/download")->assertForbidden();

        Sanctum::actingAs($admin, ['admin:panel']);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("$url/$id/review", ['action' => 'RESUBMISSION_REQUIRED', 'reason' => 'Correct the total'])->assertOk();

        Sanctum::actingAs($buyer, ['public:web']);
        $second = $this->postJson($url, ['file' => $this->pdf('second'), 'template_version' => '1'])->assertCreated()->json('data.id');
        $this->assertNotSame($id, $second);
        Sanctum::actingAs($admin, ['admin:panel']);
        $this->postJson("$url/$id/review", ['action' => 'CORRECT', 'reason' => 'Old', 'corrected_amount' => 100])->assertStatus(422);
        $this->postJson("$url/$second/review", ['action' => 'CORRECT', 'reason' => 'Verified total', 'corrected_amount' => 100])->assertOk();
        $this->assertSame('approved', RfqSubmission::findOrFail($second)->status);
        $this->assertNotContains('RFQ_NOT_APPROVED', app(AuctionEligibilityService::class)->evaluate($auction, $vendor)['reasons']);
        $this->assertTrue(app(AuctionEligibilityService::class)->eligible($auction, $vendor));
        $anotherAuction = $this->auction();
        $this->accept($anotherAuction, $buyer);
        $this->assertContains('RFQ_NOT_APPROVED', app(AuctionEligibilityService::class)->evaluate($anotherAuction, $vendor)['reasons']);
        $this->postJson("$url/$second/review", ['action' => 'REJECT', 'reason' => 'Repeat'])->assertStatus(422);
        $this->postJson("/api/v1/auctions/{$auction->code}/rfq/benchmark/finalize")->assertOk();
        $this->postJson("/api/v1/auctions/{$auction->code}/rfq/benchmark/finalize")->assertStatus(422);
        $this->assertEquals(100, $auction->fresh()->final_rfq_value);
    }
}
