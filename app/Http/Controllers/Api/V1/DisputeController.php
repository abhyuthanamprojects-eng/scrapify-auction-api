<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Models\DisputeTimeline;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DisputeController extends Controller
{
    public function assignees(): JsonResponse
    {
        return response()->json(['data' => User::whereIn('role', config('roles.admin_roles', []))
            ->where('status', 'active')->orderBy('name')->get(['id', 'name', 'role'])]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && ($user->vendor || $user->hasPermission('claims.view') || $user->hasPermission('audit.view')), 403, 'You are not authorized to view claims.');
        $q = Dispute::with(['vendor', 'auction', 'order', 'evidence', 'timeline', 'investigator', 'raisedBy']);

        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }

        if ($severity = $request->query('severity')) {
            $q->where('severity', $severity);
        }

        if ($user && $user->vendor) {
            $q->where('vendor_id', $user->vendor->id);
        }

        $disputes = $q->orderByDesc('created_at')->paginate((int) $request->query('per_page', 25));

        return response()->json([
            'success' => true,
            'data' => collect($disputes->items())->map(fn ($claim) => $this->visibleClaim($claim, $user)),
            'meta' => [
                'current_page' => $disputes->currentPage(),
                'last_page' => $disputes->lastPage(),
                'total' => $disputes->total(),
            ],
        ]);
    }

    public function show(Request $request, string $code): JsonResponse
    {
        $dispute = Dispute::where('code', $code)
            ->with(['vendor', 'auction', 'order', 'evidence', 'timeline', 'investigator', 'raisedBy'])
            ->firstOrFail();

        $user = $request->user();
        abort_unless(
            $user?->hasPermission('claims.view') || $user?->hasPermission('audit.view') || (int) $dispute->vendor_id === (int) $user?->vendor_id,
            403,
            'You are not authorized to view this dispute.'
        );

        return response()->json([
            'success' => true,
            'data' => $this->visibleClaim($dispute, $user),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            $user = $request->user();
            $vendor = $user->vendor;
    
            if (! $vendor && ! $user->hasPermission('claims.create')) {
                return response()->json(['success' => false, 'message' => 'Vendor profile required to raise a dispute.'], 403);
            }
    
            // Normalize aliases from mobile and web apps
            $input = $request->all();
            if (! isset($input['title']) && isset($input['subject'])) {
                $input['title'] = $input['subject'];
            }
            if (! isset($input['claim_amount']) && isset($input['claimed_amount'])) {
                $input['claim_amount'] = $input['claimed_amount'];
            }
            if (! isset($input['severity'])) {
                $input['severity'] = 'Medium';
            }
    
            $request->merge($input);
    
            $validated = $request->validate([
                'auction_id' => 'nullable',
                'order_id' => 'nullable',
                'vendor_id' => 'nullable|integer|exists:vendors,id',
                'vendor_code' => 'nullable|string|exists:vendors,code',
                'category' => 'required|string',
                'severity' => 'sometimes|in:Low,Medium,High,Critical',
                'title' => 'required|string|max:255',
                'description' => 'required|string',
                'reason' => 'sometimes|required|string|max:2000',
                'claim_amount' => 'nullable|numeric|min:0',
                'evidence' => 'nullable|array',
                'evidence.*.title' => 'required|string',
                'evidence.*.file_url' => 'required|string',
            ]);
    
            $vendorId = $vendor?->id;
            if (! $vendorId && $user->hasPermission('claims.create')) {
                $vendorId = ! empty($validated['vendor_id'])
                    ? (int) $validated['vendor_id']
                    : Vendor::where('code', $validated['vendor_code'] ?? '')->value('id');
                abort_unless($vendorId, 422, 'A claim vendor is required.');
            }
    
            $order = null;
            if (! empty($validated['order_id'])) {
                $order = \App\Models\Order::where('vendor_id', $vendorId)
                    ->where(fn ($q) => $q->where('id', $validated['order_id'])->orWhere('code', $validated['order_id']))
                    ->first();
                abort_unless($order, 422, 'Invalid order for this claim.');
            }
            $orderId = $order?->id;
            $auctionId = $order?->auction_id;
            if (! empty($validated['auction_id'])) {
                $auctionQuery = \App\Models\Auction::where(fn ($q) => $q->where('id', $validated['auction_id'])->orWhere('code', $validated['auction_id']));
                if (! $user->hasPermission('claims.create')) {
                    $auctionQuery->where(fn ($q) => $q->whereIn('status', ['published', 'live', 'extended', 'paused', 'closed'])
                        ->orWhere('submitted_by', $user->id));
                }
                $linkedAuction = $auctionQuery->first();
                abort_unless($linkedAuction && (! $order || (int) $order->auction_id === (int) $linkedAuction->id), 422, 'Invalid auction for this claim.');
                $auctionId = $linkedAuction->id;
            }
    
            $code = Dispute::nextCode();
    
            $dispute = Dispute::create([
                'code' => $code,
                'auction_id' => $auctionId,
                'order_id' => $orderId,
                'vendor_id' => $vendorId,
                'raised_by_user_id' => $user->id,
                'category' => $validated['category'],
                'severity' => $validated['severity'] ?? 'Medium',
                'title' => $validated['title'],
                'description' => $validated['description'],
                'claim_amount' => $validated['claim_amount'] ?? 0,
                'status' => 'new',
            ]);
    
            if (! empty($validated['evidence'])) {
                foreach ($validated['evidence'] as $ev) {
                    DisputeEvidence::create([
                        'dispute_id' => $dispute->id,
                        'title' => $ev['title'],
                        'file_url' => $ev['file_url'],
                        'uploaded_by_user_id' => $user->id,
                    ]);
                }
            }
    
            DisputeTimeline::create([
                'dispute_id' => $dispute->id,
                'author_name' => $user->name.($vendor ? ' ('.$vendor->company_name.')' : ''),
                'author_role' => 'Claimant',
                'message' => 'Commercial dispute case logged for formal arbitration review.',
                'user_id' => $user->id,
            ]);
            AuditLogger::write('CLAIM_CREATED', 'Dispute', $dispute->code, [
                'old_status' => null,
                'new_status' => 'new',
                'reason' => $validated['reason'] ?? $validated['description'],
            ], $user);
    
            return response()->json([
                'success' => true,
                'message' => 'Dispute case registered successfully.',
                'data' => $dispute->fresh(['evidence', 'timeline']),
            ], 201);
        });
    }

    public function addTimelineMessage(Request $request, string $code): JsonResponse
    {
        return DB::transaction(function () use ($request, $code): JsonResponse {
            $dispute = Dispute::where('code', $code)->lockForUpdate()->firstOrFail();
            $this->assertClaimCanChange($dispute);
            $user = $request->user();
            $this->authorizeClaimParticipantOrStaff($user, $dispute, 'claims.update');
    
            $validated = $request->validate([
                'message' => 'required|string',
            ]);
    
            $msg = DisputeTimeline::create([
                'dispute_id' => $dispute->id,
                'author_name' => $user->name,
                'author_role' => $user->vendor_id ? 'Vendor' : 'Operations Arbitrator',
                'message' => $validated['message'],
                'user_id' => $user->id,
            ]);
    
            return response()->json([
                'success' => true,
                'message' => 'Evidence and communication logged.',
                'data' => $msg,
            ]);
        });
    }

    public function uploadEvidence(Request $request, string $code): JsonResponse
    {
        return DB::transaction(function () use ($request, $code): JsonResponse {
            $dispute = Dispute::where('code', $code)->lockForUpdate()->firstOrFail();
            $this->assertClaimCanChange($dispute);
            $user = $request->user();
            $this->authorizeClaimParticipantOrStaff($user, $dispute, 'claims.update');
            abort_if($dispute->status === 'closed', 422, 'Closed claims must be reopened through an audited action before editing.');
            abort_if($dispute->status === 'revoked', 422, 'Revoked claims cannot be edited.');
    
            $validated = $request->validate([
                'title' => 'required|string|max:255',
                'file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf,mp4,mov,txt,csv,xlsx,docx|max:10240',
            ]);
    
            $path = $request->file('file')->store('dispute-evidence', 'public');
            $originalName = $request->file('file')->getClientOriginalName();
            $mimeType = $request->file('file')->getMimeType();
    
            $evidence = DisputeEvidence::create([
                'dispute_id' => $dispute->id,
                'title' => $validated['title'],
                'file_url' => $path,
                'file_type' => $mimeType,
                'uploaded_by_user_id' => $user->id,
            ]);
    
            DisputeTimeline::create([
                'dispute_id' => $dispute->id,
                'author_name' => $user->name,
                'author_role' => $user->vendor_id ? 'Vendor' : 'Operations',
                'message' => "Evidence uploaded: {$validated['title']} ({$originalName})",
                'user_id' => $user->id,
            ]);
    
            return response()->json([
                'success' => true,
                'message' => 'Evidence uploaded successfully.',
                'data' => $evidence,
            ], 201);
        });
    }

    public function resolve(Request $request, string $code): JsonResponse
    {
        $dispute = Dispute::where('code', $code)->firstOrFail();
        $user = $request->user();

        $validated = $request->validate([
            'resolution_summary' => 'required|string',
            'status' => 'required|in:resolved,appealed',
        ]);
        $this->assertClaimCanChange($dispute);

        return $this->transitionStatus(
            $dispute,
            $user,
            $validated['status'],
            $validated['resolution_summary'],
            'CLAIM_RESOLVED',
            ['resolution_summary' => $validated['resolution_summary'], 'resolved_at' => now()],
        );
    }

    public function acknowledge(Request $request, string $code): JsonResponse
    {
        $dispute = Dispute::where('code', $code)->firstOrFail();
        $user = $request->user();
        $reason = $request->validate(['reason' => 'required|string|max:2000'])['reason'];
        abort_unless($dispute->status === 'new', 422, 'Only new claims can be acknowledged.');

        return $this->transitionStatus($dispute, $user, 'acknowledged', $reason, 'CLAIM_ACKNOWLEDGED', [
            'acknowledged_at' => now(),
            'acknowledged_by_user_id' => $user->id,
        ]);
    }

    public function assign(Request $request, string $code): JsonResponse
    {
        $dispute = Dispute::where('code', $code)->firstOrFail();
        $user = $request->user();
        $data = $request->validate([
            'assigned_investigator_id' => 'required|integer|exists:users,id',
            'reason' => 'required|string|max:2000',
        ]);
        $assignee = User::whereKey($data['assigned_investigator_id'])
            ->whereIn('role', config('roles.admin_roles', []))
            ->first();
        abort_unless($assignee, 422, 'Claims must be assigned to an internal staff member.');
        $this->assertClaimCanChange($dispute);

        return $this->transitionStatus($dispute, $user, 'assigned', $data['reason'], 'CLAIM_ASSIGNED', [
            'assigned_investigator_id' => $assignee->id,
        ], ['assigned_to_user_id' => $assignee->id]);
    }

    public function update(Request $request, string $code): JsonResponse
    {
        $dispute = Dispute::where('code', $code)->firstOrFail();
        $user = $request->user();
        $this->authorizeClaimParticipantOrStaff($user, $dispute, 'claims.update');
        $this->assertClaimCanChange($dispute);
        $data = $request->validate([
            'category' => 'sometimes|string|max:120',
            'severity' => 'sometimes|in:Low,Medium,High,Critical',
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|string',
            'claim_amount' => 'sometimes|numeric|min:0',
            'reason' => 'required|string|max:2000',
        ]);
        $reason = $data['reason'];
        unset($data['reason']);
        abort_unless($data !== [], 422, 'At least one claim field must be changed.');

        DB::transaction(function () use ($dispute, $user, $data, $reason): void {
            $dispute = Dispute::whereKey($dispute->id)->lockForUpdate()->firstOrFail();
            $this->assertClaimCanChange($dispute);
            $oldStatus = $dispute->status;
            $dispute->update($data);
            AuditLogger::write('CLAIM_UPDATED', 'Dispute', $dispute->code, [
                'old_status' => $oldStatus,
                'new_status' => $oldStatus,
                'reason' => $reason,
                'changed_fields' => array_keys($data),
            ], $user);
            DisputeTimeline::create([
                'dispute_id' => $dispute->id,
                'author_name' => $user->name,
                'author_role' => 'Claims Staff',
                'message' => 'Claim details updated: '.$reason,
                'user_id' => $user->id,
            ]);
        });

        return $this->claimResponse($dispute, 'Claim details updated.');
    }

    public function approve(Request $request, string $code): JsonResponse
    {
        return $this->managerTransition($request, $code, 'approved', 'CLAIM_APPROVED');
    }

    public function reject(Request $request, string $code): JsonResponse
    {
        return $this->managerTransition($request, $code, 'rejected', 'CLAIM_REJECTED');
    }

    public function close(Request $request, string $code): JsonResponse
    {
        $dispute = Dispute::where('code', $code)->firstOrFail();
        abort_unless(in_array($dispute->status, ['approved', 'rejected', 'resolved', 'appealed'], true), 422, 'Only decided claims can be closed.');
        return $this->managerTransition($request, $code, 'closed', 'CLAIM_CLOSED', $dispute);
    }

    public function reopen(Request $request, string $code): JsonResponse
    {
        $dispute = Dispute::where('code', $code)->firstOrFail();
        abort_unless($dispute->status === 'closed', 422, 'Only closed claims can be reopened.');
        $data = $request->validate(['reason' => 'required|string|max:2000']);
        return $this->transitionStatus($dispute, $request->user(), 'reopened', $data['reason'], 'CLAIM_REOPENED', [
            'reopened_at' => now(),
            'reopened_by_user_id' => $request->user()->id,
        ]);
    }

    public function override(Request $request, string $code): JsonResponse
    {
        $dispute = Dispute::where('code', $code)->firstOrFail();
        $data = $request->validate([
            'status' => 'required|in:new,acknowledged,assigned,under_review,decision_pending,approved,rejected,reopened,resolved,appealed,closed',
            'reason' => 'required|string|max:2000',
        ]);
        abort_if($dispute->status === 'closed' && $data['status'] !== 'reopened', 422, 'Closed claims must be reopened through an audited action before another status override.');
        return $this->transitionStatus($dispute, $request->user(), $data['status'], $data['reason'], 'CLAIM_STATUS_OVERRIDDEN');
    }

    public function revoke(Request $request, string $code): JsonResponse
    {
        $dispute = Dispute::where('code', $code)->firstOrFail();
        $data = $request->validate(['reason' => 'required|string|max:2000']);
        return $this->transitionStatus($dispute, $request->user(), 'revoked', $data['reason'], 'CLAIM_REVOKED', [
            'revoked_at' => now(),
            'revoked_by_user_id' => $request->user()->id,
        ]);
    }

    public function requestFinancialAction(Request $request, string $code): JsonResponse
    {
        $dispute = Dispute::where('code', $code)->firstOrFail();
        $user = $request->user();
        $this->authorizeClaimParticipantOrStaff($user, $dispute, 'claims.update');
        abort_unless($dispute->status === 'approved', 422, 'A claim must be approved before requesting a financial action.');
        $data = $request->validate([
            'financial_action' => 'required|in:refund,replacement',
            'financial_amount' => 'required_if:financial_action,refund|nullable|numeric|min:0.01',
            'reason' => 'required|string|max:2000',
        ]);
        return DB::transaction(function () use ($dispute, $user, $data): JsonResponse {
            $locked = Dispute::whereKey($dispute->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'approved', 422, 'A claim must be approved before requesting a financial action.');
            abort_unless($locked->financial_status !== 'approved', 422, 'The financial action is already approved.');
            $locked->update([
                'financial_action' => $data['financial_action'],
                'financial_amount' => $data['financial_amount'] ?? null,
                'financial_reason' => $data['reason'],
                'financial_status' => 'requested',
                'financial_approved_by_user_id' => null,
                'financial_approved_at' => null,
            ]);
            AuditLogger::write('CLAIM_FINANCIAL_ACTION_REQUESTED', 'Dispute', $locked->code, [
                'old_status' => $locked->status,
                'new_status' => $locked->status,
                'financial_action' => $data['financial_action'],
                'financial_amount' => $data['financial_amount'] ?? null,
                'reason' => $data['reason'],
            ], $user);
            return $this->claimResponse($locked, 'Financial action submitted for separate approval.');
        });
    }

    public function approveFinancialAction(Request $request, string $code): JsonResponse
    {
        $dispute = Dispute::where('code', $code)->firstOrFail();
        $user = $request->user();
        $data = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'reason' => 'required|string|max:2000',
        ]);
        $newStatus = $data['decision'];
        return DB::transaction(function () use ($dispute, $user, $newStatus, $data): JsonResponse {
            $locked = Dispute::whereKey($dispute->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'approved', 422, 'Financial actions require an approved claim.');
            abort_unless($locked->financial_status === 'requested', 422, 'There is no pending financial action to approve.');
            $locked->update([
                'financial_status' => $newStatus,
                'financial_reason' => $data['reason'],
                'financial_approved_by_user_id' => $user->id,
                'financial_approved_at' => now(),
            ]);
            AuditLogger::write('CLAIM_FINANCIAL_ACTION_'.strtoupper($newStatus), 'Dispute', $locked->code, [
                'old_status' => $locked->status,
                'new_status' => $locked->status,
                'financial_action' => $locked->financial_action,
                'financial_amount' => $locked->financial_amount,
                'decision' => $newStatus,
                'reason' => $data['reason'],
            ], $user);
            return $this->claimResponse($locked, 'Financial action decision recorded.');
        });
    }

    private function managerTransition(Request $request, string $code, string $status, string $action, ?Dispute $loaded = null): JsonResponse
    {
        $dispute = $loaded ?? Dispute::where('code', $code)->firstOrFail();
        $data = $request->validate(['reason' => 'required|string|max:2000']);
        $this->assertClaimCanChange($dispute);
        return $this->transitionStatus($dispute, $request->user(), $status, $data['reason'], $action);
    }

    private function transitionStatus(Dispute $dispute, User $user, string $newStatus, string $reason, string $action, array $extra = [], array $auditMeta = []): JsonResponse
    {
        DB::transaction(function () use ($dispute, $user, $newStatus, $reason, $action, $extra, $auditMeta): void {
            // Serialize competing decisions so two staff members cannot both
            // observe the same old status and write conflicting transitions.
            $locked = Dispute::whereKey($dispute->id)->lockForUpdate()->firstOrFail();
            $oldStatus = (string) $locked->status;
            // Validate the authoritative row after obtaining the lock, never
            // only the snapshot loaded before a competing action committed.
            if ($action === 'CLAIM_REOPENED') {
                abort_unless($oldStatus === 'closed', 422, 'Only closed claims can be reopened.');
            } elseif ($action === 'CLAIM_STATUS_OVERRIDDEN') {
                abort_if($oldStatus === 'closed' && $newStatus !== 'reopened', 422, 'Closed claims must be reopened before an override.');
            } elseif ($action !== 'CLAIM_REVOKED') {
                $this->assertClaimCanChange($locked);
                if ($action === 'CLAIM_ACKNOWLEDGED') {
                    abort_unless($oldStatus === 'new', 422, 'Only new claims can be acknowledged.');
                } elseif ($action === 'CLAIM_CLOSED') {
                    abort_unless(in_array($oldStatus, ['approved', 'rejected', 'resolved', 'appealed'], true), 422, 'Only decided claims can be closed.');
                } elseif ($action === 'CLAIM_ASSIGNED') {
                    abort_unless(in_array($oldStatus, ['new', 'acknowledged', 'assigned', 'under_review', 'decision_pending', 'reopened'], true), 422, 'A decided claim cannot be reassigned until reopened by a manager.');
                }
            }
            $reassignment = $action === 'CLAIM_ASSIGNED' && (int) $locked->assigned_investigator_id !== (int) ($extra['assigned_investigator_id'] ?? 0);
            abort_unless($oldStatus !== $newStatus || $reassignment, 422, 'The claim already has this status.');
            $locked->update(array_merge($extra, ['status' => $newStatus, 'last_status_reason' => $reason]));
            AuditLogger::write($action, 'Dispute', $dispute->code, array_merge([
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'reason' => $reason,
            ], $auditMeta), $user);
            DisputeTimeline::create([
                'dispute_id' => $dispute->id,
                'author_name' => $user->name,
                'author_role' => 'Claims Governance',
                'message' => ucfirst(str_replace('_', ' ', strtolower($action))).": {$oldStatus} → {$newStatus}. {$reason}",
                'user_id' => $user->id,
            ]);
        });
        $dispute->refresh();
        return $this->claimResponse($dispute, 'Claim status updated.');
    }

    private function claimResponse(Dispute $dispute, string $message): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $this->visibleClaim($dispute->fresh(['vendor', 'auction', 'order', 'evidence', 'timeline', 'investigator', 'raisedBy']), request()->user())]);
    }

    private function visibleClaim(Dispute $dispute, User $user): array
    {
        $data = $dispute->toArray();
        if ($user->isAdmin()) return $data;
        // Also protect historical claims containing invalid cross-vendor links.
        $order = $dispute->order;
        $data['order'] = $order && (int) $order->vendor_id === (int) $user->vendor_id
            ? $order->only(['id', 'code', 'status', 'total_amount', 'balance_due']) : null;
        $auction = $dispute->auction;
        $data['auction'] = $auction && (in_array($auction->status, ['published', 'live', 'extended', 'paused', 'closed'], true) || (int) $auction->submitted_by === (int) $user->id)
            ? $auction->only(['id', 'code', 'title', 'status']) : null;
        return $data;
    }

    private function assertClaimCanChange(Dispute $dispute): void
    {
        abort_if($dispute->status === 'closed', 422, 'Closed claims must be reopened through an audited action before editing.');
        abort_if($dispute->status === 'revoked', 422, 'Revoked claims cannot be changed.');
    }

    private function authorizeClaimParticipantOrStaff(User $user, Dispute $dispute, string $permission): void
    {
        abort_unless($user->hasPermission($permission) || (int) $dispute->vendor_id === (int) $user->vendor_id, 403, 'You are not authorized to change this claim.');
    }
}
