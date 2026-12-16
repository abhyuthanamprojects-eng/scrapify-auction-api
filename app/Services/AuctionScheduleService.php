<?php

namespace App\Services;

use App\Events\AuctionStateChanged;
use App\Models\Auction;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class AuctionScheduleService
{
    private const SCHEDULED_STATUSES = ['approved', 'published', 'live', 'extended', 'paused'];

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
        $originalStatus = $auction->status;
        $updated = DB::transaction(function () use ($auction, $now): Auction {
            $locked = Auction::whereKey($auction->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, self::SCHEDULED_STATUSES, true)) {
                return $locked;
            }

            $effectiveEnd = $locked->schedule_end;
            if (! $effectiveEnd && $locked->actual_started_at) {
                $effectiveEnd = $locked->actual_started_at->copy()->addMinutes((int) $locked->frozenConfig('maximum_auction_duration_minutes', GeneralSettings::int('maximum_auction_duration_minutes', 120)));
            }
            if ($effectiveEnd && $now->greaterThanOrEqualTo($effectiveEnd)) {
                return $this->closeExpired($locked, $now);
            }

            if ($locked->schedule_start && $now->greaterThanOrEqualTo($locked->schedule_start)
                && in_array($locked->status, ['approved', 'published'], true)) {
                if (! app(AuctionReadinessService::class)->check($locked)['ready']) {
                    $locked->update([
                        'status' => 'needs_action',
                        'review_comment' => 'Scheduled start was reached but auction readiness checks were not satisfied.',
                    ]);
                    return $locked->fresh();
                }

                $start = $locked->schedule_start->copy();
                $duration = (int) $locked->frozenConfig('initial_slot_minutes', GeneralSettings::int('initial_slot_minutes', 30));
                $hardEnd = $start->copy()->addMinutes((int) $locked->frozenConfig('maximum_auction_duration_minutes', GeneralSettings::int('maximum_auction_duration_minutes', 120)));
                $slotEnd = $locked->schedule_end ? min($hardEnd->getTimestamp(), $locked->schedule_end->getTimestamp()) : $hardEnd->getTimestamp();
                $slotEnd = $start->copy()->setTimestamp($slotEnd);

                if ($slotEnd->lessThanOrEqualTo($now)) {
                    return $this->closeExpired($locked, $now);
                }

                $locked->slots()->firstOrCreate(
                    ['sequence' => 1],
                    [
                        'type' => 'initial',
                        'starts_at' => $start,
                        'ends_at' => $slotEnd,
                        'cutoff_at' => $slotEnd->copy()->subMilliseconds(GeneralSettings::int('bid_cutoff_ms', 500)),
                        'status' => 'active',
                    ],
                );
                $locked->update(['status' => 'live', 'actual_started_at' => $start]);
            }

            return $locked->fresh(['slots']);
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

        $now = $clock ?? now();
        $end = $auction->schedule_end;
        if (! $end && $auction->actual_started_at) {
            $end = $auction->actual_started_at->copy()->addMinutes((int) $auction->frozenConfig('maximum_auction_duration_minutes', GeneralSettings::int('maximum_auction_duration_minutes', 120)));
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
        $auction->slots()->where('status', 'active')->update([
            'status' => 'closed',
            'closed_at' => $now,
            'close_reason' => 'TIME_ELAPSED',
        ]);
        $auction->update([
            'status' => 'closed',
            'closed_at' => $auction->closed_at ?? $now,
            'review_comment' => $auction->review_comment ?: 'Auction closed automatically when its scheduled end elapsed.',
        ]);

        $fresh = $auction->fresh(['slots']);
        if ($fresh->actual_started_at) {
            $this->results->finalize($fresh, 'SCHEDULE_EXPIRED');
        } else {
            $this->emd->releaseLosers($fresh);
        }

        return $fresh->fresh(['slots']);
    }
}
