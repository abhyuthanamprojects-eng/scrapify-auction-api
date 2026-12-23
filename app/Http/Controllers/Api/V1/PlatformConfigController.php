<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\GeneralSetting;
use App\Services\GeneralSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PlatformConfigController extends Controller
{
    public function show(): JsonResponse
    {
        $payload = Cache::remember('platform_config:show', 300, fn (): array => [
            'vendor_registration_fee' => GeneralSettings::decimal('vendor_registration_fee', (float) config('scrapify.vendor_registration_fee')),
            'web_registration_fee_required' => GeneralSettings::bool('web_registration_fee_required', true),
            'mobile_registration_fee_required' => GeneralSettings::bool('mobile_registration_fee_required', false),
            'currency' => 'INR',
            'registration_payment_method' => 'manual_bank_transfer',
            'auction_payment_details' => [
                'bank_name' => GeneralSettings::string('auction_payment_bank_name', ''),
                'account_name' => GeneralSettings::string('auction_payment_account_name', ''),
                'account_number' => GeneralSettings::string('auction_payment_account_number', ''),
                'ifsc' => GeneralSettings::string('auction_payment_ifsc', ''),
                'upi_id' => GeneralSettings::string('auction_payment_upi_id', ''),
                'qr_url' => GeneralSettings::string('auction_payment_qr_url', ''),
            ],
            'registration_bank_details' => [
                'bank_name' => GeneralSettings::string('registration_bank_name', 'State Bank of India'),
                'account_name' => GeneralSettings::string('registration_bank_account_name', 'ABHYUTHANAM INDUSTRIES PRIVATE LIMITED'),
                'account_number' => GeneralSettings::string('registration_bank_account_number', '45393705791'),
                'ifsc' => GeneralSettings::string('registration_bank_ifsc', 'SBIN0003599'),
                'branch' => GeneralSettings::string('registration_bank_branch', '(63599) Jaitpur'),
                'address' => GeneralSettings::string('registration_bank_address', 'Plot No I-646, Khasra No 664, Hari Nagar, Jaitpur Road, Near Om Nursery Complex, Badarpur, New Delhi 110044'),
            ],
            'auction_edit_lock_hours' => GeneralSettings::int('auction_edit_lock_hours', 3),
            'emd_percentage' => GeneralSettings::int('emd_percentage', 10),
            'minimum_participants' => GeneralSettings::int('minimum_participants', 3),
            'initial_slot_minutes' => GeneralSettings::int('initial_slot_minutes', 30),
            'continuation_slot_minutes' => GeneralSettings::int('continuation_slot_minutes', 2),
            'bid_cutoff_ms' => GeneralSettings::int('bid_cutoff_ms', 500),
            'maximum_auction_duration_minutes' => GeneralSettings::int('maximum_auction_duration_minutes', 120),
            'rfq_required' => true,
            'rfq_mode' => GeneralSettings::string('rfq_mode', 'DOCUMENT'),
            'rfq_benchmark_strategy' => GeneralSettings::string('rfq_benchmark_strategy', 'HIGHEST_VALID'),
            'emd_required' => GeneralSettings::int('emd_required', 1) === 1,
            'emd_type' => GeneralSettings::string('emd_type', 'PERCENTAGE'),
            'emd_fixed_amount' => GeneralSettings::int('emd_fixed_amount', 0),
            'emd_payment_deadline_hours' => GeneralSettings::int('emd_payment_deadline_hours', 24),
            'seller_kyb_required' => GeneralSettings::bool('seller_kyb_required', true),
            'participant_kyb_required' => GeneralSettings::bool('participant_kyb_required', true),
            'gstin_required' => GeneralSettings::bool('gstin_required', true),
            'bank_verification_required' => GeneralSettings::bool('bank_verification_required', true),
            'mobile_min_version' => GeneralSettings::string('mobile_min_version', '1.0.0'),
            'mobile_latest_version' => GeneralSettings::string('mobile_latest_version', '1.0.0'),
            'mobile_force_update' => GeneralSettings::bool('mobile_force_update', false),
            'mobile_update_url' => GeneralSettings::string('mobile_update_url', ''),
            'mobile_update_notes' => GeneralSettings::string('mobile_update_notes', ''),
            'ios_min_version' => GeneralSettings::string('ios_min_version', '1.0.0'),
            'ios_latest_version' => GeneralSettings::string('ios_latest_version', '1.0.0'),
            'ios_force_update' => GeneralSettings::bool('ios_force_update', false),
            'android_min_version' => GeneralSettings::string('android_min_version', '1.0.0'),
            'android_latest_version' => GeneralSettings::string('android_latest_version', '1.0.0'),
            'android_force_update' => GeneralSettings::bool('android_force_update', false),
            'business_bank_name_match_required' => GeneralSettings::bool('business_bank_name_match_required', true),
            'kyb_gst_validity_days' => GeneralSettings::int('kyb_gst_validity_days', 180),
            'kyb_bank_validity_days' => GeneralSettings::int('kyb_bank_validity_days', 365),
            'kyb_auto_approve_match_score' => GeneralSettings::int('kyb_auto_approve_match_score', 85),
            'kyb_review_match_score' => GeneralSettings::int('kyb_review_match_score', 60),
            'kyb_allow_admin_override' => GeneralSettings::bool('kyb_allow_admin_override', true),
            'identity_verification_enabled' => GeneralSettings::bool('digilocker_enabled', false),
            'identity_verification_provider' => 'DIGILOCKER',
            'firebase' => [
                'apiKey' => GeneralSettings::string('firebase_api_key', ''),
                'authDomain' => GeneralSettings::string('firebase_auth_domain', ''),
                'projectId' => GeneralSettings::string('firebase_project_id', ''),
                'storageBucket' => GeneralSettings::string('firebase_storage_bucket', ''),
                'messagingSenderId' => GeneralSettings::string('firebase_messaging_sender_id', ''),
                'appId' => GeneralSettings::string('firebase_app_id', ''),
            ],
            'mobile_app' => [
                'app_store_url' => GeneralSettings::string('app_store_url', ''),
                'play_store_url' => GeneralSettings::string('play_store_url', ''),
                'app_tagline' => GeneralSettings::string('app_tagline', 'Bid on the go — anytime, anywhere'),
                'app_description' => GeneralSettings::string('app_description', 'Browse live auctions, place bids in real-time, track orders, and manage your auction portfolio — all from your mobile device.'),
            ],
        ]);

        return response()->json($payload);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'vendor_registration_fee' => ['sometimes', 'numeric', 'min:0', 'max:100000000'],
            'auction_payment_bank_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'auction_payment_account_name' => ['sometimes', 'nullable', 'string', 'max:180'],
            'auction_payment_account_number' => ['sometimes', 'nullable', 'string', 'max:40'],
            'auction_payment_ifsc' => ['sometimes', 'nullable', 'string', 'max:20'],
            'auction_payment_upi_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'auction_payment_qr_url' => ['sometimes', 'nullable', 'url:https', 'max:500'],
            'web_registration_fee_required' => ['sometimes', 'boolean'],
            'mobile_registration_fee_required' => ['sometimes', 'boolean'],
            'registration_bank_name' => ['sometimes', 'string', 'max:160'],
            'registration_bank_account_name' => ['sometimes', 'string', 'max:180'],
            'registration_bank_account_number' => ['sometimes', 'string', 'max:40'],
            'registration_bank_ifsc' => ['sometimes', 'string', 'max:20'],
            'registration_bank_branch' => ['sometimes', 'string', 'max:160'],
            'registration_bank_address' => ['sometimes', 'string', 'max:500'],
            'auction_edit_lock_hours' => ['sometimes', 'integer', 'min:0', 'max:168'],
            'emd_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'minimum_participants' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'initial_slot_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'continuation_slot_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'bid_cutoff_ms' => ['sometimes', 'integer', 'min:0', 'max:60000'],
            'maximum_auction_duration_minutes' => ['sometimes', 'integer', 'min:1', 'max:10080'],
            'rfq_required' => ['sometimes', 'boolean'],
            'rfq_mode' => ['sometimes', 'in:DOCUMENT,DISCOVERY_ROUND,HYBRID'],
            'rfq_benchmark_strategy' => ['sometimes', 'in:HIGHEST_VALID,LOWEST_VALID,AVERAGE,MEDIAN,DOCUMENT_APPROVED,DISCOVERY_RESULT,ADMIN_APPROVED'],
            'emd_required' => ['sometimes', 'boolean'],
            'emd_type' => ['sometimes', 'in:PERCENTAGE,FIXED'],
            'emd_fixed_amount' => ['sometimes', 'numeric', 'min:0'],
            'emd_payment_deadline_hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
            'seller_kyb_required' => ['sometimes', 'boolean'],
            'participant_kyb_required' => ['sometimes', 'boolean'],
            'gstin_required' => ['sometimes', 'boolean'],
            'bank_verification_required' => ['sometimes', 'boolean'],
            'business_bank_name_match_required' => ['sometimes', 'boolean'],
            'kyb_gst_validity_days' => ['sometimes', 'integer', 'min:1', 'max:3650'],
            'kyb_bank_validity_days' => ['sometimes', 'integer', 'min:1', 'max:3650'],
            'kyb_auto_approve_match_score' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'kyb_review_match_score' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'kyb_allow_admin_override' => ['sometimes', 'boolean'],
            'mobile_min_version' => ['sometimes', 'nullable', 'regex:/^\d+\.\d+\.\d+$/'],
            'mobile_latest_version' => ['sometimes', 'nullable', 'regex:/^\d+\.\d+\.\d+$/'],
            'mobile_force_update' => ['sometimes', 'boolean'],
            'mobile_update_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'mobile_update_notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'ios_min_version' => ['sometimes', 'nullable', 'regex:/^\d+\.\d+\.\d+$/'],
            'ios_latest_version' => ['sometimes', 'nullable', 'regex:/^\d+\.\d+\.\d+$/'],
            'ios_force_update' => ['sometimes', 'boolean'],
            'android_min_version' => ['sometimes', 'nullable', 'regex:/^\d+\.\d+\.\d+$/'],
            'android_latest_version' => ['sometimes', 'nullable', 'regex:/^\d+\.\d+\.\d+$/'],
            'android_force_update' => ['sometimes', 'boolean'],
            'app_store_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'play_store_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'app_tagline' => ['sometimes', 'nullable', 'string', 'max:200'],
            'app_description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        if (array_key_exists('rfq_required', $data)) $data['rfq_required'] = true;
        foreach ($data as $key => $value) {
            GeneralSetting::updateOrCreate(['key' => $key], ['value' => (string) ($value ?? '')]);
        }
        return $this->show();
    }
}
