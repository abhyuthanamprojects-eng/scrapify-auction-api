<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Services\AuctionBidRanking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuctionBidRankingTest extends TestCase
{
    use RefreshDatabase;

    public function test_large_event_ranks_companies_once_and_counts_all_bids(): void
    {
        $auction = Auction::create(['title' => 'Large QA event', 'company' => 'QA',
            'direction' => 'forward', 'status' => 'live']);
        $now = now()->toDateTimeString();
        foreach (array_chunk(range(1, 2000), 100) as $chunk) {
            DB::table('vendors')->insert(array_map(fn ($i) => [
                'code' => 'QA-V-'.$i, 'company_name' => 'QA '.$i, 'contact_name' => 'QA',
                'email' => "qa{$i}@example.test", 'phone' => '9999999999', 'status' => 'approved',
                'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
        $vendors = DB::table('vendors')->where('code', 'like', 'QA-V-%')->orderBy('id')->pluck('id');
        foreach ($vendors->chunk(100) as $chunk) {
            DB::table('bids')->insert($chunk->map(fn ($id, $i) => [
                'auction_id' => $auction->id, 'vendor_id' => $id, 'vendor_name' => 'QA',
                'amount' => $id + 100, 'created_at' => $now, 'updated_at' => $now,
            ])->values()->all());
        }
        DB::table('bids')->insert([
            'auction_id' => $auction->id, 'vendor_id' => $vendors->last(), 'vendor_name' => 'QA',
            'amount' => 99999, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->getJson("/api/v1/auctions/{$auction->code}/live-state")->assertOk()
            ->assertJsonPath('participant_count', 2000)
            ->assertJsonPath('bid_count', 2001)
            ->assertJsonPath('total_bids', 2001)
            ->assertJsonPath('ranking.0.amount_inr', 99999)
            ->assertJsonCount(3, 'ranking');

        $service = app(AuctionBidRanking::class);
        $query = $service->query($auction, null);
        $this->assertSame(2000, (clone $query)->count());
        $last = (clone $query)->where('vendor_id', $vendors->first())->first();
        $this->assertSame(2000, $service->rank($query, $last, false));
    }

    public function test_reverse_ranking_uses_lowest_bid_and_earliest_tie(): void
    {
        $auction = Auction::create(['title' => 'Reverse QA', 'company' => 'QA',
            'direction' => 'reverse', 'status' => 'live']);
        $ids = [];
        foreach (range(1, 3) as $i) {
            $ids[] = DB::table('vendors')->insertGetId([
                'code' => 'R-'.$i, 'company_name' => 'QA', 'contact_name' => 'QA',
                'email' => "r{$i}@example.test", 'phone' => '9999999999',
            ]);
        }
        foreach ([[$ids[0], 90], [$ids[1], 90], [$ids[0], 80], [$ids[2], 80]] as [$id, $amount]) {
            DB::table('bids')->insert(['auction_id' => $auction->id, 'vendor_id' => $id,
                'vendor_name' => 'QA', 'amount' => $amount, 'created_at' => now(), 'updated_at' => now()]);
        }
        $service = app(AuctionBidRanking::class);
        $query = $service->query($auction, null);
        $this->assertSame([$ids[0], $ids[2], $ids[1]], $query->pluck('vendor_id')->all());
        $this->assertSame(2, $service->rank($query, (clone $query)->where('vendor_id', $ids[2])->first(), true));
    }
}
