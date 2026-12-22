<?php

namespace App\Services;

use App\Models\Auction;
use App\Models\AuctionSlot;
use App\Models\Bid;
use Illuminate\Database\Eloquent\Builder;

final class AuctionBidRanking
{
    /** One best bid per vendor, with earlier bids winning equal-price ties. */
    public function query(Auction $auction, ?AuctionSlot $slot): Builder
    {
        $direction = $auction->isReverse() ? 'ASC' : 'DESC';
        $bids = $auction->bids()->getQuery()->select('bids.*')
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY vendor_id ORDER BY amount {$direction}, created_at ASC, id ASC) AS buyer_position");
        if ($slot) {
            $bids->where('slot_id', $slot->id);
        }

        return Bid::query()->fromSub($bids->toBase(), 'ranked_bids')
            ->where('buyer_position', 1)
            ->orderBy('amount', strtolower($direction))
            ->orderBy('created_at')->orderBy('id');
    }

    public function rank(Builder $query, Bid $bid, bool $reverse): int
    {
        $better = clone $query;
        $better->reorder()->where(function ($q) use ($bid, $reverse) {
            $q->where('amount', $reverse ? '<' : '>', $bid->amount)
                ->orWhere(function ($tie) use ($bid) {
                    $tie->where('amount', $bid->amount)
                        ->where(function ($earlier) use ($bid) {
                            $earlier->where('created_at', '<', $bid->created_at)
                                ->orWhere(function ($same) use ($bid) {
                                    $same->where('created_at', $bid->created_at)->where('id', '<', $bid->id);
                                });
                        });
                });
        });

        return 1 + $better->count();
    }
}
