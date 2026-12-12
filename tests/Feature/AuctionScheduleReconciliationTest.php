<?php

namespace Tests\Feature;

use App\Models\Auction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AuctionScheduleReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_scheduled_auction_is_closed_and_audited(): void
    {
        $auction = $this->auction([
            'status' => 'published',
            'schedule_start' => now()->subDays(2),
            'schedule_end' => now()->subHour(),
        ]);

        Artisan::call('auctions:reconcile-schedules');

        $this->assertDatabaseHas('auctions', [
            'id' => $auction->id,
            'status' => 'closed',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'AUCTION_CLOSED_BY_SCHEDULE',
            'entity_type' => 'auction',
            'entity_id' => (string) $auction->id,
        ]);
    }

    public function test_resource_defensively_reports_past_scheduled_auction_as_closed(): void
    {
        $auction = $this->auction([
            'status' => 'published',
            'schedule_start' => now()->subDays(2),
            'schedule_end' => now()->subMinute(),
        ]);

        $this->getJson('/api/v1/auctions/'.$auction->code)
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');
    }

    private function auction(array $overrides = []): Auction
    {
        return Auction::create(array_merge([
            'code' => 'AUC-'.Carbon::now()->format('Y').'-'.fake()->unique()->numerify('####'),
            'title' => 'Scheduled test auction',
            'company' => 'Scrapify Test Company',
            'status' => 'draft',
            'direction' => 'forward',
            'lot_type' => 'single',
            'uom' => 'MT',
            'bid_increment' => 1000,
            'emd_amount' => 0,
            'reserve_na' => true,
        ], $overrides));
    }
}
