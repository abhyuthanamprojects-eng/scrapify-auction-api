<?php

namespace App\Support;

use App\Models\Bid;
use Illuminate\Http\Request;

final class BidderAlias
{
    /**
     * Number participants by their first bid in this auction.
     * Keep the mapping independent of response order and pagination.
     */
    public static function forBid(Request $request, Bid $bid): string
    {
        $cacheKey = 'auction_bidder_aliases_'.$bid->auction_id;
        $aliases = $request->attributes->get($cacheKey);

        if ($aliases === null) {
            $vendors = Bid::query()
                ->where('auction_id', $bid->auction_id)
                ->select('vendor_id')
                ->selectRaw('MIN(id) as first_bid_id')
                ->groupBy('vendor_id')
                ->orderBy('first_bid_id')
                ->pluck('vendor_id');

            $aliases = [];
            foreach ($vendors as $index => $vendorId) {
                $aliases[$vendorId] = 'Bidder '.($index + 1);
            }
            $request->attributes->set($cacheKey, $aliases);
        }

        return $aliases[$bid->vendor_id] ?? 'Participant';
    }
}
