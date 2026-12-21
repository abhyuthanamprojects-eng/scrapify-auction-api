<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuctionListingPerformanceAndCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_and_security_headers(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertOk()
            ->assertJson(['status' => 'ok'])
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_public_vs_authenticated_cache_headers(): void
    {
        foreach ([
            '/api/v1/categories' => ['public', 'max-age=300', 's-maxage=600', 'stale-while-revalidate=120'],
            '/api/v1/auctions' => ['public', 'max-age=10', 's-maxage=30', 'stale-while-revalidate=60'],
        ] as $url => $expected) {
            $response = $this->getJson($url)->assertOk();
            $actual = array_map('trim', explode(',', (string) $response->headers->get('Cache-Control')));
            sort($actual);
            sort($expected);
            $this->assertSame($expected, $actual);
        }

        $user = User::factory()->create(['role' => 'buyer', 'status' => 'active']);
        $token = $user->createToken('web', ['public:web'])->plainTextToken;

        $authResponse = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auctions');

        $authResponse->assertOk();
        $this->assertStringContainsString('private', (string) $authResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $authResponse->headers->get('Cache-Control'));
    }

    public function test_auction_listing_does_not_exhibit_n_plus_one_query_growth(): void
    {
        $category = Category::create(['name' => 'Ferrous', 'slug' => 'ferrous', 'sort_order' => 1]);
        $seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        GeneralSetting::updateOrCreate(['key' => 'auction_edit_lock_hours'], ['value' => '3']);

        for ($i = 1; $i <= 5; $i++) {
            Auction::create([
                'code' => sprintf('PERF-AUC-%02d', $i),
                'title' => "Perf Lot {$i}",
                'company' => 'Scrapify Steel',
                'category_id' => $category->id,
                'status' => 'published',
                'submitted_by' => $seller->id,
                'starting_price' => 10000,
                'bid_increment' => 500,
            ]);
        }

        // Warm caches once before measuring delta with extra auctions
        $this->getJson('/api/v1/auctions')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/auctions')->assertOk();
        $queriesForFive = count(DB::getQueryLog());
        DB::disableQueryLog();

        for ($i = 6; $i <= 15; $i++) {
            Auction::create([
                'code' => sprintf('PERF-AUC-%02d', $i),
                'title' => "Perf Lot {$i}",
                'company' => 'Scrapify Steel',
                'category_id' => $category->id,
                'status' => 'published',
                'submitted_by' => $seller->id,
                'starting_price' => 10000,
                'bid_increment' => 500,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/auctions')->assertOk();
        $queriesForFifteen = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Adding 10 more auctions must not add linear N+1 query overhead
        $this->assertLessThanOrEqual($queriesForFive + 2, $queriesForFifteen);
    }
}
