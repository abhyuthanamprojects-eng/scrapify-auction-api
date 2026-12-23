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

    public static function gstVerified(?BusinessVerification $verification): bool
    {
        if (! $verification) return false;
        if ($verification->gstin_status === 'GSTIN_VERIFIED') return true;
        return $verification->gstin_status === 'GSTIN_MANUALLY_VERIFIED'
            && $verification->gstin_provider === 'ADMIN_MANUAL'
            && $verification->gstin_verified_at
            && $verification->gstin_verified_at->copy()->addDays(GeneralSettings::int('kyb_gst_validity_days', 180))->isFuture();
    }

    public static function verified(?BusinessVerification $verification): bool
    {
        if (! $verification || ($verification->expires_at && $verification->expires_at->isPast())) return false;
        if ($verification->overall_kyb_status === 'STAGING_APPROVED') return self::stagingAllowed($verification);

        return $verification->overall_kyb_status === 'VERIFIED'
            && self::gstVerified($verification)
            && $verification->bank_verification_status === 'BANK_VERIFIED';
    }
}
