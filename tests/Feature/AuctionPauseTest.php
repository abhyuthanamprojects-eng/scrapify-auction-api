<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\AuctionSlot;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AuctionScheduleService;
use App\Services\BiddingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AuctionPauseTest extends TestCase
{
    use RefreshDatabase;

    private function auction(): array
    {
        $seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $auction = Auction::create(['title' => 'Pause test', 'company' => 'Scrapify', 'status' => 'live',
            'direction' => 'forward', 'submitted_by' => $seller->id, 'actual_started_at' => now()->subMinute(),
            'schedule_end' => now()->addMinutes(20)]);
        $slot = AuctionSlot::create(['auction_id' => $auction->id, 'sequence' => 1, 'type' => 'initial',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addMinutes(20),
            'cutoff_at' => now()->addMinutes(20)->subSecond(), 'status' => 'active']);
        return [$seller, $auction, $slot];
    }

    public function test_pause_blocks_bids_and_scheduled_resume_preserves_remaining_time(): void
    {
        Carbon::setTestNow(now()->startOfSecond());
        try {
            [$seller, $auction, $slot] = $this->auction();
            $originalEnd = $auction->schedule_end->copy();
            $originalSlotEnd = $slot->ends_at->copy();
            $resumeAt = now()->addDays(2);
            Sanctum::actingAs($seller, ['public:web']);
            $this->postJson("/api/v1/auctions/{$auction->code}/pause", [
                'reason' => 'Office hours', 'message' => 'Resume in two days', 'resume_at' => $resumeAt->toIso8601String(),
            ])->assertOk()->assertJsonPath('data.status', 'paused');
            try {
                app(BiddingService::class)->place($auction->fresh(), new Vendor(), null, 100);
                $this->fail('A paused auction accepted a bid.');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
            $this->assertSame('paused', app(AuctionScheduleService::class)->effectiveStatus($auction->fresh(), $resumeAt->copy()->subSecond()));
            $this->assertFalse($auction->fresh()->schedule_end->equalTo($resumeAt));
            Carbon::setTestNow($resumeAt->copy()->addMinute());
            $resumed = app(AuctionScheduleService::class)->reconcile($auction->fresh());
            $this->assertSame('live', $resumed->status);
            $this->assertTrue($resumed->schedule_end->equalTo($originalEnd->addDays(2)));
            $this->assertTrue($slot->fresh()->ends_at->equalTo($originalSlotEnd->addDays(2)));
            $this->assertSame(172800, $resumed->paused_seconds);
            Carbon::setTestNow($resumed->schedule_end->copy()->addSecond());
            $this->assertSame('closed', app(AuctionScheduleService::class)->reconcile($resumed)->status);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_only_owner_can_pause_and_manual_resume_uses_elapsed_time(): void
    {
        Carbon::setTestNow(now()->startOfSecond());
        try {
            [$seller, $auction, $slot] = $this->auction();
            $other = User::factory()->create(['role' => 'seller', 'status' => 'active']);
            Sanctum::actingAs($other, ['public:web']);
            $payload = ['reason' => 'Break', 'message' => 'Bidding will resume shortly'];
            $this->postJson("/api/v1/auctions/{$auction->code}/pause", $payload)->assertForbidden();
            Sanctum::actingAs($seller, ['public:web']);
            $this->postJson("/api/v1/auctions/{$auction->code}/pause", $payload)->assertOk();
            $this->postJson("/api/v1/auctions/{$auction->code}/pause", $payload)->assertStatus(422);
            Sanctum::actingAs($other, ['public:web']);
            $this->postJson("/api/v1/auctions/{$auction->code}/resume")->assertForbidden();
            Sanctum::actingAs($seller, ['public:web']);
            Carbon::setTestNow(now()->addMinutes(5));
            $this->postJson("/api/v1/auctions/{$auction->code}/resume")->assertOk()->assertJsonPath('data.status', 'live');
            $this->assertSame(300, $auction->fresh()->paused_seconds);
        } finally {
            Carbon::setTestNow();
        }
    }
}
