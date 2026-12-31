<?php

namespace App\Services\Verification;

use App\Contracts\BusinessVerificationProviderInterface;
use App\Exceptions\VerificationProviderException;
use App\Services\GeneralSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class GstinApiVerificationProvider implements BusinessVerificationProviderInterface
{
    public function key(): string
    {
        return VerificationProviderResolver::GSTINAPI;
    }

    public function label(): string
    {
        return 'GSTIN API';
    }

    public function isEnabled(): bool
    {
        return filled($this->apiKey());
    }

    public function isConfigured(string $verificationType): bool
    {
        return strtoupper($verificationType) === 'GSTIN' && $this->isEnabled();
    }

    public function verifyGstin(string $gstin, ?string $businessName = null): NormalizedVerificationResult
    {
        $gstin = strtoupper(trim($gstin));
        if (! preg_match('/\A(?!00)\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]\z/', $gstin)) {
            return new NormalizedVerificationResult('FAILED', $this->key(), null, ['gstin' => $gstin], null, 'GSTIN_INVALID', 'GSTIN');
        }

        if (! $this->isConfigured('GSTIN')) {
            throw new VerificationProviderException('PROVIDER_NOT_CONFIGURED', 'GSTIN API is not configured.', 422);
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['x-api-key' => (string) $this->apiKey()])
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout(10)
                ->get('https://www.gstinapi.in/v1/gstin/'.$gstin);
        } catch (ConnectionException) {
            throw new VerificationProviderException('PROVIDER_UNAVAILABLE', 'GSTIN API is temporarily unavailable.');
        }

        if (in_array($response->status(), [400, 404], true) && $response->json('success') === false) {
            $code = $response->status() === 404 ? 'GSTIN_NOT_FOUND' : 'GSTIN_INVALID';

            return new NormalizedVerificationResult('FAILED', $this->key(), null, ['gstin' => $gstin], null, $code, 'GSTIN');
        }

        if (! $response->ok()) {
            throw match ($response->status()) {
                401, 403 => new VerificationProviderException('PROVIDER_AUTH_FAILED', 'GSTIN API authentication failed.', 422),
                429 => new VerificationProviderException('RATE_LIMITED', 'GSTIN API rate limit reached.', 429, max(0, (int) $response->header('Retry-After'))),
                default => new VerificationProviderException('PROVIDER_UNAVAILABLE', 'GSTIN API is temporarily unavailable.'),
            };
        }

        $data = $response->json('data');
        $status = is_array($data) ? ($data['status'] ?? null) : null;
        if ($response->json('success') !== true || $response->json('test') === true
            || ($data['gstin'] ?? null) !== $gstin || ! is_string($status) || trim($status) === '') {
            throw new VerificationProviderException('PROVIDER_TEMPORARY_ERROR', 'GSTIN API returned an unexpected verification result.');
        }

        $active = strcasecmp(trim($status), 'Active') === 0;

        return new NormalizedVerificationResult(
            $active ? 'VERIFIED' : 'FAILED',
            $this->key(),
            null,
            [
                'gstin' => $gstin,
                'legal_business_name' => $data['legal_name'] ?? null,
                'trade_business_name' => $data['trade_name'] ?? null,
                'constitution_of_business' => $data['business_constitution'] ?? null,
                'taxpayer_type' => $data['taxpayer_type'] ?? null,
                'gst_registration_status' => $status,
                'gst_registration_date' => $data['registration_date'] ?? null,
                'gst_registered_address' => array_filter([
                    ...((array) ($data['address_details'] ?? [])),
                    'address' => $data['address'] ?? null,
                    'state_code' => $data['state_code'] ?? null,
                ], static fn ($value) => filled($value)),
                'business_activities' => $data['nature_of_business'] ?? [],
            ],
            $status,
            $active ? null : 'GSTIN_INACTIVE',
            'GSTIN',
        );
    }

    private function apiKey(): ?string
    {
        return GeneralSettings::secret('gstinapi_key', config('services.gstinapi.key'));
    }

    public function verifyPan(string $pan, ?string $name = null, ?string $dateOfBirth = null): NormalizedVerificationResult
    {
        throw new VerificationProviderException('VERIFICATION_TYPE_INVALID', 'GSTIN API supports GSTIN verification in Scrapify.', 422);
    }

    public function verifyBankAccount(string $account, string $ifsc, ?string $name = null, ?string $phone = null): NormalizedVerificationResult
    {
        throw new VerificationProviderException('VERIFICATION_TYPE_INVALID', 'GSTIN API supports GSTIN verification in Scrapify.', 422);
    }
}
