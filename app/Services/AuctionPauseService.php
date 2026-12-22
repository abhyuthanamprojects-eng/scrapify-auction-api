<?php

namespace App\Services;

use App\Events\AuctionStateChanged;
use App\Models\Auction;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

final class AuctionPauseService
{
    private function authorize(Auction $auction, User $user): void
    {
        $owner = $user->tokenCan('public:web') && $user->hasRole('seller') && ((int) $auction->submitted_by === (int) $user->id
            || ($user->organization_id !== null && (int) $auction->organization_id === (int) $user->organization_id));
        $staff = $user->isAdmin() && $user->tokenCan('admin:panel') && ($user->hasPermission('auctions.approve') || $user->hasPermission('auction.live.start'));
        abort_unless($user->status === 'active' && ($owner || $staff), 403, 'Only the auction seller or authorized staff can manage pauses.');
    }

    public function pause(Auction $auction, User $user, string $reason, string $message, ?CarbonInterface $resumeAt): Auction
    {
        return DB::transaction(function () use ($auction, $user, $reason, $message, $resumeAt) {
            $auction = Auction::whereKey($auction->id)->lockForUpdate()->firstOrFail();
            $this->authorize($auction, $user);
            $now = now();
            abort_unless($auction->status === 'live', 422, 'Only a live auction can be paused.');
            abort_if(($auction->schedule_end && $auction->schedule_end->lte($now)) || ($auction->hardDeadline() && $auction->hardDeadline()->lte($now)), 422, 'Auction has ended.');
            $slot = $auction->slots()->where('status', 'active')->lockForUpdate()->first();
            abort_if(! $slot || $slot->cutoff_at->lte($now), 422, 'The bidding slot has ended.');
            abort_if($resumeAt && $resumeAt->lte($now), 422, 'Resume time must be in the future.');
            $auction->update(['status' => 'paused', 'paused_at' => $now, 'resume_at' => $resumeAt,
                'pause_reason' => $reason, 'pause_message' => $message, 'paused_by' => $user->id]);
            AuditLogger::writeFor($user, 'AUCTION_PAUSED', 'auction', (string) $auction->id, [
                'reason' => $reason, 'message' => $message, 'resume_at' => $resumeAt?->toIso8601String(), 'paused_at' => $now->toIso8601String()]);
            AuctionStateChanged::dispatch($auction->fresh(), 'paused');
            return $auction->fresh();
        });
    }

    public function resume(Auction $auction, User $user): Auction
    {
        return DB::transaction(function () use ($auction, $user) {
            $auction = Auction::whereKey($auction->id)->lockForUpdate()->firstOrFail();
            $this->authorize($auction, $user);
            abort_unless($auction->status === 'paused', 422, 'Auction is not paused.');
            $at = $auction->resume_at && $auction->resume_at->lt(now()) ? $auction->resume_at : now();
            return $this->resumeLocked($auction, $at, $user);
        });
    }

    /** The caller holds the auction row lock. A delayed scheduler uses the scheduled instant. */
    public function resumeLocked(Auction $auction, CarbonInterface $at, ?User $user = null): Auction
    {
        abort_unless($auction->status === 'paused' && $auction->paused_at, 422, 'Pause timing is unavailable.');
        $seconds = max(0, $at->getTimestamp() - $auction->paused_at->getTimestamp());
        $auction->slots()->where('status', 'active')->lockForUpdate()->get()->each(function ($slot) use ($seconds) {
            $slot->update(['ends_at' => $slot->ends_at->copy()->addSeconds($seconds),
                'cutoff_at' => $slot->cutoff_at->copy()->addSeconds($seconds)]);
        });
        $auction->update(['status' => 'live', 'schedule_end' => $auction->schedule_end?->copy()->addSeconds($seconds),
            'paused_seconds' => (int) $auction->paused_seconds + $seconds,
            'paused_at' => null, 'resume_at' => null, 'pause_message' => null, 'pause_reason' => null, 'paused_by' => null]);
        $meta = ['resumed_at' => $at->toIso8601String(), 'pause_seconds' => $seconds];
        if ($user) AuditLogger::writeFor($user, 'AUCTION_RESUMED', 'auction', (string) $auction->id, $meta);
        else AuditLogger::writeSystem('AUCTION_RESUMED', 'auction', (string) $auction->id, $meta);
        AuctionStateChanged::dispatch($auction->fresh(), 'resumed');
        return $auction->fresh();
    }
}
