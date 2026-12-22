<?php

namespace App\Models;

use App\Support\GeneratesCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorInvitation extends Model
{
    use GeneratesCode;

    protected $guarded = [];

    protected $casts = [
        'sent_at' => 'datetime',
        'accepted_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    protected static string $codePrefix = 'INV-';
    protected static int $codePad = 5;

    public function scopeForRecipient(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $recipient) use ($user) {
            $recipient->whereRaw('1 = 0');
            if ($user->vendor_id) {
                $recipient->orWhere('vendor_id', $user->vendor_id);
            }
            if ($user->email && $user->email_verified_at) {
                $recipient->orWhere(function (Builder $email) use ($user) {
                    $email->whereNull('vendor_id')->where('email', strtolower($user->email));
                });
            }
            if ($user->phone && $user->phone_verified_at) {
                $digits = preg_replace('/\D+/', '', $user->phone) ?? '';
                if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
                    $digits = substr($digits, 2);
                }
                if (strlen($digits) === 10) {
                    $recipient->orWhere(fn (Builder $phone) => $phone->whereNull('vendor_id')->where('phone', $digits));
                }
            }
        })->where(function (Builder $expiry) {
            $expiry->where('expires_at', '>', now())->orWhere('status', 'accepted');
        })->whereIn('status', ['pending', 'sent', 'accepted']);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function auction(): BelongsTo
    {
        return $this->belongsTo(Auction::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
