<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Bid;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BidderAliasTest extends TestCase
{
    use RefreshDatabase;

    private function vendor(string $name): Vendor
    {
        return Vendor::create([
            'company_name' => $name, 'contact_name' => 'QA Contact',
            'email' => str_replace(' ', '.', strtolower($name)).'@example.test',
            'phone' => '9999999999', 'status' => 'approved',
        ]);
    }

    public function test_aliases_follow_participants_across_bids_and_pages_without_revealing_identity(): void
    {
        $auction = Auction::create([
            'title' => 'Alias test', 'company' => 'QA', 'direction' => 'forward', 'status' => 'live',
        ]);
        $first = $this->vendor('First QA vendor');
        $second = $this->vendor('Second QA vendor');

        foreach ([[$first, 100], [$second, 105], [$first, 110]] as [$vendor, $amount]) {
            Bid::create([
                'auction_id' => $auction->id, 'vendor_id' => $vendor->id,
                'vendor_name' => $vendor->company_name, 'amount' => $amount,
            ]);
        }

        $url = "/api/v1/auctions/{$auction->code}/bids";
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.0.bidder_alias', 'Bidder 1')
            ->assertJsonPath('data.1.bidder_alias', 'Bidder 2')
            ->assertJsonPath('data.2.bidder_alias', 'Bidder 1')
            ->assertJsonPath('data.0.vendor_id', null)
            ->assertJsonPath('data.0.vendor_name', 'Participant');

        $this->getJson($url.'?per_page=1&page=3')->assertOk()
            ->assertJsonPath('data.0.bidder_alias', 'Bidder 1');
    }

    public function test_alias_numbers_are_scoped_to_each_auction(): void
    {
        $first = $this->vendor('First QA vendor');
        $second = $this->vendor('Second QA vendor');
        $a = Auction::create(['title' => 'A', 'company' => 'QA', 'direction' => 'forward', 'status' => 'live']);
        $b = Auction::create(['title' => 'B', 'company' => 'QA', 'direction' => 'reverse', 'status' => 'live']);

        foreach ([[$a, $first], [$a, $second], [$b, $second]] as [$auction, $vendor]) {
            Bid::create(['auction_id' => $auction->id, 'vendor_id' => $vendor->id,
                'vendor_name' => $vendor->company_name, 'amount' => 100]);
        }

        $this->getJson("/api/v1/auctions/{$b->code}/bids")->assertOk()
            ->assertJsonPath('data.0.bidder_alias', 'Bidder 1');
        $this->getJson("/api/v1/auctions/{$a->code}/bids")->assertOk()
            ->assertJsonPath('data.0.bidder_alias', 'Bidder 2');
    }
}
