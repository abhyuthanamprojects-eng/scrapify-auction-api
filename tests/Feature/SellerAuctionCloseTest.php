<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SellerAuctionCloseTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_owning_seller_can_close_a_live_auction(): void
    {
        $seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $other = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $buyer = User::factory()->create(['role' => 'buyer', 'status' => 'active']);
        $auction = Auction::create([
            'title' => 'Seller close test', 'company' => 'QA', 'direction' => 'forward',
            'status' => 'live', 'submitted_by' => $seller->id,
            'actual_started_at' => now()->subMinute(), 'schedule_end' => now()->addHour(),
        ]);
        $url = "/api/v1/auctions/{$auction->code}/seller-close";
        foreach ([$other, $buyer] as $user) {
            auth()->forgetGuards();
            $this->withToken($user->createToken('qa', ['public:web'])->plainTextToken)
                ->postJson($url, ['reason' => 'QA close'])->assertForbidden();
        }
        $this->assertSame('live', $auction->fresh()->status);

        auth()->forgetGuards();
        $this->withToken($seller->createToken('qa', ['public:web'])->plainTextToken);
        $this->postJson($url, [])->assertUnprocessable();
        $this->postJson($url, ['reason' => 'QA close'])->assertOk();
        $this->assertSame('closed', $auction->fresh()->status);
        $this->assertDatabaseHas('auction_results', ['auction_id' => $auction->id, 'close_reason' => 'SELLER_CLOSE']);
        $this->postJson($url, ['reason' => 'Repeat'])->assertUnprocessable();
    }
}
