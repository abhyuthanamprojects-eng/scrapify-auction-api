<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use App\Models\TermsCondition;
use App\Services\GeneralSettings;
use App\Services\AuctionEligibilityService;

/**
 * Field names mirror the admin panel's `Auction` type and the mobile demo's
 * `CreatedAuction` type so both frontends can drop their local stores in
 * favour of this payload without a rename pass.
 */
class AuctionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $private = $user && ($user->hasPermission('auctions.approve') || $this->submitted_by === $user->id);
        $vendor = $user?->vendor;
        $participation = app(AuctionEligibilityService::class)->participationState($this->resource, $vendor);
        $effectiveStatus = app(\App\Services\AuctionScheduleService::class)->effectiveStatus($this->resource);
        $isLive = in_array($effectiveStatus, ['live', 'extended', 'paused'], true);
        $adminTerms = $this->currentTermsVersion?->rules['admin_terms'] ?? null;
        if (! is_array($adminTerms)) {
            $categoryIds = array_values(array_filter([$this->category_id, $this->subcategory_id]));
            $adminTerms = TermsCondition::cachedActive()
                ->filter(fn (TermsCondition $tc) => $tc->type !== 'registration'
                    && ($tc->category_id === null || in_array($tc->category_id, $categoryIds, true)))
                ->values()
                ->toArray();
        }
        $termsAccepted = (bool) ($user && $this->current_terms_version_id
            && $this->termsAcceptances()
                ->where('user_id', $user->id)
                ->where('terms_version_id', $this->current_terms_version_id)
                ->exists());
        $rfqRequired = $this->config_snapshot_id ? (bool) $this->frozenConfig('rfq_required', false) : true;
        $myRfqStatus = $user && $user->hasRole('buyer') && $vendor && $rfqRequired
            ? \App\Models\RfqSubmission::where('auction_id', $this->id)->where('vendor_id', $vendor->id)->latest('version')->value('status')
            : null;
        $rfqEligible = ! $rfqRequired || $myRfqStatus === 'approved';
        $canParticipate = $user && $user->hasRole('buyer') && $vendor && $participation['is_registered']
            && $rfqEligible && app(AuctionEligibilityService::class)->eligible($this->resource, $vendor);
        $emdStatus = $vendor
            ? $this->emdTransactions()->where('vendor_id', $vendor->id)->latest('id')->value('status')
            : null;

        return [
            'id' => $this->code,
            'code' => $this->code,
            'title' => $this->title,
            'company' => $this->company,
            'customer' => [
                'code' => $this->organization?->code,
                'company_name' => $this->company ?: $this->organization?->company_name,
            ],
            'owner' => [
                'id' => $this->submitted_by,
                'name' => $this->submitted_by_name ?: $this->contact_name,
            ],
            'plant' => $this->plant,
            'warehouse' => $this->warehouse,
            'warehouse_details' => $this->warehouse_details,
            'location' => $this->location,
            'description' => $this->description,
            'organization_id' => $this->organization?->code,
            'category' => $this->category?->name,
            'category_id' => $this->category_id,
            'subcategory' => $this->subcategory?->name,
            'subcategory_id' => $this->subcategory_id,
            'template_id' => $this->template_id,
            'template_code' => $this->template?->template_code,
            'template_version' => $this->template_version,
            'submission_version' => $this->submission_version,
            'lot_type' => $this->lot_type,
            'direction' => $this->direction,
            'material_type' => $this->material_type,
            'quantity' => $this->quantity,
            'uom' => $this->uom,
            'reserve_price_inr' => $this->reserve_price !== null ? (float) $this->reserve_price : null,
            'reserve_na' => $this->reserve_na,
            'starting_price_inr' => $this->starting_price !== null ? (float) $this->starting_price : null,
            'bid_increment_inr' => (float) $this->bid_increment,
            'emd_amount_inr' => (float) $this->emd_amount,
            'emd_required' => (bool) $this->frozenConfig('emd_required', true),
            'emd_percentage' => $this->reserve_price > 0
                ? round(((float) $this->emd_amount / (float) $this->reserve_price) * 100, 1)
                : 0,
            'anti_snipe_minutes' => (int) $this->frozenConfig(
                'continuation_slot_minutes',
                GeneralSettings::int('continuation_slot_minutes', 2),
            ),
            'rfq_required' => $rfqRequired,
            'my_rfq_status' => $myRfqStatus,
            'bidder_privacy' => (bool) $this->frozenConfig('bidder_privacy', data_get($this->config_draft, 'bidder_privacy', false)),
            'bid_extension_minutes' => $this->frozenConfig('bid_extension_minutes', data_get($this->config_draft, 'bid_extension_minutes')),
            'current_highest_inr' => $this->current_highest !== null ? (float) $this->current_highest : null,
            'bidders' => $this->bidders_count,
            'status' => $effectiveStatus,
            'pause_message' => $this->pause_message,
            'paused_at' => $this->paused_at?->toIso8601String(),
            'resume_at' => $this->resume_at?->toIso8601String(),
            'submitted_by' => $this->submitted_by_name,
            'owner_user_id' => $this->submitted_by,
            'seller_workspace_access' => (bool) ($user && $user->hasRole('seller') && (
                (int) $this->submitted_by === (int) $user->id ||
                ($user->organization_id !== null && (int) $this->organization_id === (int) $user->organization_id)
            )),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'schedule_start' => $this->schedule_start?->toIso8601String(),
            'registration_end' => $participation['registration_end'],
            'registration_status' => $participation['registration_status'],
            'is_registered' => $participation['is_registered'],
            'registration_open' => $participation['registration_open'],
            'terms_accepted' => $termsAccepted,
            'emd_status' => $emdStatus,
            'schedule_end' => $this->schedule_end?->toIso8601String(),
            'actual_started_at' => $this->actual_started_at?->toIso8601String(),
            'hard_end_at' => $this->schedule_end?->toIso8601String(),
            'inspection' => $this->inspection,
            'inspection_date' => $this->inspection_date,
            'inspection_time' => $this->inspection_time,
            'inspection_location' => $this->inspection_location,
            'terms' => $this->terms,
            'seller_terms' => $this->terms,
            'terms_conditions' => $adminTerms,
            'terms_version' => $this->current_terms_version_id ? [
                'id' => $this->current_terms_version_id,
                'version' => $this->currentTermsVersion?->version,
                'published_at' => $this->currentTermsVersion?->published_at?->toIso8601String(),
                'rules' => $this->currentTermsVersion?->rules,
            ] : null,
            'slots' => $this->whenLoaded('slots', fn () => $this->slots->map(fn ($slot) => [
                'id' => $slot->id,
                'sequence' => $slot->sequence,
                'type' => $slot->type,
                'starts_at' => $slot->starts_at?->toIso8601String(),
                'ends_at' => $slot->ends_at?->toIso8601String(),
                'cutoff_at' => $slot->cutoff_at?->toIso8601String(),
                'status' => $slot->status,
                'close_reason' => $slot->close_reason,
            ])),
            'payment_terms' => $this->payment_terms,
            'lifting_period' => $this->lifting_period,
            'lifting_unit' => $this->lifting_unit,
            'contact' => [
                'name' => $this->contact_name,
                'phone' => $this->contact_phone,
                'email' => $this->contact_email,
            ],
            // Rebuild local asset URLs from their path. Older seeded records
            // may contain a localhost APP_URL and would otherwise be broken
            // for production web, admin, and mobile clients.
            'photos' => $this->whenLoaded('photos', fn () => $this->photos
                ->map(function ($photo) {
                    $url = (string) ($photo->url ?? '');
                    $path = (string) ($photo->path ?? '');
                    if ($path !== '') {
                        if (! Storage::disk('public')->exists($path)) {
                            return null;
                        }
                        if ($url === '' || preg_match('/^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?\//i', $url)) {
                            return Storage::disk('public')->url($path);
                        }
                    }
                    return $url;
                })
                ->filter()
                ->values()),
            'sub_lots' => LotResource::collection($this->whenLoaded('lots')),
            'documents' => $this->whenLoaded('documents', fn () => $this->documents->map(fn ($doc) => [
                'id' => $doc->id,
                'doc_type' => $doc->doc_type,
                'file_name' => $doc->file_name,
                'status' => $doc->status,
                'submission_version' => $doc->submission_version,
                'created_at' => $doc->created_at?->toIso8601String(),
            ])),
            'bids' => BidResource::collection($this->whenLoaded('bids')),
            'extensions' => $this->whenLoaded('extensions', fn () => $this->extensions->map(fn ($e) => [
                'reason' => $e->reason,
                'minutes' => $e->minutes,
                'at' => $e->created_at?->toIso8601String(),
            ])),
            'review_comment' => $this->when($private, $this->review_comment),
            'published_at' => $this->published_at?->toIso8601String(),
            'publish_channels' => $this->publish_channels,
            'closed_at' => $this->closed_at?->toIso8601String(),
            'final_price_inr' => $this->final_price !== null ? (float) $this->final_price : null,
            'winner' => $this->when($private, $this->winner_name),
            'winner_vendor_id' => $this->when($private, $this->winner_vendor_id),
            'is_reserve_met' => $effectiveStatus === 'closed'
                ? ($this->review_comment !== 'Reserve price not met' && ($this->winner_vendor_id !== null || $this->reserve_na || $this->reserve_price === null))
                : null,
            'interested_count' => $this->whenCounted('interestedBidders'),
            'is_invited' => $user ? (bool) ($this->recipient_invitation_exists
                ?? $this->vendorInvitations()->forRecipient($user)->exists()) : false,
            'is_interested' => $user
                ? $this->interestedBidders()->where('user_id', $user->id)->exists()
                : false,
            'allowed_actions' => [
                'can_edit' => $private && in_array($effectiveStatus, ['draft', 'sent_back'], true)
                    && (! $this->schedule_start || now()->lt($this->schedule_start->copy()->subHours(GeneralSettings::int('auction_edit_lock_hours', 3)))),
                'edit_lock_hours' => GeneralSettings::int('auction_edit_lock_hours', 3),
                'can_submit' => in_array($effectiveStatus, ['draft', 'sent_back'], true),
                'can_bid' => $canParticipate && in_array($effectiveStatus, ['live', 'extended'], true),
                'can_join' => $canParticipate && $isLive,
                'can_register' => (bool) $vendor && ! $participation['is_registered'] && $participation['registration_open'] && ! $isLive,
                'blocked_reason' => ! $participation['is_registered'] ? ($participation['registration_open'] ? 'AUCTION_REGISTRATION_REQUIRED' : 'REGISTRATION_CLOSED') : (! $rfqEligible ? 'RFQ_NOT_APPROVED' : null),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
