<?php

use Illuminate\Support\Facades\Broadcast;
use App\Models\Auction;
use App\Models\User;
use App\Services\AuctionEligibilityService;

Broadcast::channel('auction.{code}', function (User $user, string $code): bool {
    if ($user->status !== 'active') return false;
    $auction = Auction::where('code', $code)->first();
    if (! $auction) return false;
    if ($user->isAdmin() && $user->hasPermission('auction.live.view')) return true;
    if ($user->hasRole('seller')) {
        return (int) $auction->submitted_by === (int) $user->id
            || ($user->organization_id !== null && $auction->organization_id === $user->organization_id);
    }
    return $user->hasRole('buyer') && $user->vendor
        && app(AuctionEligibilityService::class)->isParticipant($auction, $user->vendor)
        && app(AuctionEligibilityService::class)->eligible($auction, $user->vendor);
}, ['guards' => ['sanctum']]);

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});
