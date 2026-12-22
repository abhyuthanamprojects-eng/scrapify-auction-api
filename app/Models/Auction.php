<?php

namespace App\Models;

use App\Support\GeneratesCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Auction extends Model
{
    use GeneratesCode;

    protected $guarded = [];

    protected $casts = [
        'submitted_at' => 'datetime',
        'schedule_start' => 'datetime',
        'registration_end' => 'datetime',
        'schedule_end' => 'datetime',
        'published_at' => 'datetime',
        'actual_started_at' => 'datetime',
        'paused_at' => 'datetime',
        'resume_at' => 'datetime',
        'paused_seconds' => 'integer',
        'closed_at' => 'datetime',
        'approved_at' => 'datetime',
        'publish_channels' => 'array',
        'reserve_na' => 'boolean',
        'reserve_price' => 'decimal:2',
        'starting_price' => 'decimal:2',
        'bid_increment' => 'decimal:2',
        'emd_amount' => 'decimal:2',
        'current_highest' => 'decimal:2',
        'final_price' => 'decimal:2',
        'config_draft' => 'array',
        'warehouse_details' => 'array',
    ];

    protected static int $codePad = 4;

    /** Auction codes carry the year: AUC-2026-0031. */
    protected static function codePrefix(): string
    {
        return 'AUC-'.now()->year.'-';
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'subcategory_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(AuctionTemplate::class, 'template_id');
    }

    public function templateUploads(): HasMany
    {
        return $this->hasMany(AuctionTemplateUpload::class)->orderByDesc('submission_version');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AuctionItem::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function lots(): HasMany
    {
        return $this->hasMany(Lot::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(AuctionPhoto::class)->orderBy('sort_order');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(AuctionDocument::class);
    }

    public function bids(): HasMany
    {
        return $this->hasMany(Bid::class);
    }

    public function extensions(): HasMany
    {
        return $this->hasMany(AuctionExtension::class);
    }

    public function interestedBidders(): HasMany
    {
        return $this->hasMany(InterestedBidder::class);
    }

    public function accessTokens(): HasMany
    {
        return $this->hasMany(AccessToken::class);
    }

    public function emdTransactions(): HasMany
    {
        return $this->hasMany(EmdTransaction::class);
    }

    public function vendorInvitations(): HasMany
    {
        return $this->hasMany(VendorInvitation::class);
    }

    public function result(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(AuctionResult::class);
    }

    /** Auctions any unauthenticated visitor may see. */
    public function scopePublic(Builder $q): Builder
    {
        return $q->where(function (Builder $visible) {
            $visible->whereIn('status', ['published', 'live', 'extended', 'paused', 'closed'])
                ->orWhere(function (Builder $readiness) {
                    $readiness->where('status', 'pending_readiness')->whereNotNull('published_at');
                });
        });
    }

    public function isLotWise(): bool
    {
        return $this->lot_type === 'lot_wise';
    }

    public function isReverse(): bool
    {
        return $this->direction === 'reverse';
    }

    public function rfxPackages(): HasMany
    {
        return $this->hasMany(RfxPackage::class);
    }

    public function inspectionBookings(): HasMany
    {
        return $this->hasMany(InspectionBooking::class);
    }

    public function clarifications(): HasMany
    {
        return $this->hasMany(Clarification::class);
    }

    public function addenda(): HasMany
    {
        return $this->hasMany(AuctionAddendum::class);
    }

    public function approvalRequests(): HasMany
    {
        return $this->hasMany(ApprovalRequest::class);
    }

    public function awards(): HasMany
    {
        return $this->hasMany(Award::class);
    }

    public function disputes(): HasMany
    {
        return $this->hasMany(Dispute::class);
    }

    public function termsAcceptances(): HasMany
    {
        return $this->hasMany(AuctionTermsAcceptance::class);
    }

    public function termsVersions(): HasMany
    {
        return $this->hasMany(AuctionTermsVersion::class)->orderByDesc('version');
    }

    public function slots(): HasMany
    {
        return $this->hasMany(AuctionSlot::class)->orderBy('sequence');
    }

    public function currentTermsVersion(): BelongsTo
    {
        return $this->belongsTo(AuctionTermsVersion::class, 'current_terms_version_id');
    }

    public function configSnapshot(): BelongsTo
    {
        return $this->belongsTo(AuctionConfigSnapshot::class, 'config_snapshot_id');
    }

    public function configSnapshots(): HasMany
    {
        return $this->hasMany(AuctionConfigSnapshot::class)->orderByDesc('version');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(AuctionNote::class)->latest('id');
    }

    public function frozenConfig(string $key, mixed $fallback = null): mixed
    {
        return data_get($this->configSnapshot?->config, $key, $fallback);
    }

    public function hardDeadline(): ?\Illuminate\Support\Carbon
    {
        if (! $this->actual_started_at) {
            return $this->schedule_end ?? $this->schedule_start?->copy()->addMinutes((int) $this->frozenConfig('maximum_auction_duration_minutes', \App\Services\GeneralSettings::int('maximum_auction_duration_minutes', 120)));
        }
        return $this->actual_started_at->copy()
            ->addMinutes((int) $this->frozenConfig('maximum_auction_duration_minutes', \App\Services\GeneralSettings::int('maximum_auction_duration_minutes', 120)))
            ->addSeconds((int) $this->paused_seconds);
    }

    /** The user account behind the winning vendor, for order ownership. */
    public function winnerVendorUserId(): ?int
    {
        return $this->winner_vendor_id
            ? Vendor::whereKey($this->winner_vendor_id)->value('user_id')
            : null;
    }
}
