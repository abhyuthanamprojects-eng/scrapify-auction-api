<?php

namespace App\Services;

use App\Models\BusinessVerification;

final class KybAccess
{
    public static function stagingAllowed(BusinessVerification $verification): bool
    {
        return app()->environment(['staging', 'testing'])
            && config('kyb.staging_manual_approval')
            && in_array(strtolower((string) $verification->user?->email),
                array_map('strtolower', config('kyb.staging_test_emails', [])), true);
    }

    public static function verified(?BusinessVerification $verification): bool
    {
        if (! $verification || ($verification->expires_at && $verification->expires_at->isPast())) return false;
        if ($verification->overall_kyb_status === 'STAGING_APPROVED') return self::stagingAllowed($verification);

        return $verification->overall_kyb_status === 'VERIFIED'
            && $verification->gstin_status === 'GSTIN_VERIFIED'
            && $verification->bank_verification_status === 'BANK_VERIFIED';
    }
}
