<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VerificationProviderRequest;
use App\Services\Verification\GstinApiVerificationProvider;
use App\Services\Verification\VerificationProviderResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VerificationProviderArchitectureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        GeneralSetting::updateOrCreate(['key' => 'sandbox_verification_enabled'], ['value' => '1']);
        GeneralSetting::updateOrCreate(['key' => 'sandbox_verification_api_key'], ['value' => \Illuminate\Support\Facades\Crypt::encryptString('sandbox-key')]);
        GeneralSetting::updateOrCreate(['key' => 'sandbox_verification_api_secret'], ['value' => \Illuminate\Support\Facades\Crypt::encryptString('sandbox-secret')]);
        Cache::flush();
    }

    public function test_sandbox_is_the_default_for_gst_and_kyc_and_returns_normalized_data(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        Http::fake([
            '*test-api.sandbox.co.in/authenticate' => Http::response(['data' => ['access_token' => 'sandbox-token']]),
            '*test-api.sandbox.co.in/gst/compliance/public/gstin/verify' => Http::response(['transaction_id' => 'sandbox-gst-ref', 'data' => ['data' => ['gstin' => '29AAICP2912R1ZR', 'legalName' => 'Acme Technologies Private Limited', 'status' => 'Active', 'validGstin' => true, 'stateName' => 'Maharashtra', 'stateCode' => '27'], 'status_cd' => '1']]),
            '*test-api.sandbox.co.in/kyc/pan/verify' => Http::response(['transaction_id' => 'sandbox-pan-ref', 'data' => ['status' => 'valid', 'pan' => 'AAACB1234N', 'name_as_per_pan_match' => true, 'date_of_birth_match' => true]]),
        ]);

        $this->postJson('/api/v1/kyb/gstin/verify', ['gstin' => '29AAICP2912R1ZR'])->assertOk()
            ->assertJsonPath('data.gstin_status', 'GSTIN_VERIFIED')
            ->assertJsonPath('data.gstin_provider', 'SANDBOX')
            ->assertJsonPath('data.entity_type', 'PRIVATE_LIMITED')
            ->assertJsonPath('data.entity_type_label', 'Private Limited');
        $this->postJson('/api/v1/kyb/pan/verify', ['pan' => 'AAACB1234N', 'name' => 'Acme Technologies', 'date_of_birth' => '1980-01-01'])
            ->assertOk()->assertJsonPath('data.kyc_provider', 'SANDBOX')->assertJsonPath('data.pan_status', 'PAN_VERIFIED');

        $this->assertSame(['SANDBOX', 'SANDBOX'], VerificationProviderRequest::query()->orderBy('verification_type')->pluck('provider')->all());
        Http::assertSent(fn ($request) => str_contains($request->url(), '/gst/compliance/public/gstin/verify'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/kyc/pan/verify')
            && $request->data()['@entity'] === 'in.co.sandbox.kyc.pan_verification.request'
            && $request->data()['date_of_birth'] === '01/01/1980');
    }

    public function test_gstinapi_uses_the_existing_gst_flow_only(): void
    {
        config(['services.gstinapi.key' => 'test-only-key']);
        Sanctum::actingAs($this->user());
        $url = 'https://www.gstinapi.in/v1/gstin/29AAICP2912R1ZR';
        Http::preventStrayRequests();
        Http::fake([$url => Http::response([
            'success' => true,
            'data' => [
                'gstin' => '29AAICP2912R1ZR',
                'legal_name' => 'Acme Technologies Private Limited',
                'status' => 'Active',
                'address' => 'Test address',
            ],
        ])]);

        $this->postJson('/api/v1/kyb/gstin/verify', ['gstin' => '29AAICP2912R1ZR'])->assertOk()
            ->assertJsonPath('data.gstin_status', 'GSTIN_VERIFIED')
            ->assertJsonPath('data.gstin_provider', 'GSTINAPI')
            ->assertJsonPath('data.gst_registered_address.address', 'Test address');
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === $url && $request->hasHeader('x-api-key', 'test-only-key'));

        $resolver = app(VerificationProviderResolver::class);
        $this->assertSame('sandbox', $resolver->providerKey('PAN'));
        $this->assertSame('sandbox', $resolver->providerKey('BANK'));
    }

    public function test_admin_can_activate_gstinapi_without_exposing_the_saved_key(): void
    {
        config(['services.gstinapi.key' => null]);
        $key = 'gak_unit_test_only';
        $settings = '/api/v1/admin/integration-settings';
        $resolver = app(VerificationProviderResolver::class);
        GeneralSetting::updateOrCreate(['key' => 'gst_verification_provider'], ['value' => 'sandbox']);
        $this->assertSame('sandbox', $resolver->providerKey('GSTIN'));

        Sanctum::actingAs($this->user());
        $this->putJson($settings, ['gstinapi_key' => $key])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
        $this->putJson($settings, ['gstinapi_key' => $key])->assertOk()
            ->assertJsonPath('gstinapi_key', '********')
            ->assertJsonMissing([$key]);
        $this->getJson($settings)->assertOk()->assertJsonPath('gstinapi_key', '********');
        $stored = GeneralSetting::where('key', 'gstinapi_key')->value('value');
        $this->assertNotSame($key, $stored);
        $this->assertSame($key, \Illuminate\Support\Facades\Crypt::decryptString($stored));
        $this->assertSame('gstinapi', $resolver->providerKey('GSTIN'));
        $this->assertSame('sandbox', $resolver->providerKey('KYC'));

        $gstin = '29AAICP2912R1ZR';
        Http::preventStrayRequests();
        Http::fake(['https://www.gstinapi.in/v1/gstin/'.$gstin => Http::response([
            'success' => true,
            'data' => ['gstin' => $gstin, 'status' => 'Active'],
        ])]);
        $this->postJson($settings.'/test-verification', ['verification_type' => 'GSTIN', 'gstin' => $gstin])
            ->assertOk()->assertJsonPath('data.provider', 'gstinapi')->assertJsonPath('data.verified', true);
        Http::assertSent(fn ($request) => $request->hasHeader('x-api-key', $key));
    }

    public function test_gstinapi_rejects_inactive_and_sample_registrations(): void
    {
        config(['services.gstinapi.key' => 'test-only-key']);
        $provider = app(GstinApiVerificationProvider::class);
        Http::preventStrayRequests();
        Http::fake(['https://www.gstinapi.in/v1/gstin/29AAICP2912R1ZR' => Http::response([
            'success' => true,
            'data' => ['gstin' => '29AAICP2912R1ZR', 'status' => 'Cancelled'],
        ])]);

        $this->assertSame('GSTIN_INACTIVE', $provider->verifyGstin('29AAICP2912R1ZR')->errorCode);
        $this->assertSame('GSTIN_INVALID', $provider->verifyGstin('00AAAAA0000A1ZT')->errorCode);
        Http::assertSentCount(1);
    }

    public function test_provider_failure_returns_error_without_fallback(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        Http::fake([
            '*test-api.sandbox.co.in/authenticate' => Http::response(['message' => 'unavailable'], 503),
        ]);

        $this->postJson('/api/v1/kyb/gstin/verify', ['gstin' => '29AAICP2912R1ZR'])
            ->assertStatus(503)->assertJsonPath('error.code', 'PROVIDER_UNAVAILABLE');
        Http::assertSentCount(1);
        $this->assertSame('SANDBOX', VerificationProviderRequest::query()->value('provider'));
    }

    public function test_authentication_failure_is_traceable_and_can_enter_manual_review(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        Http::fake([
            '*test-api.sandbox.co.in/authenticate' => Http::response(['message' => 'invalid credentials'], 401),
        ]);

        $this->withHeader('X-Request-ID', 'web-gst-auth-failure-001')
            ->postJson('/api/v1/kyb/gstin/verify', ['gstin' => '29AAICP2912R1ZR'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PROVIDER_AUTH_FAILED')
            ->assertJsonPath('error.request_id', 'web-gst-auth-failure-001');

        $this->postJson('/api/v1/kyb/gstin/manual-review', [
            'gstin' => '27AAACP2912R1ZT',
            'reason' => 'This different GSTIN must not inherit the failed request.',
        ])->assertUnprocessable();

        $this->postJson('/api/v1/kyb/gstin/manual-review', [
            'gstin' => '29AAICP2912R1ZR',
            'reason' => 'The GST provider could not authenticate during registration.',
        ])->assertStatus(202)
            ->assertJsonPath('data.gstin_status', 'GSTIN_REVIEW_REQUIRED')
            ->assertJsonPath('data.overall_kyb_status', 'REVIEW_REQUIRED');

        $this->assertDatabaseHas('business_verifications', [
            'user_id' => $user->id,
            'gstin_status' => 'GSTIN_REVIEW_REQUIRED',
            'last_error_code' => 'MANUAL_REVIEW_REQUESTED',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'GST_MANUAL_REVIEW_REQUESTED',
            'entity_type' => 'business_verification',
        ]);
    }

    public function test_sandbox_bank_verification_authenticates_and_uses_penniless_endpoint(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        Http::fake([
            '*test-api.sandbox.co.in/authenticate' => Http::response(['data' => ['access_token' => 'sandbox-bank-token']]),
            '*test-api.sandbox.co.in/bank/HDFC0000060' => Http::response(['data' => ['IFSC' => 'HDFC0000060', 'BANK' => 'HDFC Bank', 'BRANCH' => 'Sandbox Branch']]),
            '*test-api.sandbox.co.in/bank/HDFC0000060/accounts/123456789/penniless-verify*' => Http::response([
                'code' => 200,
                'transaction_id' => 'sandbox-bank-ref',
                'data' => [
                    'account_exists' => true,
                    'name_at_bank' => 'ACME TECHNOLOGIES',
                ],
            ]),
        ]);

        $this->postJson('/api/v1/kyb/bank/verify', [
            'bank_account' => '123456789',
            'bank_account_confirmation' => '123456789',
            'ifsc' => 'HDFC0000060',
            'name' => 'Acme Technologies',
        ])->assertOk()
            ->assertJsonPath('data.bank_verification_status', 'BANK_VERIFIED')
            ->assertJsonPath('data.bank_provider', 'SANDBOX')
            ->assertJsonPath('data.kyc_provider', 'SANDBOX')
            ->assertJsonPath('data.bank_reference_id', 'sandbox-bank-ref');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/authenticate'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/penniless-verify')
            && $request->header('authorization') === ['sandbox-bank-token']
            && $request->header('x-api-key') === ['sandbox-key']);
        $this->assertDatabaseHas('verification_provider_requests', [
            'verification_type' => 'BANK',
            'provider' => 'SANDBOX',
            'provider_reference' => 'sandbox-bank-ref',
            'status' => 'completed',
        ]);
    }

    public function test_sandbox_reauthenticates_once_when_a_cached_token_is_rejected(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        $authenticationCalls = 0;
        $bankCalls = 0;
        Http::fake(function ($request) use (&$authenticationCalls, &$bankCalls) {
            if (str_contains($request->url(), '/authenticate')) {
                $authenticationCalls++;
                return Http::response(['data' => ['access_token' => 'fresh-token-'.$authenticationCalls]]);
            }
            if (str_contains($request->url(), '/bank/HDFC0000060') && ! str_contains($request->url(), '/penniless-verify')) {
                return Http::response(['data' => ['IFSC' => 'HDFC0000060', 'BANK' => 'HDFC Bank', 'BRANCH' => 'Sandbox Branch']]);
            }
            if (str_contains($request->url(), '/penniless-verify')) {
                $bankCalls++;
                return $bankCalls === 1
                    ? Http::response(['message' => 'expired'], 401)
                    : Http::response(['code' => 200, 'transaction_id' => 'refreshed-bank-ref', 'data' => ['account_exists' => true]]);
            }
            return Http::response([], 404);
        });

        $this->postJson('/api/v1/kyb/bank/verify', [
            'bank_account' => '123456789',
            'bank_account_confirmation' => '123456789',
            'ifsc' => 'HDFC0000060',
        ])->assertOk()->assertJsonPath('data.bank_verification_status', 'BANK_VERIFIED');

        $this->assertSame(2, $authenticationCalls);
        $this->assertSame(2, $bankCalls);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/penniless-verify')
            && $request->header('authorization') === ['fresh-token-2']);
    }

    public function test_admin_settings_mask_secrets(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Sanctum::actingAs($admin);

        $response = $this->putJson('/api/v1/admin/integration-settings', [
            'sandbox_verification_enabled' => true,
            'sandbox_verification_api_key' => 'fresh-sandbox-key',
            'sandbox_verification_api_secret' => 'fresh-sandbox-secret',
        ])->assertOk();

        $response->assertJsonMissing(['fresh-sandbox-key', 'fresh-sandbox-secret']);
        $this->assertNotSame('fresh-sandbox-secret', GeneralSetting::where('key', 'sandbox_verification_api_secret')->value('value'));
    }

    public function test_admin_can_test_active_kyc_provider_with_pan_inputs_only(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Sanctum::actingAs($admin);
        Http::fake([
            '*test-api.sandbox.co.in/authenticate' => Http::response(['data' => ['access_token' => 'sandbox-test-token']]),
            '*test-api.sandbox.co.in/kyc/pan/verify' => Http::response(['data' => ['valid' => true, 'pan' => 'AAACB1234N', 'registered_name' => 'ACME TECHNOLOGIES']]),
        ]);

        $this->postJson('/api/v1/admin/integration-settings/test-verification', [
            'verification_type' => 'KYC',
            'pan' => 'AAACB1234N',
            'name' => 'Acme Technologies',
            'date_of_birth' => '1980-01-01',
        ])->assertOk()
            ->assertJsonPath('data.provider', 'sandbox')
            ->assertJsonPath('data.verification_type', 'PAN')
            ->assertJsonPath('data.verified', true)
            ->assertJsonMissing(['sandbox-key', 'sandbox-secret']);
    }

    private function user(): User
    {
        $user = User::factory()->create(['role' => 'buyer', 'status' => 'active']);
        $vendor = Vendor::create(['user_id' => $user->id, 'company_name' => 'Acme Technologies', 'contact_name' => 'A Buyer', 'email' => $user->email, 'phone' => '9999999999', 'status' => 'approved']);
        $user->update(['vendor_id' => $vendor->id]);
        return $user->fresh();
    }
}
