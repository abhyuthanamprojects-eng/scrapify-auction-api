<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use App\Models\BusinessVerification;
use App\Services\GeneralSettings;
use App\Services\KybAccess;
use Symfony\Component\HttpFoundation\Response;

class EnsureKycVerified
{
    /**
     * Protects business routes (bidding, auction creation, EMD, RFx) against
     * unverified, pending, or rejected vendor accounts.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // Super Admin, Admin, and internal staff roles bypass vendor KYC checks
        if ($user->isAdmin()) {
            return $next($request);
        }

        $vendor = $user->vendor;

        if (! $vendor) {
            return response()->json([
                'code' => 'KYC_INCOMPLETE',
                'kyc_status' => 'not_registered',
                'message' => 'Please complete your enterprise KYC registration before accessing this feature.',
            ], 403);
        }

        $status = strtolower($vendor->status ?? 'pending');

        // GST verification can leave the vendor pending while bank verification
        // is outstanding. Sellers may submit an auction at this stage only.
        if ($user->role === 'seller'
            && GeneralSettings::bool('seller_kyb_required', true)
            && $request->is('api/v1/auctions/*/submit')
            && in_array($status, ['approved', 'pending'], true)) {
            $kyb = BusinessVerification::where('user_id', $user->id)->first();
            if ($kyb?->gstin_status === 'GSTIN_VERIFIED') {
                return $next($request);
            }
            return response()->json(['code' => 'GST_VERIFICATION_REQUIRED', 'kyb_status' => $kyb?->overall_kyb_status ?? 'NOT_STARTED', 'gstin_status' => $kyb?->gstin_status ?? 'NOT_STARTED', 'message' => 'GST verification is required before submitting an auction. Please verify your GSTIN.'], 403);
        }

        if ($status === 'approved') {
            if ($user->role === 'seller' && GeneralSettings::bool('seller_kyb_required', true)) {
                $kyb = BusinessVerification::where('user_id', $user->id)->first();
                // Allow auction submission if GST is verified (minimum requirement)
                // Full KYB (GST + Bank) required for bidding/publishing
                $isSubmittingAuction = $request->is('api/v1/auctions/*/submit') || $request->is('api/v1/auctions');
                $gstVerified = $kyb && $kyb->gstin_status === 'GSTIN_VERIFIED';

                if (! $gstVerified) {
                    return response()->json(['code' => 'GST_VERIFICATION_REQUIRED', 'kyb_status' => $kyb?->overall_kyb_status ?? 'NOT_STARTED', 'gstin_status' => $kyb?->gstin_status ?? 'NOT_STARTED', 'message' => 'GST verification is required before submitting an auction. Please verify your GSTIN.'], 403);
                }

                // For bidding, EMD locking, and other actions, require full KYB
                $requiresFullKyb = ! $isSubmittingAuction;
                if ($requiresFullKyb && ! KybAccess::verified($kyb)) {
                    return response()->json(['code' => 'KYB_REQUIRED', 'kyb_status' => $kyb?->overall_kyb_status ?? 'NOT_STARTED', 'message' => 'Complete Business Verification (GST + Bank) before accessing this feature.'], 403);
                }
            }
            return $next($request);
        }

        if ($status === 'rejected') {
            return response()->json([
                'code' => 'KYC_REJECTED',
                'kyc_status' => 'rejected',
                'rejection_reason' => $vendor->rejection_reason,
                'message' => 'Your KYC application was not approved. Please review the remarks, update the requested information, and resubmit.',
            ], 403);
        }

        if ($status === 'suspended') {
            return response()->json([
                'code' => 'ACCOUNT_SUSPENDED',
                'kyc_status' => 'suspended',
                'suspension_reason' => $vendor->suspension_reason,
                'message' => 'Your account has been temporarily suspended. Please contact platform compliance.',
            ], 403);
        }

        // Status is pending / under_verification / draft
        return response()->json([
            'code' => 'KYC_VERIFICATION_REQUIRED',
            'kyc_status' => $status,
            'message' => 'Your account is currently under verification. You will be able to use this feature after your KYC is approved.',
        ], 403);
    }
}
