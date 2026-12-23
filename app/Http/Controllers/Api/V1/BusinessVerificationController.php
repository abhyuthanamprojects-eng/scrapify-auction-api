<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Rules\IndianMobileNumber;
use App\Models\BusinessVerification;
use App\Services\BusinessVerificationService;
use App\Exceptions\VerificationProviderException;
use App\Services\Verification\VerificationProviderResolver;
use App\Contracts\IfscLookupProviderInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class BusinessVerificationController extends Controller
{
    public function status(Request $request, BusinessVerificationService $service): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $service->present($service->forUser($request->user()))]);
    }

    public function history(Request $request): JsonResponse
    {
        $verification = BusinessVerification::where('user_id', $request->user()->id)->first();
        abort_unless($verification, 404, 'Business verification has not started.');
        return response()->json(['success' => true, 'data' => $verification->providerRequests()->latest()->get(['id', 'provider', 'verification_type', 'provider_reference', 'status', 'error_code', 'started_at', 'completed_at', 'latency_ms', 'created_at'])]);
    }

    public function verifyGstin(Request $request, BusinessVerificationService $service): JsonResponse
    {
        $data = $request->validate(['gstin' => ['required', 'string', 'size:15'], 'business_name' => ['nullable', 'string', 'max:200']]);
        try {
            return response()->json(['success' => true, 'data' => $service->present($service->verifyGstin($request->user(), $data['gstin'], $data['business_name'] ?? null))]);
        } catch (VerificationProviderException $exception) {
            return $this->providerError($request, $exception);
        }
    }

    public function requestGstinManualReview(Request $request, BusinessVerificationService $service): JsonResponse
    {
        $data = $request->validate([
            'gstin' => ['required', 'string', 'size:15'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $verification = $service->requestGstinManualReview($request->user(), $data['gstin'], $data['reason']);

        return response()->json([
            'success' => true,
            'message' => 'GSTIN verification was routed to manual review. It remains unverified until an Admin completes review.',
            'data' => $service->present($verification),
        ], 202);
    }

    public function verifyBank(Request $request, BusinessVerificationService $service): JsonResponse
    {
        $data = $request->validate(['bank_account' => ['required', 'string', 'min:6', 'max:40', 'regex:/^\d+$/'], 'bank_account_confirmation' => ['required', 'same:bank_account'], 'ifsc' => ['required', 'string', 'size:11', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/i'], 'name' => ['nullable', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:20', new IndianMobileNumber()]]);
        try {
            return response()->json(['success' => true, 'data' => $service->present($service->verifyBank($request->user(), $data['bank_account'], $data['ifsc'], $data['name'] ?? null, $data['phone'] ?? null))]);
        } catch (VerificationProviderException $exception) {
            return $this->providerError($request, $exception);
        }
    }

    public function lookupIfsc(Request $request, string $ifsc, VerificationProviderResolver $resolver): JsonResponse
    {
        abort_unless(preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/i', $ifsc), 422, 'Enter a valid 11-character IFSC.');
        try {
            $provider = $resolver->for('BANK');
            abort_unless($provider instanceof IfscLookupProviderInterface, 422, 'The active bank provider does not support IFSC lookup.');
            $normalizedIfsc = strtoupper($ifsc);
            $data = Cache::remember(
                'ifsc:'.hash('sha256', $normalizedIfsc),
                now()->addDays(30),
                fn (): array => $provider->lookupIfsc($normalizedIfsc),
            );
            return response()->json(['success' => true, 'data' => $data]);
        } catch (VerificationProviderException $exception) {
            return $this->providerError($request, $exception);
        }
    }

    public function verifyPan(Request $request, BusinessVerificationService $service): JsonResponse
    {
        $data = $request->validate([
            'pan' => ['required', 'string', 'size:10'],
            'name' => ['nullable', 'string', 'max:200'],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d'],
        ]);
        try {
            return response()->json(['success' => true, 'data' => $service->present($service->verifyPan($request->user(), $data['pan'], $data['name'] ?? null, $data['date_of_birth'] ?? null))]);
        } catch (VerificationProviderException $exception) {
            return $this->providerError($request, $exception);
        }
    }

    public function reverify(Request $request): JsonResponse
    {
        $verification = BusinessVerification::where('user_id', $request->user()->id)->firstOrFail();
        $verification->update(['overall_kyb_status' => 'REVERIFICATION_REQUIRED', 'review_reason' => 'User requested reverification']);
        app(BusinessVerificationService::class)->syncVendor($verification->fresh());
        \App\Services\AuditLogger::write('KYB_REVERIFICATION_REQUESTED', 'business_verification', (string) $verification->id);
        return response()->json(['success' => true, 'data' => app(BusinessVerificationService::class)->present($verification->fresh())]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $query = BusinessVerification::with(['user:id,name,email,role', 'vendor:id,company_name'])->latest();
        if ($request->boolean('pending')) {
            $query->where(function ($q) {
                $q->whereIn('overall_kyb_status', ['NOT_STARTED', 'GSTIN_PENDING', 'BANK_PENDING', 'REVIEW_REQUIRED', 'REVERIFICATION_REQUIRED'])
                    ->orWhere(function ($q) {
                        $q->where('gstin_status', 'GSTIN_PENDING')->whereNotIn('overall_kyb_status', ['VERIFIED', 'REJECTED', 'STAGING_APPROVED']);
                    });
            });
        }
        foreach (['role_type', 'gstin_status', 'bank_verification_status', 'overall_kyb_status'] as $field) if ($value = $request->query($field)) $query->where($field, $value);
        if ($search = $request->query('search')) $query->where(fn ($q) => $q->where('gstin', 'like', "%{$search}%")->orWhere('bank_account_masked', 'like', "%{$search}%"));
        return response()->json(['success' => true, 'data' => $query->paginate((int) $request->query('per_page', 50))->through(fn ($row) => $this->adminData($row))]);
    }

    public function adminShow(int $id): JsonResponse
    {
        $verification = BusinessVerification::with(['user', 'vendor', 'providerRequests'])->findOrFail($id);
        return response()->json(['success' => true, 'data' => $this->adminData($verification) + ['history' => $verification->providerRequests->makeHidden(['normalized_response'])]]);
    }

    public function adminVerifyGstin(Request $request, int $id, BusinessVerificationService $service): JsonResponse
    {
        $data = $request->validate([
            'gstin' => ['required', 'string', 'size:15'],
            'reason' => ['required', 'string', 'min:8', 'max:2000'],
        ]);
        $verification = BusinessVerification::with(['user', 'vendor'])->findOrFail($id);
        abort_unless($verification->user && $verification->user->role === 'seller', 422, 'Select a seller verification record.');
        $gstin = strtoupper(trim($data['gstin']));
        abort_if($verification->gstin && strtoupper($verification->gstin) !== $gstin, 422, 'GSTIN differs from the seller record. Have the seller correct their details first.');

        \App\Services\AuditLogger::writeFor($request->user(), 'ADMIN_GST_VERIFICATION_REQUESTED', 'business_verification', (string) $id, ['reason' => $data['reason']]);
        try {
            $result = $service->verifyGstin($verification->user, $gstin, $verification->vendor?->company_name);
            return response()->json(['success' => true, 'data' => $service->present($result)]);
        } catch (VerificationProviderException $exception) {
            return $this->providerError($request, $exception);
        }
    }

    public function approveGstinManually(Request $request, int $id, BusinessVerificationService $service): JsonResponse
    {
        $data = $request->validate([
            'gstin' => ['required', 'string', 'size:15'],
            'reason' => ['required', 'string', 'min:8', 'max:2000'],
            'evidence_reference' => ['required', 'string', 'min:8', 'max:200'],
            'review_confirmed' => ['required', 'accepted'],
        ]);
        $record = BusinessVerification::findOrFail($id);
        $result = $service->approveGstinManually($record, $request->user(), $data['gstin'], $data['reason'], $data['evidence_reference']);
        return response()->json(['success' => true, 'data' => $service->present($result)]);
    }

    public function approve(Request $request, int $id, BusinessVerificationService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:2000'], 'staging_manual' => ['sometimes', 'boolean']]);
        return response()->json(['success' => true, 'data' => $service->present($service->approve(BusinessVerification::with('vendor')->findOrFail($id), $request->user(), $data['reason'], (bool) ($data['staging_manual'] ?? false)))]);
    }

    public function reject(Request $request, int $id, BusinessVerificationService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:2000']]);
        return response()->json(['success' => true, 'data' => $service->present($service->reject(BusinessVerification::with('vendor')->findOrFail($id), $request->user(), $data['reason']))]);
    }

    public function requestReverification(Request $request, int $id): JsonResponse
    {
        $verification = BusinessVerification::findOrFail($id);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $previous = $verification->overall_kyb_status;
        $verification->update(['overall_kyb_status' => 'REVERIFICATION_REQUIRED', 'review_reason' => $data['reason']]);
        app(BusinessVerificationService::class)->syncVendor($verification->fresh());
        \App\Services\AuditLogger::writeFor($request->user(), 'KYB_REVERIFICATION_REQUIRED', 'business_verification', (string) $id, ['reason' => $data['reason'], 'previous_status' => $previous, 'new_status' => 'REVERIFICATION_REQUIRED']);
        app(\App\Services\NotificationService::class)->push($verification->user, 'KYB_REVERIFICATION_REQUIRED', 'Business reverification required', $data['reason'], ['verification_id' => $id], "kyb:{$id}:reverification");
        return response()->json(['success' => true, 'data' => app(BusinessVerificationService::class)->present($verification->fresh())]);
    }

    public function testProvider(Request $request, VerificationProviderResolver $resolver): JsonResponse
    {
        $data = $request->validate([
            'verification_type' => ['required', 'in:GSTIN,KYC,BANK,PAN'],
            'gstin' => ['required_if:verification_type,GSTIN', 'nullable', 'string', 'size:15'],
            'business_name' => ['nullable', 'string', 'max:200'],
            'pan' => ['required_if:verification_type,PAN,KYC', 'nullable', 'string', 'size:10'],
            'name' => ['nullable', 'string', 'max:200'],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d'],
            'bank_account' => ['required_if:verification_type,BANK', 'nullable', 'string', 'min:6', 'max:40'],
            'ifsc' => ['required_if:verification_type,BANK', 'nullable', 'string', 'size:11'],
            'phone' => ['nullable', 'string', 'max:20'],
        ]);

        try {
            $result = $resolver->test($data['verification_type'], $data);
            return response()->json(['success' => true, 'data' => $result->toArray()]);
        } catch (VerificationProviderException $exception) {
            return $this->providerError($request, $exception);
        }
    }

    private function providerError(Request $request, VerificationProviderException $exception): JsonResponse
    {
        $requestId = $request->header('X-Request-ID') ?: $request->header('X-Correlation-ID');
        $response = response()->json([
            'success' => false,
            'message' => $exception->getMessage(),
            'error' => array_filter([
                'code' => $exception->errorCode,
                'request_id' => $requestId,
            ], static fn ($value) => $value !== null && $value !== ''),
        ], $exception->httpStatus);
        if ($exception->retryAfter > 0) {
            $response->header('Retry-After', (string) $exception->retryAfter);
        }
        return $response;
    }

    private function adminData(BusinessVerification $v): array
    {
        return app(BusinessVerificationService::class)->present($v) + ['user' => $v->user?->only(['id', 'name', 'email', 'role']), 'vendor' => $v->vendor?->only(['id', 'code', 'company_name'])];
    }
}
