<?php

namespace App\Services;

use App\Models\Auction;
use Carbon\CarbonInterface;

final class AuctionReadinessService
{
    public function check(Auction $auction, ?CarbonInterface $scheduledStartClock = null): array
    {
        $minimum = (int) $auction->frozenConfig('minimum_participants', GeneralSettings::int('minimum_participants', 3));
        $eligible = app(AuctionEligibilityService::class)->count($auction);
        $terms = $auction->currentTermsVersion;
        $checks = [
            'status' => in_array($auction->status, ['published', 'approved', 'pending_readiness'], true),
            'config_snapshot' => (bool) $auction->config_snapshot_id,
            'terms_version' => (bool) $auction->current_terms_version_id,
            'terms_snapshot_match' => (bool) ($terms?->rules['config_snapshot_id'] ?? null)
                && (($terms?->rules['config_snapshot_id'] ?? null) === $auction->config_snapshot_id),
            'rfq_finalized' => ! $auction->frozenConfig('rfq_required', false) || (bool) $auction->final_rfq_value,
            'minimum_participants' => $eligible >= $minimum,
            'schedule' => (bool) $auction->schedule_start,
            'schedule_future' => $scheduledStartClock
                ? $auction->schedule_start && $auction->schedule_start->lessThanOrEqualTo($scheduledStartClock)
                    && (! $auction->schedule_end || $auction->schedule_end->greaterThan($scheduledStartClock))
                : ! $auction->schedule_start || $auction->schedule_start->isFuture(),
            'not_cancelled' => $auction->status !== 'cancelled',
        ];
        $messages = [
            'status' => 'Approve the auction before starting it.',
            'config_snapshot' => 'Freeze the auction configuration before starting it.',
            'terms_version' => 'Publish the current terms version before starting it.',
            'terms_snapshot_match' => 'Republish terms so they match the frozen configuration.',
            'rfq_finalized' => 'Complete RFQ review and finalize the benchmark.',
            'minimum_participants' => "At least {$minimum} eligible participants are required.",
            'schedule' => 'Set a scheduled start date and time.',
            'schedule_future' => 'Choose a start date and time in the future.',
            'not_cancelled' => 'Cancelled auctions cannot be started.',
        ];
        $reasons = [];
        foreach ($checks as $key => $ok) if (! $ok) $reasons[] = $messages[$key] ?? strtoupper($key);
        return [
            'ready' => empty($reasons), 'checks' => $checks, 'reasons' => $reasons,
            'eligible_participants' => $eligible, 'minimum_participants' => $minimum,
        ];
    }
}
