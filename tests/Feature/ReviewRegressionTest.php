<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\DisputeController;
use App\Models\{Auction, Bid, Dispute, Lot, Order, User, Vendor};
use App\Services\{AuctionReadinessService, AuctionScheduleService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, Mail};
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ReviewRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function vendor(): Vendor
    {
        $user = User::factory()->create(['role' => 'buyer', 'status' => 'active']);
        $vendor = Vendor::create(['user_id' => $user->id, 'company_name' => 'Review company', 'contact_name' => $user->name,
            'email' => $user->email, 'phone' => '9876543210', 'status' => 'approved']);
        $user->update(['vendor_id' => $vendor->id]);
        return $vendor->fresh('user');
    }

    private function auction(array $overrides = []): Auction
    {
        return Auction::create(array_merge(['title' => 'Review auction', 'company' => 'Review company', 'direction' => 'forward',
            'lot_type' => 'single', 'status' => 'draft', 'uom' => 'MT', 'bid_increment' => 10, 'emd_amount' => 0, 'reserve_na' => true], $overrides));
    }

    public function test_internal_auction_manager_can_create_without_vendor_profile(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'procurement_manager', 'status' => 'active']));
        $this->postJson('/api/v1/auctions', ['title' => 'Own draft', 'status' => 'draft'])->assertCreated()->assertJsonPath('data.status', 'draft');
    }

    public function test_claim_cannot_link_another_vendors_order_or_private_auction(): void
    {
        $owner = $this->vendor();
        $other = $this->vendor();
        $auction = $this->auction(['submitted_by' => $other->user_id]);
        $order = Order::create(['auction_id' => $auction->id, 'vendor_id' => $other->id, 'user_id' => $other->user_id,
            'winning_amount' => 1000, 'total_amount' => 1000, 'balance_due' => 1000]);
        Sanctum::actingAs($owner->user);
        $body = ['title' => 'Review claim', 'description' => 'Wrong delivery', 'category' => 'Quality'];
        $this->postJson('/api/v1/disputes', $body + ['order_id' => $order->code])->assertUnprocessable();
        $this->postJson('/api/v1/disputes', $body + ['auction_id' => $auction->code])->assertUnprocessable();
        $this->assertDatabaseCount('disputes', 0);

        $claim = Dispute::create($body + ['vendor_id' => $owner->id, 'order_id' => $order->id, 'auction_id' => $auction->id, 'status' => 'new']);
        $this->getJson('/api/v1/disputes/'.$claim->code)->assertOk()->assertJsonPath('data.order', null)->assertJsonPath('data.auction', null);
    }

    public function test_patch_cannot_skip_submission_readiness(): void
    {
        $seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $auction = $this->auction(['submitted_by' => $seller->id]);
        Sanctum::actingAs($seller);
        $this->patchJson('/api/v1/auctions/'.$auction->code, ['status' => 'pending_approval'])->assertUnprocessable();
        $this->assertSame('draft', $auction->fresh()->status);
    }

    public function test_stale_claim_snapshot_cannot_overwrite_a_closed_or_revoked_claim(): void
    {
        $vendor = $this->vendor();
        $manager = User::factory()->create(['role' => 'warranty_manager']);
        $method = new \ReflectionMethod(DisputeController::class, 'transitionStatus');
        foreach (['closed', 'revoked'] as $status) {
            $claim = Dispute::create(['vendor_id' => $vendor->id, 'category' => 'Quality', 'title' => 'Claim', 'description' => 'Reason', 'status' => 'acknowledged']);
            Dispute::whereKey($claim->id)->update(['status' => $status]);
            try {
                $method->invoke(app(DisputeController::class), $claim, $manager, 'rejected', 'Review decision', 'CLAIM_REJECTED');
                $this->fail('A stale transition overwrote a protected status.');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
            $this->assertSame($status, $claim->fresh()->status);
        }
    }

    public function test_scheduled_start_respects_initial_slot_and_delayed_reconciliation(): void
    {
        $this->app->instance(AuctionReadinessService::class, new class {
            public function check(Auction $auction): array { return ['ready' => true]; }
        });
        $start = now()->startOfMinute();
        foreach ([5, 40] as $delay) {
            $auction = $this->auction(['status' => 'published', 'published_at' => $start, 'schedule_start' => $start, 'schedule_end' => $start->copy()->addMinutes(120)]);
            app(AuctionScheduleService::class)->reconcile($auction, $start->copy()->addMinutes($delay));
            if ($delay > 30) {
                $this->assertSame('needs_action', $auction->fresh()->status);
                $this->assertSame(0, $auction->slots()->count());
                continue;
            }
            $slot = $auction->slots()->firstOrFail();
            $this->assertTrue($slot->ends_at->equalTo($start->copy()->addMinutes(30)));
            $this->assertSame($delay > 30 ? 'closed' : 'active', $slot->status);
            $this->assertSame('live', $auction->fresh()->status);
        }
    }

    public function test_scheduled_close_persists_summary_and_lot_winner(): void
    {
        $vendor = $this->vendor();
        $auction = $this->auction(['status' => 'live', 'schedule_start' => now()->subHours(2), 'actual_started_at' => now()->subHours(2), 'schedule_end' => now()->subMinute()]);
        $lot = $auction->lots()->create(['code' => $auction->code.'-L1', 'name' => 'Test lot', 'quantity' => '1', 'uom' => 'MT', 'status' => 'live']);
        Bid::create(['auction_id' => $auction->id, 'lot_id' => $lot->id, 'vendor_id' => $vendor->id, 'user_id' => $vendor->user_id, 'vendor_name' => $vendor->company_name, 'amount' => 1250]);
        app(AuctionScheduleService::class)->reconcile($auction);
        $this->assertDatabaseHas('auctions', ['id' => $auction->id, 'status' => 'closed', 'final_price' => 1250, 'winner_vendor_id' => $vendor->id]);
        $this->assertDatabaseHas('lots', ['id' => $lot->id, 'status' => 'closed', 'final_price' => 1250, 'winner_vendor_id' => $vendor->id]);
        $this->assertDatabaseHas('auction_results', ['auction_id' => $auction->id, 'winner_vendor_id' => $vendor->id]);
    }

    public function test_login_otp_response_and_throttling_do_not_reveal_eligibility(): void
    {
        Mail::fake();
        $this->freezeTime();
        $eligible = User::factory()->create(['role' => 'buyer', 'status' => 'active']);
        $internal = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $expected = null;
        foreach (['request-otp', 'resend-otp'] as $endpoint) {
            foreach ([$eligible->email, $internal->email, 'missing@example.test'] as $identifier) {
                Cache::flush();
                $payload = ['identifier' => $identifier, 'purpose' => 'login'];
                $body = $this->postJson('/api/v1/auth/'.$endpoint, $payload)->assertOk()->json();
                unset($body['destination']);
                $expected ??= $body;
                $this->assertSame($expected, $body);
                $this->postJson('/api/v1/auth/'.$endpoint, $payload)->assertStatus(429);
            }
        }
    }
}
