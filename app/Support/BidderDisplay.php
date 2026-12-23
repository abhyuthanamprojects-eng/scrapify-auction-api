<?php

namespace App\Support;

use App\Models\Auction;
use App\Models\Bid;
use App\Services\AuctionEligibilityService;
use Illuminate\Http\Request;

final class BidderDisplay
{
    /** Company names are available only to eligible buyers in this auction. */
    public static function forBid(Request $request, Bid $bid, ?Auction $auction): array
    {
        $viewer = $request->user('sanctum');
        if (! $viewer || ! $viewer->hasRole('buyer') || $viewer->status !== 'active'
            || ! $viewer->currentAccessToken()?->can('public:web') || ! $viewer->vendor) {
            return ['is_mine' => false, 'bidder_display_name' => null];
        }

        $mine = (int) $viewer->vendor_id === (int) $bid->vendor_id;
        if ($mine) {
            return ['is_mine' => true, 'bidder_display_name' => null];
        }

        // Privacy applies to all other buyers, including eligible participants.
        if (! $auction || (bool) $auction->frozenConfig('bidder_privacy', data_get($auction->config_draft, 'bidder_privacy', false))) {
            return ['is_mine' => false, 'bidder_display_name' => null];
        }

        $key = 'bidder_name_access_'.$bid->auction_id;
        $allowed = $request->attributes->get($key);
        if ($allowed === null) {
            $allowed = $auction && in_array($auction->status, ['live', 'extended', 'paused', 'closed'], true)
                && ($auction->current_terms_version_id
                    ? app(AuctionEligibilityService::class)->eligible($auction, $viewer->vendor)
                    : $viewer->vendor->canBid() && $auction->emdTransactions()
                        ->where('vendor_id', $viewer->vendor_id)->where('status', 'locked')->exists());
            // A completed participant can still review the history after EMD release.
            if (! $allowed && $auction?->status === 'closed' && $viewer->vendor->canBid()) {
                $allowed = $auction->bids()->where('vendor_id', $viewer->vendor_id)->exists();
            }
            $request->attributes->set($key, (bool) $allowed);
        }

        return [
            'is_mine' => false,
            'bidder_display_name' => $allowed ? $bid->vendor?->company_name : null,
        ];
    }
}
