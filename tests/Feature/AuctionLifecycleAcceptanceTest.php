<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\AuctionResult;
use App\Models\Bid;
use App\Models\BusinessVerification;
use App\Models\Category;
use App\Models\SettlementLedgerEntry;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuctionLifecycleAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;
    private User $operator;
    private array $buyers;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Storage::fake(config('filesystems.default'));
        $this->app->instance(\App\Services\RfqExtractionService::class, new class {
            public function extract(string $path, float $threshold = 0.85): array
            {
                return ['status' => 'review_required', 'method' => 'QA', 'amount' => 100,
                    'quantity' => 1, 'unit_amount' => 100, 'calculated_total' => 100,
                    'confidence' => 1.0, 'warnings' => []];
            }
        });
        $this->category = Category::create(['name' => 'QA metals', 'slug' => 'qa-metals', 'is_active' => true]);
        \App\Models\AuctionTemplate::create(['code' => 'TPL-QA-LIFECYCLE', 'template_code' => 'QA_LIFECYCLE',
            'name' => 'QA lifecycle material list', 'category_id' => $this->category->id, 'direction' => 'forward',
            'version' => '1.0', 'status' => 'active', 'schema_definition' => ['columns' => []],
            'template_required' => true, 'allow_manual_items' => false]);
        $this->operator = User::factory()->create(['role' => 'operations', 'status' => 'active']);
        $this->seller = $this->verifiedUser('seller');
        $this->buyers = [$this->verifiedUser('buyer'), $this->verifiedUser('buyer')];
    }

    private function verifiedUser(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'status' => 'active']);
        $vendor = Vendor::create(['user_id' => $user->id, 'company_name' => 'QA '.$role.' '.$user->id,
            'contact_name' => 'QA contact', 'email' => $user->email, 'phone' => '9999999999', 'status' => 'approved']);
        $user->update(['vendor_id' => $vendor->id]);
        BusinessVerification::create(['user_id' => $user->id, 'vendor_id' => $vendor->id,
            'role_type' => $role, 'gstin_status' => 'GSTIN_VERIFIED',
            'bank_verification_status' => 'BANK_VERIFIED', 'overall_kyb_status' => 'VERIFIED']);
        return $user->fresh();
    }

    private function approveBuyerRfq(string $baseUrl, User $buyer): void
    {
        Sanctum::actingAs($buyer);
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent(
            'QA-RFQ.pdf', "%PDF-1.4\nQA ".$buyer->id."\n%%EOF"
        );
        $id = $this->postJson("{$baseUrl}/rfq-submissions", [
            'file' => $file, 'template_version' => '1',
        ])->assertCreated()->json('data.id');
        Sanctum::actingAs($this->operator);
        $this->postJson("{$baseUrl}/rfq-submissions/{$id}/review", ['action' => 'APPROVE'])->assertOk();
    }

    public function test_newly_published_auction_requires_rfq_even_if_client_disables_it(): void
    {
        Sanctum::actingAs($this->seller);
        $created = $this->postJson('/api/v1/auctions', [
            'title' => 'QA mandatory RFQ', 'direction' => 'forward', 'category_id' => $this->category->id,
            'starting_price' => 100, 'reserve_na' => true, 'bid_increment' => 5, 'emd_amount' => 0,
            'status' => 'draft', 'schedule_start' => now()->addMinutes(5)->toIso8601String(),
            'schedule_end' => now()->addMinutes(30)->toIso8601String(),
        ])->assertCreated();
        $code = $created->json('data.code');
        $auction = Auction::where('code', $code)->firstOrFail();
        $this->prepareAuctionForApproval($auction, $this->operator);
        $this->postJson("/api/v1/auctions/{$code}/submit")->assertOk();
        Sanctum::actingAs($this->operator);
        $this->patchJson("/api/v1/auctions/{$code}/configuration", ['rfq_required' => false])->assertOk();
        $this->postJson("/api/v1/auctions/{$code}/approve", ['documents_verified' => true])->assertOk();
        $this->postJson("/api/v1/auctions/{$code}/publish")->assertOk()->assertJsonPath('data.rfq_required', true);
        $this->assertTrue((bool) $auction->fresh()->frozenConfig('rfq_required'));
    }

    public function test_private_auction_channel_requires_authorized_participation(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\AuctionStateChanged::class]);
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'qa-key',
            'broadcasting.connections.reverb.secret' => 'qa-secret',
            'broadcasting.connections.reverb.app_id' => 'qa-app',
        ]);
        require base_path('routes/channels.php');
        Sanctum::actingAs($this->seller);
        $response = $this->postJson('/api/v1/auctions', [
            'title' => 'QA-LIFECYCLE-CHANNEL', 'direction' => 'forward', 'category_id' => $this->category->id,
            'starting_price' => 100, 'reserve_na' => true, 'bid_increment' => 5, 'emd_amount' => 0,
            'status' => 'draft', 'schedule_start' => now()->addMinutes(5)->toIso8601String(),
            'schedule_end' => now()->addMinutes(10)->toIso8601String(),
        ])->assertCreated();
        $code = $response->json('data.code');
        $this->prepareAuctionForApproval(Auction::where('code', $code)->firstOrFail(), $this->operator);
        $this->postJson("/api/v1/auctions/{$code}/submit")->assertOk();
        Sanctum::actingAs($this->operator);
        $this->patchJson("/api/v1/auctions/{$code}/configuration", ['emd_required' => false])->assertOk();
        $this->postJson("/api/v1/auctions/{$code}/approve", ['documents_verified' => true])->assertOk();
        $this->postJson("/api/v1/auctions/{$code}/publish")->assertOk();
        $auth = ['socket_id' => '123.456', 'channel_name' => 'private-auction.'.$code];
        Sanctum::actingAs($this->buyers[0]);
        $this->postJson('/api/v1/broadcasting/auth', $auth)->assertForbidden();
        $this->postJson("/api/v1/auctions/{$code}/terms/accept")->assertOk();
        $this->postJson('/api/v1/broadcasting/auth', $auth)->assertForbidden();
        $this->approveBuyerRfq("/api/v1/auctions/{$code}", $this->buyers[0]);
        Sanctum::actingAs($this->buyers[0]);
        $this->postJson('/api/v1/broadcasting/auth', $auth)->assertOk()->assertJsonStructure(['auth']);
        Sanctum::actingAs($this->buyers[1]);
        $this->postJson('/api/v1/broadcasting/auth', $auth)->assertForbidden();
        Sanctum::actingAs($this->seller);
        $this->postJson('/api/v1/broadcasting/auth', $auth)->assertOk()->assertJsonStructure(['auth']);
    }

    public function test_three_fresh_auction_lifecycles(): void
    {
        $base = now()->startOfMinute();
        $evidence = [];
        Artisan::call('schedule:list');
        $this->assertStringContainsString('auctions:reconcile-schedules', Artisan::output());
        foreach (['expiry', 'manual', 'no_bids'] as $index => $mode) {
            $created = $base->copy()->addMinutes($index * 10);
            $this->travelTo($created);
            $start = $created->copy()->addMinutes(2);
            $end = $created->copy()->addMinutes(5);
            $label = 'QA-LIFECYCLE-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT);
            Sanctum::actingAs($this->seller);
            $createdResponse = $this->postJson('/api/v1/auctions', [
                'title' => $label, 'direction' => 'forward', 'category_id' => $this->category->id,
                'starting_price' => 100, 'reserve_na' => true, 'bid_increment' => 5,
                'emd_amount' => 0, 'status' => 'draft', 'schedule_start' => $start->toIso8601String(),
                'schedule_end' => $end->toIso8601String(),
            ])->assertCreated()->assertJsonPath('data.status', 'draft');
            $code = $createdResponse->json('data.code');
            $baseUrl = "/api/v1/auctions/{$code}";
            $auction = Auction::where('code', $code)->firstOrFail();
            $this->prepareAuctionForApproval($auction, $this->operator);
            $this->postJson("{$baseUrl}/submit")->assertOk()->assertJsonPath('data.status', 'pending_approval');
            Sanctum::actingAs($this->operator);
            // Dedicated QA configuration uses zero EMD and two participants.
            $this->patchJson("{$baseUrl}/configuration", ['emd_required' => false, 'minimum_participants' => 2])->assertOk();
            $this->postJson("{$baseUrl}/approve", ['documents_verified' => true])->assertOk();
            $this->postJson("{$baseUrl}/publish")->assertOk();
            $auction->refresh();
            foreach ($this->buyers as $buyer) {
                Sanctum::actingAs($buyer);
                $this->postJson("{$baseUrl}/terms/accept")->assertOk();
                $this->postJson("{$baseUrl}/bids", ['amount' => 100])->assertStatus(422);
                $this->approveBuyerRfq($baseUrl, $buyer);
            }
            Sanctum::actingAs($this->operator);
            $this->postJson("{$baseUrl}/rfq/benchmark/finalize")->assertOk();
            $this->postJson("{$baseUrl}/go-live")->assertStatus(422);
            $this->assertSame(0, Artisan::call('auctions:reconcile-schedules'));
            $this->assertNotSame('live', $auction->fresh()->status);
            $this->travelTo($start);
            $this->assertSame(0, Artisan::call('auctions:reconcile-schedules'));
            $auction->refresh();
            $this->assertSame('live', $auction->status, json_encode(app(\App\Services\AuctionReadinessService::class)->check($auction, now())));
            $this->assertNotNull($auction->actual_started_at);
            $started = $auction->actual_started_at->toIso8601String();
            $bids = [];
            if ($mode !== 'no_bids') {
                foreach ([[0, 100], [1, 105], [0, 110], [1, 350]] as [$buyerIndex, $amount]) {
                    Sanctum::actingAs($this->buyers[$buyerIndex]);
                    $this->postJson("{$baseUrl}/bids", ['amount' => $amount, 'idempotency_key' => "{$label}-{$amount}"])->assertCreated();
                    $bids[] = ['buyer_id' => $this->buyers[$buyerIndex]->id, 'amount' => $amount];
                }
                Sanctum::actingAs($this->seller);
                $this->postJson("{$baseUrl}/close")->assertForbidden();
                Sanctum::actingAs($this->buyers[0]);
                $this->postJson("{$baseUrl}/close")->assertForbidden();
            }
            if ($mode === 'manual') {
                $this->travelTo($start->copy()->addMinute());
                Sanctum::actingAs($this->operator);
                $this->postJson("{$baseUrl}/close")->assertOk();
            } else {
                $this->travelTo($end);
                $this->assertSame(0, Artisan::call('auctions:reconcile-schedules'));
            }
            $auction->refresh();
            $this->assertSame('closed', $auction->status);
            $result = AuctionResult::where('auction_id', $auction->id)->sole();
            $this->assertSame($mode === 'no_bids' ? 'no_bids' : 'provisional_winner', $result->status);
            $this->assertEquals($mode === 'no_bids' ? null : $this->buyers[1]->vendor_id, $result->winner_vendor_id);
            $this->assertEquals($mode === 'no_bids' ? null : 350, $result->final_value);
            $before = Bid::where('auction_id', $auction->id)->count();
            $ledgerBefore = SettlementLedgerEntry::where('auction_id', $auction->id)->count();
            foreach ($this->buyers as $buyer) {
                Sanctum::actingAs($buyer);
                $this->postJson("{$baseUrl}/bids", ['amount' => 355])->assertStatus(422);
            }
            Sanctum::actingAs($this->operator);
            $this->postJson("{$baseUrl}/close")->assertStatus(422);
            $this->postJson("{$baseUrl}/go-live")->assertStatus(422);
            $this->postJson("{$baseUrl}/reject", ['comment' => 'QA'])->assertStatus(422);
            $this->postJson("{$baseUrl}/send-back", ['comment' => 'QA'])->assertStatus(422);
            Artisan::call('auctions:reconcile-schedules');
            $this->assertSame($before, Bid::where('auction_id', $auction->id)->count());
            $this->assertSame(1, AuctionResult::where('auction_id', $auction->id)->count());
            $this->assertSame($ledgerBefore, SettlementLedgerEntry::where('auction_id', $auction->id)->count());
            $this->assertSame('closed', $auction->fresh()->status);
            $evidence[] = ['label' => $label, 'code' => $code, 'mode' => $mode,
                'created_at' => $auction->created_at->toIso8601String(), 'approved_at' => $auction->approved_at?->toIso8601String(),
                'scheduled_start' => $start->toIso8601String(), 'actual_start' => $started,
                'scheduled_end' => $end->toIso8601String(), 'closed_at' => $auction->closed_at->toIso8601String(),
                'bids' => $bids, 'winner_vendor_id' => $result->winner_vendor_id, 'final_value' => $result->final_value,
                'result_status' => $result->status, 'ledger_entries' => $ledgerBefore];
        }
        $this->assertCount(3, array_unique(array_column($evidence, 'code')));
        if (getenv('QA_LIFECYCLE_EVIDENCE')) {
            fwrite(STDOUT, "\nLIFECYCLE_EVIDENCE ".json_encode($evidence, JSON_UNESCAPED_SLASHES)."\n");
        }
        $this->travelBack();
    }
}
