<?php

namespace App\Services;

use App\Models\Auction;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class AuctionClosureService
{
    public function __construct(private AuctionResultService $results, private EmdService $emd) {}

    public function close(Auction $auction, string $reason, string $resultReason, ?CarbonInterface $clock = null): Auction
    {
        return DB::transaction(function () use ($auction, $reason, $resultReason, $clock): Auction {
            $auction = Auction::whereKey($auction->id)->lockForUpdate()->firstOrFail();
            if ($auction->status === 'closed') {
                return $auction;
            }
            abort_unless(in_array($auction->status, ['live', 'extended', 'paused'], true), 422, 'Only a live auction can be closed.');
            $now = $clock ?? now();
            $winning = $auction->bids()->orderBy('amount', $auction->isReverse() ? 'asc' : 'desc')
                ->orderBy('created_at')->orderBy('id')->first();
            $reserveMet = ! $winning || $auction->isReverse() || $auction->reserve_na
                || (float) $winning->amount >= (float) $auction->reserve_price;

            $auction->slots()->where('status', 'active')->update([
                'status' => 'closed', 'closed_at' => $now, 'close_reason' => $resultReason,
            ]);
            $auction->update([
                'status' => 'closed', 'closed_at' => $auction->closed_at ?? $now,
                'final_price' => $winning?->amount ?? $auction->current_highest,
                'winner_vendor_id' => $reserveMet ? $winning?->vendor_id : null,
                'winner_name' => $reserveMet ? $winning?->vendor_name : null,
                'review_comment' => $reserveMet ? $reason : 'Reserve price not met',
            ]);
            foreach ($auction->lots as $lot) {
                $winner = $lot->bids()->orderBy('amount', $auction->isReverse() ? 'asc' : 'desc')
                    ->orderBy('created_at')->orderBy('id')->first();
                $lot->update(['status' => 'closed', 'final_price' => $winner?->amount, 'winner_vendor_id' => $winner?->vendor_id]);
            }
            if ($auction->actual_started_at) {
                $this->results->finalize($auction, $resultReason);
            } else {
                $this->emd->releaseLosers($auction);
            }
            return $auction->fresh(['lots', 'slots']);
        });
    }
}
