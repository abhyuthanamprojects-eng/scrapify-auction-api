<?php

namespace App\Services;

use App\Events\AuctionStateChanged;
use App\Models\Auction;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class AuctionScheduleService
{
    private const SCHEDULED_STATUSES = ['approved', 'published', 'pending_readiness', 'needs_action', 'live', 'extended', 'paused'];

    public function __construct(
        private readonly AuctionResultService $results,
        private readonly EmdService $emd,
    ) {
    }

    /**
     * Reconcile one auction against the server UTC clock. This is idempotent
     * and safe to call from both the scheduler and read paths.
     */
    public function reconcile(Auction $auction, ?CarbonInterface $clock = null): Auction
    {
        $now = $clock ?? now();
        [$updated, $originalStatus] = DB::transaction(function () use ($auction, $now): array {
            $locked = Auction::whereKey($auction->id)->lockForUpdate()->firstOrFail();
            $originalStatus = $locked->status;

            if (! in_array($locked->status, self::SCHEDULED_STATUSES, true)) {
                return [$locked, $originalStatus];
            }

            if ($locked->status === 'paused') {
                if (! $locked->resume_at || ! $locked->paused_at || $now->lt($locked->resume_at)) {
                    return [$locked, $originalStatus];
                }
                $locked = app(AuctionPauseService::class)->resumeLocked($locked, $locked->resume_at);
            }

            $effectiveEnd = $locked->schedule_end;
            if ($locked->actual_started_at) {
                $hardEnd = $locked->hardDeadline();
                $effectiveEnd = $effectiveEnd && $effectiveEnd->lessThan($hardEnd) ? $effectiveEnd : $hardEnd;
            }
            if ($effectiveEnd && $now->greaterThanOrEqualTo($effectiveEnd)) {
                return [$this->closeExpired($locked, $now), $originalStatus];
            }

            if ($locked->schedule_start && $now->greaterThanOrEqualTo($locked->schedule_start)
                && in_array($locked->status, ['approved', 'published', 'pending_readiness'], true)) {
                // Publication freezes the terms and configuration used by bidding.
                if (! $locked->published_at || ! app(AuctionReadinessService::class)->check($locked, $now)['ready']) {
                    $locked->update([
                        'status' => 'needs_action',
                        'review_comment' => 'Scheduled start was reached but auction readiness checks were not satisfied.',
                    ]);
                    return [$locked->fresh(), $originalStatus];
                }

                $start = $locked->schedule_start->copy();
                $duration = (int) $locked->frozenConfig('initial_slot_minutes', GeneralSettings::int('initial_slot_minutes', 30));
                $hardEnd = $start->copy()->addMinutes((int) $locked->frozenConfig('maximum_auction_duration_minutes', GeneralSettings::int('maximum_auction_duration_minutes', 120)));
                $slotEnd = min($start->copy()->addMinutes($duration)->getTimestamp(), $hardEnd->getTimestamp(), $locked->schedule_end?->getTimestamp() ?? PHP_INT_MAX);
                $slotEnd = $start->copy()->setTimestamp($slotEnd);

                if ($hardEnd->lessThanOrEqualTo($now)) {
                    return [$this->closeExpired($locked, $now), $originalStatus];
                }
                if ($slotEnd->lessThanOrEqualTo($now)) {
                    $locked->update(['status' => 'needs_action',
                        'review_comment' => 'The initial bidding slot elapsed before the scheduler could start it.']);
                    return [$locked->fresh(), $originalStatus];
                }

                $locked->slots()->firstOrCreate(
                    ['sequence' => 1],
                    [
                        'type' => 'initial',
                        'starts_at' => $start,
                        'ends_at' => $slotEnd,
                        'cutoff_at' => $slotEnd->copy()->subMilliseconds((int) $locked->frozenConfig('bid_cutoff_ms', 500)),
                        'status' => $slotEnd->lessThanOrEqualTo($now) ? 'closed' : 'active',
                        'closed_at' => $slotEnd->lessThanOrEqualTo($now) ? $slotEnd : null,
                        'close_reason' => $slotEnd->lessThanOrEqualTo($now) ? 'TIME_ELAPSED' : null,
                    ],
                );
                $locked->update(['status' => 'live', 'actual_started_at' => $now]);
            }

            return [$locked->fresh(['slots']), $originalStatus];
        });

        if ($updated->status !== $originalStatus) {
            $action = match ($updated->status) {
                'live' => 'AUCTION_STARTED_BY_SCHEDULE',
                'closed' => 'AUCTION_CLOSED_BY_SCHEDULE',
                'needs_action' => 'AUCTION_SCHEDULE_NEEDS_ACTION',
                default => 'AUCTION_STATUS_RECONCILED',
            };
            AuditLogger::writeSystem($action, 'auction', (string) $updated->id, [
                'auction_code' => $updated->code,
                'old_status' => $originalStatus,
                'new_status' => $updated->status,
                'reason' => 'Server schedule reconciliation',
                'reconciled_at' => now()->toIso8601String(),
            ]);
            AuctionStateChanged::dispatch($updated, 'schedule_reconciled');
        }

        return $updated;
    }

    /** Return a defensive read status when the scheduler has not run yet. */
    public function effectiveStatus(Auction $auction, ?CarbonInterface $clock = null): string
    {
        $status = (string) $auction->status;
        if (! in_array($status, self::SCHEDULED_STATUSES, true)) {
            return $status;
        }
        if ($status === 'paused') return 'paused';

        $now = $clock ?? now();
        $end = $auction->schedule_end;
        if ($auction->actual_started_at) {
            $hardEnd = $auction->hardDeadline();
            $end = $end && $end->lessThan($hardEnd) ? $end : $hardEnd;
        }
        if ($end && $now->greaterThanOrEqualTo($end)) {
            return 'closed';
        }
        if (! $end && $auction->schedule_start && in_array($status, ['approved', 'published'], true)) {
            $defaultEnd = $auction->schedule_start->copy()->addMinutes((int) $auction->frozenConfig('maximum_auction_duration_minutes', GeneralSettings::int('maximum_auction_duration_minutes', 120)));
            if ($now->greaterThanOrEqualTo($defaultEnd)) {
                return 'closed';
            }
        }

        if ($auction->schedule_start && $now->greaterThanOrEqualTo($auction->schedule_start)
            && in_array($status, ['approved', 'published'], true)) {
            return 'needs_action';
        }

        return $status;
    }

    private function closeExpired(Auction $auction, CarbonInterface $now): Auction
    {
        if (! $auction->actual_started_at) {
            $auction->update([
                'status' => 'closed', 'closed_at' => $now, 'final_price' => null,
                'winner_vendor_id' => null, 'winner_name' => null,
                'review_comment' => 'Scheduled window elapsed before the auction started.',
            ]);
            return $auction->fresh();
        }
        return app(AuctionClosureService::class)->close($auction,
            'Auction closed automatically when its scheduled end elapsed.', 'SCHEDULE_EXPIRED', $now);
    }
}
