<?php

namespace App\Models;

use App\Support\GeneratesCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InspectionBooking extends Model
{
    use GeneratesCode;

    protected $guarded = [];

    protected static int $codePad = 4;

    protected static function codePrefix(): string
    {
        return 'INS-'.now()->year.'-';
    }

    protected $casts = [
        'slot_date' => 'date',
        'number_of_visitors' => 'integer',
    ];

    public function auction(): BelongsTo
    {
        return $this->belongsTo(Auction::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function gatePass(): HasOne
    {
        return $this->hasOne(GatePass::class, 'inspection_booking_id');
    }
}
