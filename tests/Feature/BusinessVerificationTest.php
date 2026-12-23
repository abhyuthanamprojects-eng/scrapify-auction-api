<?php

namespace Tests\Feature;

use App\Models\BusinessVerification;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VerificationProviderRequest;
use App\Models\GeneralSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusinessVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'buyer'): User
    {
        $user = User::factory()->create(['role' => $role, 'status' => 'active']);
        $vendor = Vendor::create(['user_id' => $user->id, 'company_name' => 'Acme Technologies', 'contact_name' => 'A Buyer', 'email' => $user->email, 'phone' => '9999999999', 'status' => 'approved']);
        $user->update(['vendor_id' => $vendor->id]);
        return $user->fresh();
    }

    protected function setUp(): void
    {
        parent::setUp();
        GeneralSetting::updateOrCreate(['key' => 'sandbox_verification_enabled'], ['value' => '1']);
        GeneralSetting::updateOrCreate(['key' => 'sandbox_verification_api_key'], ['value' => \Illuminate\Support\Facades\Crypt::encryptString('sandbox-key')]);
        GeneralSetting::updateOrCreate(['key' => 'sandbox_verification_api_secret'], ['value' => \Illuminate\Support\Facades\Crypt::encryptString('sandbox-secret')]);
    }

    public function test_gstin_and_bank_are_provider_backed_normalized_and_idempotent(): void
    {
        Http::fake([
            '*test-api.sandbox.co.in/authenticate' => Http::response(['data' => ['access_token' => 'sandbox-token']]),
            '*test-api.sandbox.co.in/gst/compliance/public/gstin/verify' => Http::response(['transaction_id' => 'sandbox-gst-ref', 'data' => ['data' => ['gstin' => '29AAICP2912R1ZR', 'legalName' => 'ACME TECHNOLOGIES PRIVATE LIMITED', 'status' => 'Active', 'validGstin' => true], 'status_cd' => '1']]),
            '*test-api.sandbox.co.in/bank/YESB0000001' => Http::response(['data' => ['IFSC' => 'YESB0000001', 'BANK' => 'Yes Bank', 'BRANCH' => 'Sandbox Branch', 'CITY' => 'Bengaluru', 'STATE' => 'Karnataka']]),
            '*test-api.sandbox.co.in/bank/*/accounts/*/penniless-verify*' => Http::response(['code' => 200, 'transaction_id' => 'sandbox-bank-ref', 'data' => ['account_exists' => true, 'name_at_bank' => 'ACME TECHNOLOGIES PVT LTD']]),
        ]);
        $user = $this->user();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/kyb/gstin/verify', ['gstin' => '29AAICP2912R1ZR'])->assertOk()->assertJsonPath('data.gstin_status', 'GSTIN_VERIFIED');
        $this->postJson('/api/v1/kyb/gstin/verify', ['gstin' => '29AAICP2912R1ZR'])->assertOk();
        $this->postJson('/api/v1/kyb/bank/verify', ['bank_account' => '26291800001191', 'bank_account_confirmation' => '26291800001191', 'ifsc' => 'YESB0000001', 'name' => 'Acme Technologies', 'phone' => '9999999999'])->assertOk()->assertJsonPath('data.bank_verification_status', 'BANK_VERIFIED')->assertJsonPath('data.bank_account_masked', 'XXXXXXXXXX1191');

        $verification = BusinessVerification::where('user_id', $user->id)->firstOrFail();
        $this->assertNotSame('26291800001191', (string) $verification->getRawOriginal('bank_account_encrypted'));
        $this->assertSame(2, VerificationProviderRequest::where('user_id', $user->id)->count());
    }

    public function test_moderate_match_requires_review_and_provider_outage_is_not_rejection(): void
    {
        Http::fake([
            '*test-api.sandbox.co.in/authenticate' => Http::response(['data' => ['access_token' => 'sandbox-token']]),
            '*test-api.sandbox.co.in/gst/compliance/public/gstin/verify' => Http::response(['transaction_id' => 'sandbox-gst-ref', 'data' => ['data' => ['gstin' => '29AAICP2912R1ZR', 'status' => 'Active', 'validGstin' => true], 'status_cd' => '1']]),
            '*test-api.sandbox.co.in/bank/YESB0000001' => Http::response(['data' => ['IFSC' => 'YESB0000001', 'BANK' => 'Yes Bank', 'BRANCH' => 'Sandbox Branch', 'CITY' => 'Bengaluru', 'STATE' => 'Karnataka']]),
            '*test-api.sandbox.co.in/bank/*/accounts/*/penniless-verify*' => Http::response(['code' => 200, 'transaction_id' => 'sandbox-bank-ref', 'data' => ['account_exists' => true, 'name_at_bank' => 'DIFFERENT NAME']]),
        ]);
        $user = $this->user(); Sanctum::actingAs($user);
        $this->postJson('/api/v1/kyb/gstin/verify', ['gstin' => '29AAICP2912R1ZR'])->assertOk();
        $this->postJson('/api/v1/kyb/bank/verify', ['bank_account' => '26291800001191', 'bank_account_confirmation' => '26291800001191', 'ifsc' => 'YESB0000001'])->assertOk()->assertJsonPath('data.overall_kyb_status', 'REVIEW_REQUIRED');

        Http::fake(fn () => Http::response([], 503));
        $outageRes = $this->postJson('/api/v1/kyb/bank/verify', ['bank_account' => '26291800001192', 'bank_account_confirmation' => '26291800001192', 'ifsc' => 'YESB0000002']);
        $outageRes->assertStatus(503)->assertJsonPath('error.code', 'PROVIDER_UNAVAILABLE');
        $this->assertSame('BANK_PENDING', BusinessVerification::where('user_id', $user->id)->value('overall_kyb_status'));
    }

    public function test_kyb_status_is_user_scoped_and_admin_can_approve_review(): void
    {
        $user = $this->user();
        $other = $this->user();
        $verification = BusinessVerification::create(['user_id' => $user->id, 'vendor_id' => $user->vendor_id, 'role_type' => 'buyer', 'overall_kyb_status' => 'REVIEW_REQUIRED', 'gstin' => '29AAICP2912R1ZR']);
        Sanctum::actingAs($other);
        $this->getJson('/api/v1/kyb/status')->assertOk()->assertJsonPath('data.overall_kyb_status', 'NOT_STARTED');
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/kyb/{$verification->id}/approve", ['reason' => 'Reviewed sandbox evidence'])->assertStatus(422);
        $verification->update(['gstin_status' => 'GSTIN_VERIFIED', 'bank_verification_status' => 'BANK_VERIFIED']);
        $this->postJson("/api/v1/admin/kyb/{$verification->id}/approve", ['reason' => 'Reviewed sandbox evidence'])->assertOk()->assertJsonPath('data.overall_kyb_status', 'VERIFIED');
    }

    public function test_admin_can_verify_a_sellers_gstin_with_the_provider(): void
    {
        Http::fake([
            '*test-api.sandbox.co.in/authenticate' => Http::response(['data' => ['access_token' => 'sandbox-token']]),
            '*test-api.sandbox.co.in/gst/compliance/public/gstin/verify' => Http::response(['transaction_id' => 'sandbox-gst-ref', 'data' => ['data' => ['gstin' => '29AAICP2912R1ZR', 'legalName' => 'ACME TECHNOLOGIES PRIVATE LIMITED', 'status' => 'Active', 'validGstin' => true], 'status_cd' => '1']]),
        ]);
        $seller = $this->user('seller');
        $verification = BusinessVerification::create(['user_id' => $seller->id, 'vendor_id' => $seller->vendor_id, 'role_type' => 'seller', 'overall_kyb_status' => 'GSTIN_PENDING', 'gstin' => '29AAICP2912R1ZR']);
        $url = "/api/v1/admin/kyb/{$verification->id}/gstin/verify";
        $payload = ['gstin' => '29AAICP2912R1ZR', 'reason' => 'Reviewed seller registration details'];

        Sanctum::actingAs($seller);
        $this->postJson($url, $payload)->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
        $this->postJson($url, array_merge($payload, ['gstin' => '27AAICP2912R1ZR']))->assertStatus(422);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.gstin_status', 'GSTIN_VERIFIED');
        $this->assertDatabaseHas('business_verifications', ['id' => $verification->id, 'gstin_status' => 'GSTIN_VERIFIED']);

        $seller->vendor->update(['status' => 'pending']);
        $request = \Illuminate\Http\Request::create('/api/v1/auctions/AUC-TEST/submit', 'POST');
        $request->setUserResolver(fn () => $seller->fresh());
        $response = app(\App\Http\Middleware\EnsureKycVerified::class)->handle($request, fn () => response('allowed'));
        $this->assertSame(200, $response->getStatusCode());
        $seller->vendor->update(['status' => 'suspended']);
        $response = app(\App\Http\Middleware\EnsureKycVerified::class)->handle($request, fn () => response('allowed'));
        $this->assertSame(403, $response->getStatusCode());
    }
    public function test_admin_can_manually_approve_only_a_failed_seller_gstin_with_evidence(): void
    {
        Http::fake(['*authenticate' => Http::response([], 401)]);
        $seller = $this->user('seller');
        Sanctum::actingAs($seller);
        $this->postJson('/api/v1/kyb/gstin/verify', ['gstin' => '29AAICP2912R1ZR'])
            ->assertJsonPath('error.code', 'PROVIDER_AUTH_FAILED');
        $record = BusinessVerification::where('user_id', $seller->id)->firstOrFail();
        $url = "/api/v1/admin/kyb/{$record->id}/gstin/manual-approve";
        $payload = ['gstin' => '29AAICP2912R1ZR', 'reason' => 'Checked official GST registration',
            'evidence_reference' => 'GST certificate reference 123', 'review_confirmed' => true];
        $this->postJson($url, $payload)->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Sanctum::actingAs($admin);
        $this->postJson($url, array_merge($payload, ['gstin' => '27AAICP2912R1ZR']))->assertUnprocessable();
        $this->postJson($url, array_merge($payload, ['review_confirmed' => false]))->assertUnprocessable();
        $this->postJson($url, $payload)->assertOk()
            ->assertJsonPath('data.gstin_status', 'GSTIN_MANUALLY_VERIFIED')
            ->assertJsonPath('data.gstin_provider', 'ADMIN_MANUAL')
            ->assertJsonPath('data.overall_kyb_status', 'BANK_PENDING');
        $this->assertDatabaseHas('audit_logs', ['action' => 'GST_MANUALLY_APPROVED', 'user_id' => $admin->id]);
        $this->assertFalse(\App\Services\KybAccess::verified($record->fresh()));
        $seller->vendor->update(['status' => 'pending']);
        $request = \Illuminate\Http\Request::create('/api/v1/auctions/AUC-TEST/submit', 'POST');
        $request->setUserResolver(fn () => $seller->fresh());
        $response = app(\App\Http\Middleware\EnsureKycVerified::class)->handle($request, fn () => response('allowed'));
        $this->assertSame(200, $response->getStatusCode());
        $this->postJson($url, $payload)->assertUnprocessable();
    }

}
