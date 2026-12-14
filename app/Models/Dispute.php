<?php

namespace App\Models;

use App\Support\GeneratesCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Dispute extends Model
{
    use GeneratesCode;

    protected $guarded = [];

    protected static int $codePad = 4;

    protected static function codePrefix(): string
    {
        return 'DISP-'.now()->year.'-';
    }

    protected $casts = [
        'claim_amount' => 'float',
        'resolved_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'reopened_at' => 'datetime',
        'revoked_at' => 'datetime',
        'financial_amount' => 'float',
        'financial_approved_at' => 'datetime',
    ];

    public function auction(): BelongsTo
    {
        return $this->belongsTo(Auction::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function raisedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by_user_id');
    }

    public function investigator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_investigator_id');
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(DisputeEvidence::class);
    }

    public function timeline(): HasMany
    {
        return $this->hasMany(DisputeTimeline::class);
    }
}
