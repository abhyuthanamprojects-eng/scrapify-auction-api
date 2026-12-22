<?php

namespace App\Console\Commands;

use App\Models\Auction;
use App\Services\AuctionScheduleService;
use Illuminate\Console\Command;

class ReconcileAuctionSchedules extends Command
{
    protected $signature = 'auctions:reconcile-schedules {--dry-run : Report due auctions without changing them}';
    protected $description = 'Start, close, or flag auctions whose scheduled windows have elapsed.';

    public function handle(AuctionScheduleService $scheduler): int
    {
        $now = now();
        $query = Auction::query()
            ->whereIn('status', ['approved', 'published', 'pending_readiness', 'needs_action', 'live', 'extended', 'paused'])
            ->where(function ($q) use ($now) {
                $q->whereNotNull('schedule_end')->where('schedule_end', '<=', $now)
                    ->orWhere(fn ($due) => $due->whereNotNull('schedule_start')->where('schedule_start', '<=', $now));
            });

        $count = 0;
        $query->orderBy('id')->chunkById(100, function ($auctions) use ($scheduler, &$count): void {
            foreach ($auctions as $auction) {
                $count++;
                if (! $this->option('dry-run')) {
                    $scheduler->reconcile($auction);
                }
            }
        });

        $this->info(($this->option('dry-run') ? 'Found ' : 'Reconciled ').$count.' due auction(s).');
        return self::SUCCESS;
    }
}
