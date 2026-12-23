<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\AuctionStateChanged;
use App\Http\Controllers\Controller;
use App\Http\Resources\AuctionResource;
use App\Models\Auction;
use App\Models\AuctionTermsAcceptance;
use App\Models\AuctionTermsVersion;
use App\Models\AuctionSlot;
use App\Models\AuctionConfigSnapshot;
use App\Models\AuditLog;
use App\Models\RfqSubmission;
use App\Models\RfqDiscoveryRound;
use App\Models\RfqDiscoverySubmission;
use App\Models\WinnerConfirmation;
use App\Services\RfqExtractionService;
use App\Services\AuctionReadinessService;
use App\Services\AuctionEligibilityService;
use App\Models\Category;
use App\Models\InterestedBidder;
use App\Models\Lot;
use App\Models\Vendor;
use App\Models\TermsCondition;
use App\Services\EmdService;
use App\Services\GeneralSettings;
use App\Services\NotificationService;
use App\Services\AuctionResultService;
use App\Services\AuditLogger;
use App\Rules\IndianMobileNumber;
use App\Rules\IndianPincode;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuctionController extends Controller
{
    public function __construct(private EmdService $emd, private NotificationService $notifications)
    {
    }

    /**
     * One listing endpoint for all three consumers. Anonymous callers see only
     * published/live/closed auctions; staff see everything and can filter by
     * the approval statuses the admin queue needs.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $isStaff = $user && $user->hasPermission('auctions.approve');

        $q = Auction::query()
            ->with(['organization', 'category', 'subcategory', 'template', 'currentTermsVersion', 'photos', 'lots'])
            ->withCount('interestedBidders');

        if ($user) {
            $q->withExists(['vendorInvitations as recipient_invitation_exists' => fn ($invites) => $invites->forRecipient($user)]);
        }

        if ($user && $user->hasRole('seller') && $request->boolean('mine')) {
            $q->where(function ($owned) use ($user) {
                $owned->where('submitted_by', $user->id);
                if ($user->organization_id !== null) {
                    $owned->orWhere('organization_id', $user->organization_id);
                }
            });
        } elseif (! $isStaff) {
            $q->public();
        }

        if ($request->boolean('invited')) {
            if (! $user) {
                $q->whereRaw('1 = 0');
            } else {
                $q->whereHas('vendorInvitations', fn ($invites) => $invites->forRecipient($user));
            }
        }

        if ($status = $request->query('status')) {
            $q->whereIn('status', array_map('trim', explode(',', $status)));
        }

        if ($category = $request->query('category')) {
            $q->whereHas('category', fn ($c) => $c->where('slug', $category)->orWhere('name', $category));
        }

        if ($company = $request->query('company')) {
            $q->where('company', $company);
        }

        if ($direction = $request->query('direction')) {
            $q->where('direction', $direction);
        }

        if ($search = $request->query('search')) {
            $q->where(fn ($w) => $w->where('code', 'like', "%{$search}%")
                ->orWhere('title', 'like', "%{$search}%")
                ->orWhere('company', 'like', "%{$search}%"));
        }

        if ($from = $request->query('from')) {
            $q->where('created_at', '>=', $from);
        }

        if ($to = $request->query('to')) {
            $q->where('created_at', '<=', $to);
        }

        // Mobile "Live / Upcoming / Ended" segments.
        match ($request->query('segment')) {
            'live' => $q->whereIn('status', ['live', 'extended', 'paused']),
            'upcoming' => $q->where('status', 'published')
                ->where('schedule_start', '>', now())
                ->where(fn ($w) => $w->whereNull('schedule_end')->orWhere('schedule_end', '>', now())),
            'ended' => $q->whereIn('status', ['closed', 'cancelled']),
            default => null,
        };

        $q->orderByDesc('created_at')->orderByDesc('id');

        return AuctionResource::collection($q->paginate((int) $request->query('per_page', 25)));
    }

    /** Seller workspace listing: only auctions owned by the authenticated seller. */
    public function myAuctions(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()?->hasRole('seller'), 403, 'Only sellers can view their auction workspace.');

        $user = $request->user()->load('organization');

        return $this->index($request->merge(['mine' => true]))->additional([
            'seller_scope' => [
                'organization_linked' => $user->organization_id !== null,
                'organization_name' => $user->organization?->company_name,
            ],
        ]);
    }

    public function show(Request $request, string $code): AuctionResource
    {
        $auction = Auction::where('code', $code)
            ->with(['organization', 'category', 'subcategory', 'template', 'currentTermsVersion', 'documents', 'configSnapshot', 'photos', 'lots', 'extensions'])
            ->withCount('interestedBidders')
            ->firstOrFail();

        $this->assertCanViewAuction($request, $auction);

        $user = $request->user();
        $private = $user && ($user->hasPermission('auctions.approve') || $auction->submitted_by === $user->id);
        if ($private) {
            $auction->load(['bids' => fn ($b) => $b->with('vendor')->latest('id')->limit(50)]);
        }

        return new AuctionResource($auction);
    }

    /**
     * Create — mirrors the four steps of the Scrap Auction Creation flow:
     * identification, lot preparation, inspection, auction details.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $user = $request->user();

        $isStaff = $user->hasPermission('auctions.approve') || $user->hasPermission('auctions.create_any');
        $canCreate = $user->hasPermission('auctions.create');

        // The route already requires auctions.create, but keep this guard
        // explicit because the controller is also exercised directly by
        // integrations and tests. Procurement/Auction Manager staff can
        // create their own drafts even though they cannot approve them.
        if (! $canCreate) {
            abort(403, 'Only accounts with auction creation permission can create auctions.');
        }

        // Selecting an approved client changes ownership and must remain an
        // elevated staff operation. A creator without create_any/approve may
        // only create an auction for their own account.
        if (! $isStaff && ! empty($data['client_code'])) {
            abort(403, 'You are not authorized to create an auction for another client.');
        }

        // Operations staff may create an auction for an approved client. The
        // client remains the auction owner so their workspace and permissions
        // see the same record as if they created it themselves.
        $owner = $user;
        if ($isStaff && ! empty($data['client_code'])) {
            $ownerVendor = Vendor::where('code', $data['client_code'])
                ->where('status', 'approved')
                ->with('user')
                ->firstOrFail();
            abort_unless($ownerVendor->user, 422, 'The selected client does not have a linked user account.');
            $owner = $ownerVendor->user;
        }

        $attrs = $this->attributes($data);
        if (! $isStaff) {
            abort_if(! empty($data['organization_code']) && ! $user->organization_id, 403, 'You cannot select another organisation.');
            if (! empty($data['organization_code'])) {
                abort_unless(\App\Models\Organization::whereKey($user->organization_id)->where('code', $data['organization_code'])->exists(), 403, 'You cannot select another organisation.');
            }
        }
        if (! $isStaff || ! empty($data['client_code'])) {
            $attrs['organization_id'] = $owner->organization_id;
        }
        $attrs['company'] = trim((string) ($attrs['company'] ?? '')) ?: ($owner->vendor?->company_name ?? $owner->name);
        $this->assertScheduleWindowValid($attrs['schedule_start'] ?? null, $attrs['schedule_end'] ?? null, true);

        if (! $isStaff && $owner->vendor) {
            $attrs['company'] = $owner->vendor->company_name;
        }

        // Sellers must pass through the explicit submit endpoint so category,
        // material-list and other readiness gates cannot be bypassed by
        // posting a pending status during the initial create request.
        $initialStatus = $isStaff && ($data['status'] ?? 'draft') === 'pending_approval'
            ? 'pending_approval'
            : 'draft';

        $auction = Auction::create(array_merge($attrs, [
            'status' => $initialStatus,
            'submitted_by' => $owner->id,
            'submitted_by_name' => $owner->name,
        ]));

        $this->syncLots($auction, $data['sub_lots'] ?? []);
        $this->syncPhotos($auction, $data['photos'] ?? []);

        return (new AuctionResource($auction->load(['category', 'lots', 'photos'])))
            ->response()
            ->setStatusCode(201);
    }

    public function update(Request $request, string $code): AuctionResource
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        $this->authorizeOwnerOrStaff($request, $auction);

        abort_if(
            in_array($auction->status, ['closed', 'cancelled'], true),
            422,
            'A closed or cancelled auction cannot be edited.',
        );

        abort_if(in_array($auction->status, ['published', 'live', 'extended', 'paused', 'settled'], true),
            422, 'Published or historical auction terms cannot be edited.');

        $isStaff = $request->user()->hasPermission('auctions.approve') || $request->user()->hasPermission('auctions.create_any');
        abort_if(
            ! $isStaff && $auction->status === 'pending_approval',
            422,
            'This auction is under admin review and cannot be edited. Wait for the review to complete.',
        );

        abort_if(
            ! $isStaff && $auction->schedule_start && now()->greaterThanOrEqualTo($auction->schedule_start->copy()->subHours(GeneralSettings::int('auction_edit_lock_hours', 3))),
            422,
            'Editing is locked because this auction starts within 3 hours.',
        );

        $data = $this->validated($request, partial: true);
        if (isset($data['status']) && $data['status'] !== $auction->status) {
            throw ValidationException::withMessages(['status' => 'Use the audited auction workflow action to change status.']);
        }
        if (! $isStaff && array_key_exists('schedule_start', $data) && $auction->schedule_start && now()->greaterThanOrEqualTo($auction->schedule_start->copy()->subHours(GeneralSettings::int('auction_edit_lock_hours', 3)))) {
            abort(422, 'The auction start time cannot be changed after the edit lock begins.');
        }
        $attrs = $this->attributes($data, partial: true);
        if (! $isStaff) {
            unset($attrs['organization_id']);
        }
        if (array_key_exists('schedule_start', $attrs) || array_key_exists('schedule_end', $attrs)) {
            $effectiveStart = array_key_exists('schedule_start', $attrs) ? $attrs['schedule_start'] : $auction->schedule_start;
            $effectiveEnd = array_key_exists('schedule_end', $attrs) ? $attrs['schedule_end'] : $auction->schedule_end;
            $this->assertScheduleWindowValid($effectiveStart, $effectiveEnd, false);
        }

        if (! $isStaff && $request->user()->vendor) {
            unset($attrs['company']);
        }

        $auction->update($attrs);

        if (array_key_exists('sub_lots', $data)) {
            $auction->lots()->delete();
            $this->syncLots($auction, $data['sub_lots']);
        }

        if (array_key_exists('photos', $data)) {
            $auction->photos()->delete();
            $this->syncPhotos($auction, $data['photos']);
        }

        return new AuctionResource($auction->fresh(['category', 'lots', 'photos']));
    }

    /**
     * Store auction images through the operations console only. Public users
     * and sellers continue to use the existing URL/photo payload rules.
     */
    public function uploadAdminPhoto(Request $request, string $code): JsonResponse
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        abort_if(
            in_array($auction->status, ['closed', 'cancelled'], true),
            422,
            'A closed or cancelled auction cannot be edited.',
        );

        $data = $request->validate([
            'file' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $file = $data['file'];
        $path = $file->store("auction-photos/{$auction->code}", 'public');
        $photo = $auction->photos()->create([
            'path' => $path,
            'url' => Storage::disk('public')->url($path),
            'sort_order' => (int) ($auction->photos()->max('sort_order') ?? -1) + 1,
        ]);

        AuditLogger::write("Uploaded auction photo for {$auction->code}", 'Auction', $auction->code, [
            'photo_id' => $photo->id,
            'file_name' => $file->getClientOriginalName(),
        ]);

        return response()->json(['photo' => $photo], 201);
    }

    /**
     * Admin-only controlled auction archival. Historical auctions are never
     * hard-deleted because bids, EMD, terms, RFQ and settlement records must
     * remain available for audit and legal retention.
     */
    public function adminDestroy(Request $request, string $code): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $auction = Auction::where('code', $code)->firstOrFail();
        $oldStatus = (string) $auction->status;

        abort_if(
            in_array($oldStatus, ['live', 'closed', 'completed', 'settled', 'awarded', 'cancelled'], true),
            422,
            'This auction is historical or active and cannot be archived through delete.',
        );

        $hasExecutionHistory = $auction->bids()->exists()
            || $auction->emdTransactions()->exists()
            || $auction->result()->exists()
            || $auction->awards()->exists()
            || $auction->termsAcceptances()->exists()
            || $auction->rfxPackages()->exists();

        abort_if(
            $hasExecutionHistory,
            422,
            'This auction has execution or financial history; use the controlled cancellation and settlement workflow.',
        );

        $auction->update(['status' => 'cancelled']);

        AuditLogger::write(
            'AUCTION_ARCHIVED_BY_ADMIN',
            'auction',
            $auction->code,
            [
                'old_status' => $oldStatus,
                'new_status' => 'cancelled',
                'reason' => $data['reason'],
                'preserved_history' => true,
            ],
            $request->user(),
        );

        return response()->json([
            'message' => 'Auction archived and retained for audit.',
            'data' => [
                'code' => $auction->code,
                'status' => $auction->status,
                'archived' => true,
            ],
        ]);
    }

    public function submit(string $code): AuctionResource
    {
        return \Illuminate\Support\Facades\DB::transaction(fn () => $this->submitLocked($code));
    }

    private function submitLocked(string $code): AuctionResource
    {
        $auction = Auction::where('code', $code)->lockForUpdate()->firstOrFail();

        abort_unless(auth()->user()->hasPermission('auctions.approve') || $auction->submitted_by === auth()->id(), 403, 'You may only submit your own auction.');

        abort_unless(
            in_array($auction->status, ['draft', 'sent_back'], true),
            422,
            "Only a draft or sent-back auction can be submitted (status: {$auction->status}).",
        );

        abort_unless($auction->category_id, 422, 'Category is required before submission.');
        $this->assertCompleteCommercialSchedule($auction);

        $isStaff = auth()->user()->hasPermission('auctions.approve') || auth()->user()->hasPermission('auctions.create_any');

        if (! $isStaff && $auction->direction === 'forward') {
            $latestUpload = $auction->templateUploads()->first();
            abort_unless($latestUpload && $latestUpload->confirmed_at, 422, 'A confirmed material list is required for forward auctions before submission.');
        }

        $newVersion = $auction->submission_version + 1;
        $isResubmission = $auction->submission_version > 0;

        $auction->update([
            'status' => 'pending_approval',
            'submitted_at' => now(),
            'submission_version' => $newVersion,
        ]);

        $action = $isResubmission ? "Resubmitted auction {$auction->code} (v{$newVersion})" : "Submitted auction {$auction->code} for approval";
        AuditLogger::write($action, 'Auction', $auction->code);

        app(\App\Services\NotificationService::class)->notifyAdmins(
            'AUCTION_REVIEW_REQUIRED',
            'Auction approval required',
            "{$auction->title} was ".($isResubmission ? 'resubmitted' : 'submitted').' for approval.',
            ['auction_code' => $auction->code, 'auction_id' => $auction->id, 'submission_version' => $newVersion],
            "auction:{$auction->id}:approval:{$auction->submitted_at?->timestamp}",
        );

        return new AuctionResource($auction);
    }

    public function approve(Request $request, string $code): AuctionResource
    {
        $data = $request->validate([
            'documents_verified' => ['required', 'boolean', 'accepted'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $auction = Auction::where('code', $code)->firstOrFail();

        abort_unless($auction->status === 'pending_approval', 422, 'This auction is not awaiting approval.');
        $this->assertCompleteCommercialSchedule($auction);

        $currentVersion = max($auction->submission_version, 1);
        $docVersion = $auction->documents()->max('submission_version') ?: $currentVersion;

        {
            $requiredDocs = \App\Models\AuctionDocument::requiredDocsForDirection($auction->direction);
            $uploaded = $auction->documents()
                ->where('submission_version', $docVersion)
                ->get()
                ->keyBy('doc_type');

            $unverified = [];
            foreach ($requiredDocs as $docType => $isRequired) {
                if (! $isRequired) {
                    continue;
                }
                $doc = $uploaded->get($docType);
                if (! $doc || $doc->status !== 'verified') {
                    $unverified[] = $docType;
                }
            }

            if ($auction->direction === 'forward') {
                $latestUpload = $auction->templateUploads()->first();
                if (! $latestUpload || ! $latestUpload->confirmed_at) {
                    $unverified[] = 'material_list';
                }
            }

            abort_if(! empty($unverified), 422, 'Required documents have not been verified: '.implode(', ', array_unique($unverified)).'. Review all required documents before approving.');
        }

        $changed = Auction::whereKey($auction->id)->where('status', 'pending_approval')->update([
            'status' => 'approved',
            'review_comment' => $data['remarks'] ?? null,
            'reviewed_by' => $request->user()->id,
            'approved_at' => now(),
            'approved_submission_version' => $currentVersion,
        ]);
        abort_unless($changed === 1, 422, 'This auction is no longer awaiting approval.');
        $auction->refresh();

        AuditLogger::write("Approved auction {$auction->code} (submission v{$currentVersion})", 'Auction', $auction->code);

        if ($auction->submitted_by) {
            app(\App\Services\NotificationService::class)->push(
                \App\Models\User::find($auction->submitted_by),
                'AUCTION_APPROVED',
                'Auction approved',
                "Your auction \"{$auction->title}\" has been approved.",
                ['auction_code' => $auction->code, 'auction_id' => $auction->id],
                "auction:{$auction->id}:approved",
            );
        }

        broadcast(new AuctionStateChanged($auction, 'approved'));

        return new AuctionResource($auction);
    }

    public function sendBack(Request $request, string $code): AuctionResource
    {
        $data = $request->validate(['comment' => ['required', 'string', 'max:2000']]);
        $auction = Auction::where('code', $code)->firstOrFail();
        abort_unless($auction->status === 'pending_approval', 422, 'Only an auction awaiting approval can be sent back.');

        $changed = Auction::whereKey($auction->id)->where('status', 'pending_approval')->update([
            'status' => 'sent_back',
            'review_comment' => $data['comment'],
            'reviewed_by' => $request->user()->id,
        ]);
        abort_unless($changed === 1, 422, 'This auction is no longer awaiting approval.');
        $auction->refresh();

        AuditLogger::write("Requested changes for auction {$auction->code}: {$data['comment']}", 'Auction', $auction->code);

        if ($auction->submitted_by) {
            app(\App\Services\NotificationService::class)->push(
                \App\Models\User::find($auction->submitted_by),
                'AUCTION_CHANGES_REQUESTED',
                'Auction changes requested',
                "Changes have been requested for your auction \"{$auction->title}\".",
                ['auction_code' => $auction->code, 'auction_id' => $auction->id, 'comment' => $data['comment']],
                "auction:{$auction->id}:sendback:{$auction->updated_at->timestamp}",
            );
        }

        return new AuctionResource($auction);
    }

    public function reject(Request $request, string $code): AuctionResource
    {
        $data = $request->validate(['comment' => ['required', 'string', 'max:2000']]);
        $auction = Auction::where('code', $code)->firstOrFail();
        abort_unless($auction->status === 'pending_approval', 422, 'Only an auction awaiting approval can be rejected.');

        $changed = Auction::whereKey($auction->id)->where('status', 'pending_approval')->update([
            'status' => 'rejected',
            'review_comment' => $data['comment'],
            'reviewed_by' => $request->user()->id,
        ]);
        abort_unless($changed === 1, 422, 'This auction is no longer awaiting approval.');
        $auction->refresh();

        AuditLogger::write("Rejected auction {$auction->code}: {$data['comment']}", 'Auction', $auction->code);

        if ($auction->submitted_by) {
            app(\App\Services\NotificationService::class)->push(
                \App\Models\User::find($auction->submitted_by),
                'AUCTION_REJECTED',
                'Auction rejected',
                "Your auction \"{$auction->title}\" has been rejected.",
                ['auction_code' => $auction->code, 'auction_id' => $auction->id, 'comment' => $data['comment']],
                "auction:{$auction->id}:rejected",
            );
        }

        return new AuctionResource($auction);
    }

    public function updateConfiguration(Request $request, string $code): AuctionResource
    {
        return \Illuminate\Support\Facades\DB::transaction(fn () => $this->updateConfigurationLocked($request, $code));
    }

    private function updateConfigurationLocked(Request $request, string $code): AuctionResource
    {
        $auction = Auction::where('code', $code)->lockForUpdate()->firstOrFail();
        $this->authorizeOwnerOrStaff($request, $auction);
        abort_unless(in_array($auction->status, ['draft', 'pending_approval', 'sent_back', 'approved'], true), 422, 'Auction configuration is locked after publication.');
        $data = $request->validate([
            'bid_extension_minutes' => ['sometimes', 'integer', 'in:3,5,10'],
            'bidder_privacy' => ['sometimes', 'boolean'],
            'rfq_required' => ['sometimes', 'boolean'], 'rfq_mode' => ['sometimes', 'in:DOCUMENT,DISCOVERY_ROUND,HYBRID'],
            'rfq_benchmark_strategy' => ['sometimes', 'in:HIGHEST_VALID,LOWEST_VALID,AVERAGE,MEDIAN,DOCUMENT_APPROVED,DISCOVERY_RESULT,ADMIN_APPROVED'],
            'emd_required' => ['sometimes', 'boolean'], 'emd_type' => ['sometimes', 'in:PERCENTAGE,FIXED'],
            'emd_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'], 'emd_fixed_amount' => ['sometimes', 'numeric', 'min:0'],
            'minimum_participants' => ['sometimes', 'integer', 'min:1', 'max:1000'], 'initial_slot_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'continuation_slot_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'], 'bid_cutoff_ms' => ['sometimes', 'integer', 'min:0', 'max:60000'],
            'maximum_auction_duration_minutes' => ['sometimes', 'integer', 'min:1', 'max:10080'], 'auction_edit_lock_hours' => ['sometimes', 'integer', 'min:0', 'max:168'],
            'continuation_mode' => ['sometimes', 'in:MANUAL_ADMIN,AUTOMATIC_POLICY'], 'fallback_allowed' => ['sometimes', 'boolean'],
            'fallback_price_policy' => ['sometimes', 'in:MATCH_PRIMARY_WINNER_VALUE,SECOND_RANK_OWN_VALUE,ADMIN_APPROVED_WITHIN_POLICY'],
            'winner_confirmation_hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
            'winner_default_policy' => ['sometimes', 'in:NO_FORFEITURE,ACTUAL_LOSS_ONLY,FULL_EMD_FORFEITURE,ADMIN_APPROVED'],
            'fallback_exhaustion_policy' => ['sometimes', 'in:NO_FURTHER_FALLBACK,NEXT_RANK_ALLOWED,REAUCTION_REQUIRED,ADMIN_MANUAL_DECISION'],
        ]);
        if (array_key_exists('bid_extension_minutes', $data) && $auction->submission_version > 0) {
            abort_unless((int) data_get($auction->config_draft, 'bid_extension_minutes') === (int) $data['bid_extension_minutes'],
                422, 'Bid extension time is final after submission.');
        }
        if (array_key_exists('bidder_privacy', $data) && $auction->submission_version > 0) {
            abort_unless((bool) data_get($auction->config_draft, 'bidder_privacy', false) === (bool) $data['bidder_privacy'],
                422, 'Bidder privacy is final after submission.');
        }
        $data['rfq_required'] = true;
        $auction->update(['config_draft' => array_merge($auction->config_draft ?? [], $data)]);
        return new AuctionResource($auction->fresh());
    }

    public function publish(Request $request, string $code): AuctionResource
    {
        $data = $request->validate([
            'channels' => ['sometimes', 'array'],
            'channels.*' => ['string', 'max:60'],
        ]);

        return \DB::transaction(function () use ($request, $code, $data): AuctionResource {
        $auction = Auction::where('code', $code)->lockForUpdate()->firstOrFail();

        abort_unless($auction->status === 'approved', 422, 'Only an approved auction can be published.');
        $this->assertCompleteCommercialSchedule($auction);

        $config = array_merge([
            'emd_percentage' => \App\Services\GeneralSettings::int('emd_percentage', 10),
            'minimum_participants' => \App\Services\GeneralSettings::int('minimum_participants', 3),
            'initial_slot_minutes' => \App\Services\GeneralSettings::int('initial_slot_minutes', 30),
            'continuation_slot_minutes' => \App\Services\GeneralSettings::int('continuation_slot_minutes', 2),
            'bid_cutoff_ms' => \App\Services\GeneralSettings::int('bid_cutoff_ms', 500),
            'maximum_auction_duration_minutes' => \App\Services\GeneralSettings::int('maximum_auction_duration_minutes', 120),
            'auction_edit_lock_hours' => \App\Services\GeneralSettings::int('auction_edit_lock_hours', 3),
            'bid_increment' => (float) $auction->bid_increment,
            'bidder_privacy' => false,
            'direction' => $auction->direction,
            'rfq_required' => \App\Services\GeneralSettings::int('rfq_required', 0) === 1,
            'rfq_mode' => \App\Services\GeneralSettings::string('rfq_mode', 'DOCUMENT'),
            'rfq_benchmark_strategy' => \App\Services\GeneralSettings::string('rfq_benchmark_strategy', 'HIGHEST_VALID'),
            'emd_required' => \App\Services\GeneralSettings::int('emd_required', 1) === 1,
            'emd_type' => \App\Services\GeneralSettings::string('emd_type', 'PERCENTAGE'),
            'emd_fixed_amount' => (float) \App\Services\GeneralSettings::int('emd_fixed_amount', 0),
            'emd_payment_deadline_hours' => \App\Services\GeneralSettings::int('emd_payment_deadline_hours', 24),
            'fallback_allowed' => \App\Services\GeneralSettings::int('fallback_allowed', 1) === 1,
            'fallback_price_policy' => \App\Services\GeneralSettings::string('fallback_price_policy', 'SECOND_RANK_OWN_VALUE'),
            'winner_confirmation_hours' => \App\Services\GeneralSettings::int('winner_confirmation_hours', 48),
            'winner_default_policy' => \App\Services\GeneralSettings::string('winner_default_policy', 'NO_FORFEITURE'),
            'fallback_exhaustion_policy' => \App\Services\GeneralSettings::string('fallback_exhaustion_policy', 'ADMIN_MANUAL_DECISION'),
        ], $auction->config_draft ?? []);
        // Every newly published auction requires a separately approved buyer RFQ.
        $config['rfq_required'] = true;
        $snapshot = AuctionConfigSnapshot::create([
            'auction_id' => $auction->id,
            'version' => ((int) $auction->configSnapshots()->max('version')) + 1,
            'config' => $config,
            'frozen_by' => $request->user()?->id,
            'frozen_at' => now(),
        ]);

        $version = AuctionTermsVersion::create([
            'auction_id' => $auction->id,
            'version' => ((int) $auction->termsVersions()->max('version')) + 1,
            'published_by' => $request->user()?->id,
            'terms_text' => $auction->terms,
            'rules' => [
                'emd_amount' => (float) $auction->emd_amount,
                'direction' => $auction->direction,
                'bid_increment' => (float) $auction->bid_increment,
                'bid_extension_minutes' => $config['bid_extension_minutes'] ?? null,
                'bidder_privacy' => (bool) $config['bidder_privacy'],
                'schedule_start' => $auction->schedule_start?->toIso8601String(),
                'schedule_end' => $auction->schedule_end?->toIso8601String(),
                'payment_terms' => $auction->payment_terms,
                'lifting_period' => $auction->lifting_period,
                'admin_terms' => TermsCondition::active()
                    ->where('type', '!=', 'registration')
                    ->forCategory($auction->category_id, $auction->subcategory_id)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['id', 'title', 'content', 'type', 'applicable_to', 'category_id', 'sort_order'])
                    ->toArray(),
                'auction_edit_lock_hours' => $config['auction_edit_lock_hours'],
                'config_snapshot_id' => $snapshot->id,
            ],
            'published_at' => now(),
        ]);

        $auction->update([
            'status' => 'published',
            'published_at' => now(),
            'publish_channels' => $data['channels'] ?? ['Web Portal', 'Mobile App', 'Email'],
            'current_terms_version_id' => $version->id,
            'config_snapshot_id' => $snapshot->id,
        ]);

        $readiness = app(AuctionReadinessService::class)->check($auction->fresh());
        if (! $readiness['ready']) {
            $auction->update([
                'review_comment' => 'Pending readiness: '.implode(' ', $readiness['reasons']),
            ]);
        }

        if ($auction->status === 'published') $this->notifications->auctionPublished($auction);
        broadcast(new AuctionStateChanged($auction, $auction->status));

        return new AuctionResource($auction);
        });
    }

    /** Flip a published auction into live bidding. */
    public function golive(Request $request, string $code): AuctionResource
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        if ($auction->status === 'live' && $auction->actual_started_at) {
            return new AuctionResource($auction->fresh(['slots']));
        }
        abort_unless(in_array($auction->status, ['published', 'pending_readiness'], true)
            && $auction->published_at && $auction->schedule_start && $auction->schedule_start->lessThanOrEqualTo(now()),
            422, 'Only a published auction whose scheduled start is due can go live.');
        $readiness = app(AuctionReadinessService::class)->check($auction, now());
        abort_unless($readiness['ready'], 422, 'Auction is not ready: '.implode(', ', $readiness['reasons']));
        $auction = app(\App\Services\AuctionScheduleService::class)->reconcile($auction);
        abort_unless($auction->status === 'live', 422, 'The auction could not start.');
        return new AuctionResource($auction->fresh(['slots']));
    }

    public function readiness(Request $request, string $code): JsonResponse
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        $this->assertCanViewAuction($request, $auction);

        return response()->json(['success'=>true,'data'=>app(AuctionReadinessService::class)->check($auction)]);
    }

    public function extend(Request $request, string $code): AuctionResource
    {
        $data = $request->validate([
            'minutes' => ['required', 'integer', 'min:1', 'max:600'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $auction = Auction::where('code', $code)->firstOrFail();

        abort(422, 'Live auction timing is immutable. Close the current slot and start a continuation slot instead.');
    }

    public function pause(Request $request, string $code): AuctionResource
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'],
            'message' => ['required', 'string', 'max:1000'], 'resume_at' => ['nullable', 'date', 'after:now']]);
        $auction = Auction::where('code', $code)->firstOrFail();
        $at = isset($data['resume_at']) ? \Illuminate\Support\Carbon::parse($data['resume_at'])->utc() : null;
        return new AuctionResource(app(\App\Services\AuctionPauseService::class)->pause($auction, $request->user(), $data['reason'], $data['message'], $at));
    }

    public function resumeAuction(Request $request, string $code): AuctionResource
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        return new AuctionResource(app(\App\Services\AuctionPauseService::class)->resume($auction, $request->user()));
    }

    public function closeSlot(Request $request, string $code, int $slot): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'in:TIME_ELAPSED,NO_CONTINUATION,MAX_DURATION,ADMIN_FORCE_CLOSE,AUCTION_CANCELLED']]);
        $result = \DB::transaction(function () use ($code, $slot, $data) {
            $auction = Auction::where('code', $code)->lockForUpdate()->firstOrFail();
            abort_unless($auction->status === 'live', 422, 'Only a live auction slot can be closed.');
            $slotModel = $auction->slots()->whereKey($slot)->lockForUpdate()->firstOrFail();
            abort_unless($slotModel->status === 'active', 422, 'This auction slot is already closed.');
            $slotModel->update(['status' => 'closed', 'closed_at' => now(), 'close_reason' => $data['reason']]);
            return [$auction->fresh(['slots']), $slotModel->fresh()];
        });
        [$auction, $slotModel] = $result;
        AuditLogger::write('SLOT_CLOSED', 'auction_slot', (string) $slotModel->id, [
            'auction_id' => $auction->id, 'auction_code' => $auction->code,
            'reason' => $data['reason'],
        ], $request->user());
        broadcast(new AuctionStateChanged($auction, 'slot_closed'));
        return response()->json(['slot' => $slotModel, 'auction' => new AuctionResource($auction)]);
    }

    public function createContinuationSlot(Request $request, string $code): JsonResponse
    {
        [$auction, $slot, $idempotent] = \DB::transaction(function () use ($code) {
            $auction = Auction::where('code', $code)->lockForUpdate()->firstOrFail();
            abort_unless($auction->status === 'live', 422, 'Only a live auction can create a continuation slot.');
            $active = $auction->slots()->where('status', 'active')->lockForUpdate()->first();
            if ($active) return [$auction->fresh(['slots']), $active, true];
            $last = $auction->slots()->latest('sequence')->lockForUpdate()->firstOrFail();
            abort_if($last->status !== 'closed', 422, 'The current slot must be closed first.');

            $start = now();
            $hardEnd = $auction->hardDeadline() ?? now();
            $duration = (int) $auction->frozenConfig('continuation_slot_minutes', \App\Services\GeneralSettings::int('continuation_slot_minutes', 2));
            $end = min($start->copy()->addMinutes($duration)->getTimestamp(), $hardEnd->getTimestamp());
            abort_if($end <= $start->getTimestamp(), 422, 'Maximum auction duration has been reached.');
            $end = now()->setTimestamp($end);
            $slot = $auction->slots()->create([
                'sequence' => $last->sequence + 1, 'type' => 'continuation',
                'starts_at' => $start, 'ends_at' => $end,
                'cutoff_at' => $end->copy()->subMilliseconds((int) $auction->frozenConfig('bid_cutoff_ms', \App\Services\GeneralSettings::int('bid_cutoff_ms', 500))),
                'status' => 'active',
            ]);
            return [$auction->fresh(['slots']), $slot, false];
        });
        if (! $idempotent) {
            AuditLogger::write('NEXT_SLOT_STARTED', 'auction_slot', (string) $slot->id, [
                'auction_id' => $auction->id, 'auction_code' => $auction->code,
                'sequence' => $slot->sequence,
            ], $request->user());
            broadcast(new AuctionStateChanged($auction, 'slot_started'));
        }
        return response()->json(['slot' => $slot, 'idempotent' => $idempotent], $idempotent ? 200 : 201);
    }

    /**
     * Close an auction: settle the winner, release every losing EMD hold,
     * and tell the room.
     */
    public function close(Request $request, string $code): AuctionResource
    {
        return $this->closeAuction($request, $code, false);
    }

    public function sellerClose(Request $request, string $code): AuctionResource
    {
        return $this->closeAuction($request, $code, true);
    }

    private function closeAuction(Request $request, string $code, bool $sellerInitiated): AuctionResource
    {
        // Older clients may omit the reason; the API records an explicit
        // compatibility reason while current operator UIs require one.
        $data = $request->validate(['reason' => [$sellerInitiated ? 'required' : 'sometimes', 'string', 'max:500']]);
        $data['reason'] = trim($data['reason'] ?? 'ADMIN_CLOSE');
        abort_if($data['reason'] === '', 422, 'A closing reason is required.');
        $auction = \DB::transaction(function () use ($request, $code, $data, $sellerInitiated) {
            $auction = Auction::where('code', $code)->lockForUpdate()->firstOrFail();
            if ($sellerInitiated) {
                $user = $request->user();
                $owner = $user && $user->status === 'active' && $user->tokenCan('public:web')
                    && $user->hasRole('seller') && ((int) $auction->submitted_by === (int) $user->id
                    || ($user->organization_id !== null && (int) $auction->organization_id === (int) $user->organization_id));
                abort_unless($owner, 403, 'Only the auction seller can close this auction.');
            }

            abort_unless(in_array($auction->status, ['live', 'extended', 'paused'], true),
                422, 'Only a live auction can be closed.');

            return app(\App\Services\AuctionClosureService::class)->close($auction, $data['reason'], $sellerInitiated ? 'SELLER_CLOSE' : 'ADMIN_CLOSE');
        });

        AuditLogger::write('AUCTION_CLOSED', 'auction', (string) $auction->id, [
            'auction_code' => $auction->code,
            'final_price' => $auction->final_price,
            'reason' => $data['reason'],
        ], $request->user());
        $this->notifications->auctionClosed($auction);
        broadcast(new AuctionStateChanged($auction, 'closed'));

        return new AuctionResource($auction);
    }

    public function result(Request $request, string $code): JsonResponse
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        $result = $auction->result()->with(['winner', 'secondRank'])->firstOrFail();
        $user = $request->user();
        $staffView = $user?->hasPermission('auction.result.view') && ! $user->hasRole('buyer', 'seller');
        if ($staffView) return response()->json(['success' => true, 'data' => $result]);

        $isSellerOwner = $user?->hasRole('seller') && (int) $auction->submitted_by === (int) $user->id;
        if ($user?->hasRole('seller') && ! $isSellerOwner) abort(403, 'Seller result access is limited to auctions submitted by that seller.');

        $vendorId = $user?->vendor_id;
        if (! $isSellerOwner && (! $vendorId || ! collect($result->ranking_snapshot)->contains(fn ($row) => (int) ($row['vendor_id'] ?? 0) === (int) $vendorId))) {
            abort(403, 'You did not participate in this auction.');
        }
        $confirmation = $vendorId ? WinnerConfirmation::where('result_id', $result->id)->where('participant_id', $vendorId)->latest('id')->first() : null;
        $emd = $vendorId ? $auction->emdTransactions()->where('vendor_id', $vendorId)->latest('id')->first() : null;
        $ownRank = collect($result->ranking_snapshot)->firstWhere('vendor_id', $vendorId);
        return response()->json(['success' => true, 'data' => [
            'id' => $result->id, 'auction_id' => $result->auction_id, 'auction_type' => $result->auction_type,
            'status' => $result->status, 'closed_at' => $result->closed_at, 'final_value' => $result->final_value,
            'config_snapshot_id' => $result->config_snapshot_id, 'terms_version_id' => $result->terms_version_id,
            'participant' => ['vendor_id' => $vendorId, 'rank' => $ownRank['rank'] ?? null, 'amount' => $ownRank['amount'] ?? null, 'reserve_not_met' => $result->status === 'reserve_not_met', 'confirmation_status' => $confirmation?->confirmation_status, 'response_deadline' => $confirmation?->response_deadline],
            'emd' => $isSellerOwner ? null : ($emd ? ['amount' => $emd->amount, 'status' => $emd->status, 'refunded_amount' => $emd->refunded_amount, 'forfeited_amount' => $emd->forfeited_amount, 'remaining_locked_amount' => max(0, (float) $emd->amount - (float) $emd->refunded_amount - (float) $emd->forfeited_amount), 'reference' => $emd->reference] : null),
            'seller' => $isSellerOwner ? [
                'auction_id' => $auction->id,
                'ranking' => collect($result->ranking_snapshot)->map(fn ($row) => ['rank' => $row['rank'], 'amount' => $row['amount']])->values(),
                'winner_rank' => $auction->isReverse() ? 'L1' : 'H1',
                'result_status' => $result->status,
                'settlement_ready' => ! in_array($result->status, ['provisional_winner', 'FALLBACK_EXHAUSTED_REVIEW_REQUIRED'], true),
            ] : null,
        ]]);
    }

    public function cancel(Request $request, string $code): AuctionResource
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $auction = \DB::transaction(function () use ($code, $data) {
            $auction = Auction::where('code', $code)->lockForUpdate()->firstOrFail();
            abort_if(in_array($auction->status, ['closed', 'settled', 'cancelled'], true), 422, 'This auction is already terminal.');
            abort_if($auction->bids()->exists(), 422, 'Close an auction with accepted bids through the result workflow.');
            $auction->update(['status' => 'cancelled', 'closed_at' => now(), 'review_comment' => $data['reason']]);
            return $auction;
        });

        $this->emd->releaseLosers($auction);
        broadcast(new AuctionStateChanged($auction, 'cancelled'));

        return new AuctionResource($auction);
    }

    /**
     * "Interested" click. Deliberately open to anonymous visitors — the public
     * web listing offers it before any registration exists.
     */
    public function markInterested(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['anon_key' => ['nullable', 'string', 'max:64']]);
        $auction = Auction::where('code', $code)->firstOrFail();
        $user = $request->user();

        abort_if(! $user && empty($data['anon_key']), 422, 'anon_key is required for anonymous interest.');

        InterestedBidder::updateOrCreate(
            $user
                ? ['auction_id' => $auction->id, 'user_id' => $user->id]
                : ['auction_id' => $auction->id, 'anon_key' => $data['anon_key']],
            ['ip' => $request->ip()],
        );

        return response()->json([
            'interested' => true,
            'interested_count' => $auction->interestedBidders()->count(),
        ], 201);
    }

    public function unmarkInterested(Request $request, string $code): JsonResponse
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        $user = $request->user();

        InterestedBidder::where('auction_id', $auction->id)
            ->when($user, fn ($q) => $q->where('user_id', $user->id))
            ->when(! $user, fn ($q) => $q->where('anon_key', $request->query('anon_key')))
            ->delete();

        return response()->json([
            'interested' => false,
            'interested_count' => $auction->interestedBidders()->count(),
        ]);
    }

    public function acceptTerms(Request $request, string $code): JsonResponse
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        $user = $request->user();
        abort_unless(app(\App\Services\AuctionEligibilityService::class)->registrationOpen($auction), 422, 'Auction registration has closed. You may only view this auction.');
        abort_unless($auction->current_terms_version_id, 422, 'This auction does not have a published terms version.');

        AuctionTermsAcceptance::updateOrCreate(
            ['auction_id' => $auction->id, 'user_id' => $user->id, 'terms_version_id' => $auction->current_terms_version_id],
            ['ip' => $request->ip(), 'accepted_at' => now()],
        );

        return response()->json([
            'accepted' => true,
            'auction_id' => $auction->code,
            'terms_version_id' => $auction->current_terms_version_id,
            'accepted_at' => now()->toIso8601String(),
        ]);
    }

    public function rfqTemplate(string $code): Response
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        $content = "SCRAPIFY AUCTIONS RFQ TEMPLATE\nTEMPLATE_VERSION: 1\nAUCTION_CODE: {$auction->code}\nAUCTION_TITLE: {$auction->title}\nPARTICIPANT_REFERENCE: \nPARTICIPANT_NAME: \nQUANTITY: {$auction->quantity}\nUNIT: {$auction->uom}\nUNIT_PRICE: \nTOTAL_QUOTATION_VALUE: \nTAXES: \nGRAND_TOTAL: \nQUOTATION_REFERENCE: \nQUOTATION_DATE: \nVALIDITY: \nAUTHORIZED_SIGNATORY: \n";
        return response($content, 200, ['Content-Type' => 'text/plain', 'Content-Disposition' => 'attachment; filename="rfq-template-'.$auction->code.'.txt"']);
    }

    private function rfqSummary(RfqSubmission $submission): array
    {
        return [
            'id' => $submission->id,
            'version' => $submission->version,
            'status' => $submission->status,
            'template_version' => $submission->template_version,
            'quantity' => $submission->quantity,
            'unit_amount' => $submission->unit_amount,
            'normalized_amount' => $submission->normalized_amount,
            'verified_rfq_value' => $submission->verified_rfq_value,
            'confidence' => $submission->confidence,
            'validation_warnings' => $submission->validation_warnings,
            'review_reason' => $submission->review_reason,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'reviewed_at' => $submission->reviewed_at?->toIso8601String(),
            'company_name' => $submission->vendor?->company_name,
        ];
    }

    public function rfqSubmissions(Request $request, string $code): JsonResponse
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        $user = $request->user();
        $staff = $user && $user->status === 'active' && $user->isAdmin() && $user->hasPermission('auctions.approve') && $user->tokenCan('admin:panel');
        $buyer = $user && $user->status === 'active' && $user->hasRole('buyer') && $user->vendor_id && $user->tokenCan('public:web');
        abort_unless($staff || $buyer, 403, 'RFQ access denied.');
        $query = RfqSubmission::where('auction_id', $auction->id)->with('vendor')->latest('id');
        if (! $staff) $query->where('vendor_id', $user->vendor_id);
        return response()->json([
            'data' => $query->get()->map(fn ($row) => $this->rfqSummary($row))->values(),
            'meta' => $staff ? [
                'benchmark_finalized' => $auction->rfq_benchmark_locked_at !== null,
                'benchmark_strategy' => $auction->frozenConfig('rfq_benchmark_strategy', 'HIGHEST_VALID'),
            ] : null,
        ]);
    }

    public function downloadRfq(Request $request, string $code, int $submissionId): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        $submission = RfqSubmission::where('auction_id', $auction->id)->findOrFail($submissionId);
        $user = $request->user();
        $staff = $user && $user->status === 'active' && $user->isAdmin() && $user->hasPermission('auctions.approve') && $user->tokenCan('admin:panel');
        $owner = $user && $user->status === 'active' && $user->hasRole('buyer')
            && $user->vendor_id && (int) $user->vendor_id === (int) $submission->vendor_id && $user->tokenCan('public:web');
        abort_unless($staff || $owner, 403, 'RFQ access denied.');
        return \Illuminate\Support\Facades\Storage::download($submission->file_path, "rfq-{$code}-v{$submission->version}.pdf");
    }

    public function submitRfq(Request $request, string $code): JsonResponse
    {
        return \DB::transaction(function () use ($request, $code) {
            $auction = Auction::where('code', $code)->lockForUpdate()->firstOrFail();
            return $this->submitRfqLocked($request, $auction);
        });
    }

    private function submitRfqLocked(Request $request, Auction $auction): JsonResponse
    {
        $code = $auction->code; $user = $request->user(); $vendor = $user->vendor;
        abort_unless($vendor && $user->hasRole('buyer') && $vendor->canBid(), 403, 'An approved buyer profile is required.');
        abort_unless(in_array($auction->status, ['published', 'pending_readiness'], true), 422, 'RFQ submissions are closed.');
        abort_unless(app(AuctionEligibilityService::class)->registrationOpen($auction), 422, 'Registration has closed.');
        abort_unless((bool) $auction->frozenConfig('rfq_required', false), 422, 'RFQ is not required for this auction.');
        abort_unless($auction->current_terms_version_id && $auction->termsAcceptances()->where('user_id', $user->id)->where('terms_version_id', $auction->current_terms_version_id)->exists(), 422, 'Accept the current auction terms first.');
        if ($auction->schedule_start && now()->gte($auction->schedule_start)) abort(422, 'RFQ submission window is closed.');
        $data = $request->validate(['file' => ['required','file','mimes:pdf','max:10240'], 'template_version' => ['required','string','max:20']]);
        $latest = RfqSubmission::where('auction_id', $auction->id)->where('vendor_id', $vendor->id)->latest('version')->first();
        abort_if($latest && $latest->status === 'approved', 422, 'An approved RFQ cannot be replaced.');
        abort_if($latest && in_array($latest->status, ['extracted', 'review_required', 'submitted'], true), 422, 'Your RFQ is awaiting review.');
        $file = $data['file']; $hash = hash_file('sha256', $file->getRealPath());
        abort_if(RfqSubmission::where('auction_id',$auction->id)->where('vendor_id',$vendor->id)->where('file_hash',$hash)->exists(), 422, 'This RFQ file was already submitted.');
        $version = ((int) RfqSubmission::where('auction_id',$auction->id)->where('vendor_id',$vendor->id)->max('version')) + 1;
        $path = $file->store('rfq/'.$auction->code);
        $extraction = app(RfqExtractionService::class)->extract($file->getRealPath(), (float) data_get($auction->configSnapshot?->config, 'rfq_confidence_threshold', 0.85));
        $submission = RfqSubmission::create(['auction_id'=>$auction->id,'vendor_id'=>$vendor->id,'submitted_by'=>$user->id,'version'=>$version,'template_version'=>$data['template_version'],'file_path'=>$path,'file_hash'=>$hash,'file_size'=>$file->getSize(),'status'=>$extraction['status'],'extraction_method'=>$extraction['method'],'extracted_amount'=>$extraction['amount'],'normalized_amount'=>$extraction['amount'],'quantity'=>$extraction['quantity'],'unit_amount'=>$extraction['unit_amount'],'calculated_total'=>$extraction['calculated_total'],'confidence'=>$extraction['confidence'],'validation_warnings'=>$extraction['warnings'],'extraction_data'=>$extraction,'submitted_at'=>now()]);
        return response()->json(['success' => true, 'data' => $this->rfqSummary($submission->load('vendor'))], 201);
    }

    public function reviewRfq(Request $request, string $code, int $submissionId): JsonResponse
    {
        return \DB::transaction(function () use ($request, $code, $submissionId) {
            $auction = Auction::where('code', $code)->lockForUpdate()->firstOrFail();
            $submission = RfqSubmission::where('auction_id', $auction->id)->lockForUpdate()->findOrFail($submissionId);
            $latest = RfqSubmission::where('auction_id', $auction->id)->where('vendor_id', $submission->vendor_id)->latest('version')->first();
            abort_unless($latest && $latest->id === $submission->id && in_array($submission->status, ['extracted', 'review_required', 'submitted'], true),
                422, 'Only the latest pending RFQ can be reviewed.');
            return $this->reviewRfqLocked($request, $submission);
        });
    }

    private function reviewRfqLocked(Request $request, RfqSubmission $submission): JsonResponse
    {
        $data = $request->validate(['action' => ['required','in:APPROVE,REJECT,CORRECT,RESUBMISSION_REQUIRED'], 'corrected_amount' => ['required_if:action,CORRECT','numeric','min:0'], 'reason' => ['required_if:action,REJECT,CORRECT,RESUBMISSION_REQUIRED','string','max:2000']]);
        abort_if($data['action'] === 'APPROVE' && $submission->normalized_amount === null, 422, 'Enter a corrected amount before approval.');
        $submission->update(['status' => match ($data['action']) { 'APPROVE','CORRECT' => 'approved', 'REJECT' => 'rejected', default => 'resubmission_required' }, 'normalized_amount' => $data['corrected_amount'] ?? $submission->normalized_amount, 'verified_rfq_value' => in_array($data['action'], ['APPROVE','CORRECT'], true) ? ($data['corrected_amount'] ?? $submission->normalized_amount) : null, 'review_reason' => $data['reason'] ?? null, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        AuditLogger::write('RFQ_REVIEWED', 'rfq_submission', (string) $submission->id, ['action' => $data['action'], 'reason' => $data['reason'] ?? null], $request->user());
        return response()->json(['success' => true, 'data' => $this->rfqSummary($submission->fresh('vendor'))]);
    }

    public function finalizeRfqBenchmark(Request $request, string $code): JsonResponse
    {
        return \DB::transaction(function () use ($request, $code) {
            $auction = Auction::where('code', $code)->lockForUpdate()->firstOrFail();
            abort_unless($auction->frozenConfig('rfq_required', false), 422, 'RFQ is not required.');
            abort_if($auction->rfq_benchmark_locked_at, 422, 'RFQ benchmark is already frozen.');
            $values = RfqSubmission::where('auction_id', $auction->id)->where('status', 'approved')
                ->whereNotNull('verified_rfq_value')->pluck('verified_rfq_value')->map(fn ($v) => (float) $v)->values();
            abort_if($values->isEmpty(), 422, 'At least one approved RFQ is required.');
            $strategy = $auction->frozenConfig('rfq_benchmark_strategy', 'HIGHEST_VALID');
            $value = match ($strategy) {
                'LOWEST_VALID' => $values->min(), 'AVERAGE' => $values->avg(),
                'MEDIAN' => $values->sort()->values()->get(intdiv($values->count() - 1, 2)),
                default => $values->max(),
            };
            if ($strategy === 'ADMIN_APPROVED') $value = $request->validate(['value' => ['required','numeric','min:0']])['value'];
            $auction->update(['final_rfq_value' => $value, 'rfq_benchmark_source' => $strategy, 'rfq_benchmark_locked_at' => now()]);
            AuditLogger::write('RFQ_BENCHMARK_FINALIZED', 'auction', (string) $auction->id, ['strategy' => $strategy], $request->user());
            return response()->json(['success' => true, 'data' => new AuctionResource($auction->fresh())]);
        });
    }

    public function createDiscoveryRound(Request $request, string $code): JsonResponse
    {
        $auction=Auction::where('code',$code)->firstOrFail(); $data=$request->validate(['start_at'=>'nullable|date','end_at'=>'required|date|after:start_at']);
        $round=RfqDiscoveryRound::create(['auction_id'=>$auction->id,'sequence'=>RfqDiscoveryRound::where('auction_id',$auction->id)->max('sequence')+1,'start_at'=>$data['start_at']??now(),'end_at'=>$data['end_at'],'benchmark_strategy'=>$auction->frozenConfig('rfq_benchmark_strategy','HIGHEST_VALID')]); return response()->json(['data'=>$round],201);
    }
    public function startDiscoveryRound(string $code, int $roundId): JsonResponse { $round=RfqDiscoveryRound::whereHas('auction',fn($q)=>$q->where('code',$code))->findOrFail($roundId); abort_unless($round->status==='draft',422,'Round cannot be started.'); $round->update(['status'=>'live','started_by'=>request()->user()->id,'start_at'=>$round->start_at??now()]); return response()->json(['data'=>$round->fresh()]); }
    public function submitDiscovery(Request $request,string $code,int $roundId): JsonResponse { $auction=Auction::where('code',$code)->firstOrFail(); $round=RfqDiscoveryRound::where('auction_id',$auction->id)->findOrFail($roundId); $vendor=$request->user()->vendor; abort_unless($vendor,403,'Vendor profile required.'); abort_unless($round->status==='live' && now()->between($round->start_at,$round->end_at),422,'Discovery round is not open.'); $data=$request->validate(['value'=>'required|numeric|min:0','idempotency_key'=>'required|string|max:100']); $existing=RfqDiscoverySubmission::where(['round_id'=>$round->id,'vendor_id'=>$vendor->id,'idempotency_key'=>$data['idempotency_key']])->first(); if($existing)return response()->json(['data'=>$existing]); $row=RfqDiscoverySubmission::create(['round_id'=>$round->id,'auction_id'=>$auction->id,'vendor_id'=>$vendor->id,'submitted_value'=>$data['value'],'server_received_at'=>now(),'idempotency_key'=>$data['idempotency_key']]); return response()->json(['data'=>$row],201); }
    public function closeDiscoveryRound(Request $request,string $code,int $roundId): JsonResponse { $round=RfqDiscoveryRound::whereHas('auction',fn($q)=>$q->where('code',$code))->with('submissions')->findOrFail($roundId); abort_unless($round->status==='live',422,'Round is not live.'); $round->update(['status'=>'closed','closed_by'=>$request->user()->id,'closed_at'=>now()]); $values=$round->submissions->pluck('submitted_value')->map(fn($v)=>(float)$v); return response()->json(['data'=>$round->fresh(),'summary'=>['lowest'=>$values->min(),'highest'=>$values->max(),'average'=>$values->avg(),'median'=>$values->sort()->values()->get(intdiv(max(0,$values->count()-1),2))]]); }

    /** Lightweight polling fallback for clients not on the websocket. */
    public function liveState(Request $request, string $code): JsonResponse
    {
        $user = $request->user();
        $isStaff = $user?->hasPermission('auction.live.view') && ! $user->hasRole('buyer', 'seller');
        $auction = Auction::where('code', $code)->with(['lots', 'configSnapshot', 'category'])->firstOrFail();
        $this->assertCanViewAuction($request, $auction);
        if ($auction->status === 'paused' && $auction->resume_at?->lte(now())) {
            $auction = app(\App\Services\AuctionScheduleService::class)->reconcile($auction);
        }
        $slot = $auction->slots()->where('status', 'active')->latest('sequence')->first();
        $serverTime = now();
        $activeBids = $auction->bids();
        if ($slot) {
            $activeBids->where('slot_id', $slot->id);
        }
        $activeBidCount = $activeBids->count();
        $lastActiveBid = $activeBids->latest('id')->first();
        $rankingService = app(\App\Services\AuctionBidRanking::class);
        $rankingQuery = $rankingService->query($auction, $slot);
        $rankedBids = (clone $rankingQuery)->limit(3)->get();
        $allBidsCount = $auction->bids()->count();
        $participantCount = (int) $auction->bids()->distinct('vendor_id')->count('vendor_id');
        $lastBid = $auction->bids()->latest('id')->first();
        $hardDuration = (int) $auction->frozenConfig(
            'maximum_auction_duration_minutes',
            GeneralSettings::int('maximum_auction_duration_minutes', 120),
        );
        // New live sessions use actual_started_at for the authoritative hard
        // stop. For legacy live rows without it, expose the stored end time
        // instead of inferring an already-expired deadline from old timestamps.
        $hardEnd = $auction->actual_started_at
            ? $auction->hardDeadline()
            : ($auction->schedule_end ?? $auction->schedule_start?->copy()->addMinutes($hardDuration));
        if ($hardEnd && $auction->schedule_end && $hardEnd->gt($auction->schedule_end)) {
            $hardEnd = $auction->schedule_end->copy();
        }
        $userVendorId = $user?->vendor_id;
        $own = $userVendorId ? (clone $rankingQuery)->where('vendor_id', $userVendorId)->first() : null;
        $current = $auction->current_highest !== null ? (float) $auction->current_highest : null;

        $canParticipate = $user && $user->hasRole('buyer') && $user->vendor
            && app(AuctionEligibilityService::class)->isParticipant($auction, $user->vendor)
            && app(AuctionEligibilityService::class)->eligible($auction, $user->vendor);
        $payload = [
            'auction_id' => $auction->id,
            'code' => $auction->code,
            'auction_code' => $auction->code,
            'title' => $auction->title,
            'company' => $auction->company,
            'category' => $auction->category?->name ?? $auction->material_type,
            'location' => $auction->location,
            'status' => $auction->status,
            'pause_message' => $auction->pause_message,
            'paused_at' => $auction->paused_at?->toIso8601String(),
            'resume_at' => $auction->resume_at?->toIso8601String(),
            'participation' => app(\App\Services\AuctionEligibilityService::class)->participationState($auction, $user?->vendor),
            'can_join' => $canParticipate && in_array($auction->status, ['live', 'extended', 'paused'], true),
            'can_bid' => $canParticipate && $auction->status === 'live',
            'direction' => $auction->direction,
            'starting_price_inr' => $auction->starting_price !== null ? (float) $auction->starting_price : null,
            'current_highest_inr' => $current,
            'current_lowest_inr' => $auction->isReverse() ? $current : null,
            'current_price_inr' => $current,
            'bid_increment_inr' => (float) $auction->bid_increment,
            'bidders' => $auction->bidders_count ?: $participantCount,
            'bid_count' => $activeBidCount,
            'total_bids' => $allBidsCount,
            'participant_count' => $participantCount,
            'eligible_participants' => $isStaff ? app(\App\Services\AuctionEligibilityService::class)->count($auction) : null,
            'connected_participants' => null,
            'last_bid' => $lastActiveBid ? [
                'amount_inr' => (float) $lastActiveBid->amount,
                'server_received_at' => $lastActiveBid->created_at?->toIso8601String(),
            ] : null,
            'last_bid_at' => $lastBid?->created_at?->toIso8601String(),
            'ranking' => $rankedBids->take(3)->values()->map(fn ($bid, $index) => [
                'rank' => ($auction->isReverse() ? 'L' : 'H').($index + 1),
                'amount_inr' => (float) $bid->amount,
                'server_received_at' => $bid->created_at?->toIso8601String(),
            ]),
            'own_last_bid' => $own ? ['amount_inr' => (float) $own->amount, 'server_received_at' => $own->created_at?->toIso8601String()] : null,
            'own_rank' => $own ? $rankingService->rank($rankingQuery, $own, $auction->isReverse()) : null,
            'schedule_end' => $auction->schedule_end?->toIso8601String(),
            'actual_started_at' => $auction->actual_started_at?->toIso8601String(),
            'hard_end_at' => $hardEnd?->toIso8601String(),
            'active_slot' => $slot ? [
                'id' => $slot->id,
                'sequence' => $slot->sequence,
                'type' => $slot->type,
                'started_at' => $slot->starts_at?->toIso8601String(),
                'starts_at' => $slot->starts_at?->toIso8601String(),
                'ends_at' => $slot->ends_at?->toIso8601String(),
                'cutoff_at' => $slot->cutoff_at?->toIso8601String(),
                'status' => $slot->status,
            ] : null,
            'seconds_remaining' => $slot?->ends_at
                ? max(0, ($auction->paused_at ?? $serverTime)->diffInSeconds($slot->ends_at, false))
                : null,
            'lots' => $auction->lots->map(fn ($l) => [
                'id' => $l->code,
                'current_bid_inr' => $l->current_bid !== null ? (float) $l->current_bid : null,
                'bidders' => $l->bidders_count,
            ]),
            'server_time' => $serverTime->toIso8601String(),
        ];

        // The controller needs the complete slot/config timeline. Public
        // bidders only need the active slot and server-safe market fields.
        if ($isStaff) {
            $slotStats = $auction->bids()->select('slot_id')
                ->selectRaw('COUNT(*) AS bid_count, MAX(id) AS last_id')
                ->groupBy('slot_id')->get()->keyBy('slot_id');
            $slotLastBids = \App\Models\Bid::whereIn('id', $slotStats->pluck('last_id'))
                ->get()->keyBy('id');
            $payload['configuration'] = $auction->configSnapshot?->config;
            $payload['slots'] = $auction->slots()->orderBy('sequence')->get()->map(fn ($item) => [
                'id' => $item->id, 'sequence' => $item->sequence, 'type' => $item->type,
                'started_at' => $item->starts_at?->toIso8601String(),
                'starts_at' => $item->starts_at?->toIso8601String(),
                'ends_at' => $item->ends_at?->toIso8601String(),
                'cutoff_at' => $item->cutoff_at?->toIso8601String(),
                'status' => $item->status, 'close_reason' => $item->close_reason,
                'bid_count' => (int) ($slotStats->get($item->id)?->bid_count ?? 0),
                'closing_price_inr' => $slotLastBids->get($slotStats->get($item->id)?->last_id)?->amount !== null
                    ? (float) $slotLastBids->get($slotStats->get($item->id)?->last_id)->amount
                    : null,
                'closed_at' => $item->closed_at?->toIso8601String(),
            ]);
            $vendorStats = $auction->bids()->select('vendor_id')
                ->selectRaw('COUNT(*) AS bid_count, MAX(created_at) AS last_bid_at')
                ->groupBy('vendor_id')->get()->keyBy('vendor_id');
            $vendorRanks = (clone $rankingQuery)->get()->pluck('vendor_id')->flip();
            $participantRows = $auction->emdTransactions()
                ->where('status', 'locked')
                ->with('vendor')
                ->get()
                ->unique('vendor_id')
                ->values()
                ->map(function ($emd) use ($vendorStats, $vendorRanks) {
                    $vendor = $emd->vendor;
                    $stats = $vendorStats->get($emd->vendor_id);
                    $rank = $vendorRanks->get($emd->vendor_id);

                    return [
                        'id' => $vendor?->code ?? $emd->vendor_id,
                        'name' => $vendor?->company_name,
                        'alias' => $vendor?->code,
                        'eligibility' => 'eligible',
                        'connection_state' => null,
                        'last_seen_at' => null,
                        'bid_count' => (int) ($stats?->bid_count ?? 0),
                        'last_bid_at' => $stats?->last_bid_at ? \Illuminate\Support\Carbon::parse($stats->last_bid_at)->toIso8601String() : null,
                        'current_rank' => $rank === null ? null : $rank + 1,
                    ];
                });
            $payload['participants'] = $participantRows;
            $slotIds = $auction->slots()->pluck('id');
            $bidIds = $auction->bids()->select('id');
            $payload['audit_events'] = AuditLog::query()
                ->where(function ($query) use ($auction, $slotIds, $bidIds) {
                    $query->where(function ($q) use ($auction) {
                        $q->where('entity_type', 'auction')->where('entity_id', (string) $auction->id);
                    })->orWhere(function ($q) use ($slotIds) {
                        $q->where('entity_type', 'auction_slot')->whereIn('entity_id', $slotIds);
                    })->orWhere(function ($q) use ($bidIds) {
                        $q->where('entity_type', 'bid')->whereIn('entity_id', $bidIds);
                    })->orWhere('meta->auction_id', $auction->id);
                })
                ->latest('created_at')->latest('id')->limit(50)->get()
                ->map(fn (AuditLog $event) => [
                    'id' => $event->code,
                    'at' => $event->created_at?->toIso8601String(),
                    'action' => $event->action,
                    'entity_type' => $event->entity_type,
                    'entity_id' => $event->entity_id,
                    'user' => $event->user_name,
                    'role' => $event->role,
                    'meta' => $event->meta,
                ]);
            $payload['initial_slot_minutes'] = $auction->frozenConfig('initial_slot_minutes');
            $payload['continuation_slot_minutes'] = $auction->frozenConfig('continuation_slot_minutes');
            $payload['maximum_auction_duration_minutes'] = $auction->frozenConfig('maximum_auction_duration_minutes');
            $payload['last_bid_at'] = $lastBid?->created_at?->toIso8601String();
        }

        return response()->json($payload);
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $r = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'title' => [$r, 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string'],
            'company' => ['sometimes', 'string', 'max:180'],
            'client_code' => ['sometimes', 'nullable', 'string', 'max:80'],
            'organization_code' => ['sometimes', 'nullable', 'string', 'exists:organizations,code'],
            'plant' => ['sometimes', 'nullable', 'string', 'max:180'],
            'warehouse' => ['sometimes', 'nullable', 'string', 'max:180'],
            'warehouse_details' => ['sometimes', 'nullable', 'array'],
            'warehouse_details.address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'warehouse_details.city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'warehouse_details.state' => ['sometimes', 'nullable', 'string', 'max:120'],
            'warehouse_details.pincode' => ['sometimes', 'nullable', 'string', 'size:6', new IndianPincode()],
            'warehouse_details.contact' => ['sometimes', 'nullable', 'string', 'max:120'],
            'location' => ['sometimes', 'nullable', 'string', 'max:180'],
            'category' => ['sometimes', 'nullable', 'string'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
            'subcategory_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
            'lot_type' => ['sometimes', Rule::in(['single', 'lot_wise'])],
            'direction' => ['sometimes', Rule::in(['forward', 'reverse'])],
            'material_type' => ['sometimes', 'nullable', 'string', 'max:180'],
            'quantity' => ['sometimes', 'nullable', 'string', 'max:60'],
            'uom' => ['sometimes', Rule::in(['MT', 'KG', 'Nos.'])],
            'reserve_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'reserve_na' => ['sometimes', 'boolean'],
            'starting_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'bid_increment' => ['sometimes', 'numeric', 'min:0'],
            'emd_amount' => ['sometimes', 'numeric', 'min:0'],
            'status' => ['sometimes', Rule::in(['draft', 'pending_approval'])],
            // Drafts may be staged with an already-open start time (useful for
            // immediate/test auctions). Once an auction is being edited after
            // creation, the existing schedule is also allowed to remain in the
            // past; the publish/review workflow controls when it becomes live.
            'schedule_start' => array_filter(['sometimes', 'nullable', 'date', $partial || $request->input('status') === 'draft' ? null : 'after:now']),
            'registration_end' => ['sometimes', 'nullable', 'date', 'before_or_equal:schedule_start'],
            'schedule_end' => array_filter([
                $partial ? 'sometimes' : 'required_with:schedule_start',
                'nullable',
                'date',
                'after:schedule_start',
                $partial ? null : 'after:now',
            ]),
            'inspection' => ['sometimes', 'nullable', 'string'],
            'inspection_date' => ['sometimes', 'nullable', 'string', 'max:60'],
            'inspection_time' => ['sometimes', 'nullable', 'string', 'max:60'],
            'inspection_location' => ['sometimes', 'nullable', 'string', 'max:180'],
            'guidelines_doc' => ['sometimes', 'nullable', 'string', 'max:255'],
            'terms' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'payment_terms' => ['sometimes', 'nullable', 'string', 'max:255'],
            'lifting_period' => ['sometimes', 'nullable', 'string', 'max:30'],
            'lifting_unit' => ['sometimes', Rule::in(['Days', 'Weeks'])],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:20', new IndianMobileNumber()],
            'contact_email' => ['sometimes', 'nullable', 'email'],
            'photos' => ['sometimes', 'array'],
            'photos.*' => ['string'],
            'sub_lots' => ['sometimes', 'array'],
            'sub_lots.*.name' => ['sometimes', 'nullable', 'string', 'max:180'],
            'sub_lots.*.quantity' => ['sometimes', 'nullable', 'string', 'max:60'],
            'sub_lots.*.uom' => ['sometimes', Rule::in(['MT', 'KG', 'Nos.'])],
            'sub_lots.*.reserve_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);
    }

    private function attributes(array $data, bool $partial = false): array
    {
        $attrs = collect($data)->except(['sub_lots', 'photos', 'category', 'organization_code', 'status', 'subcategory_id', 'category_id', 'client_code'])->all();

        if (array_key_exists('subcategory_id', $data) && $data['subcategory_id']) {
            $attrs['subcategory_id'] = $data['subcategory_id'];
        }

        if (array_key_exists('category_id', $data) && $data['category_id']) {
            $attrs['category_id'] = (int) $data['category_id'];
        } elseif (array_key_exists('category', $data) && $data['category']) {
            $attrs['category_id'] = Category::where('slug', $data['category'])
                ->orWhere('name', $data['category'])
                ->value('id');
        }

        // A client may name a subcategory in `category` (or pass the child's id).
        // Normalise to parent + child so category-scoped lookups — templates,
        // terms and listing filters — resolve against the top-level category.
        if (! empty($attrs['category_id'])) {
            $resolved = Category::find($attrs['category_id']);
            if ($resolved?->parent_id) {
                $attrs['subcategory_id'] = $attrs['subcategory_id'] ?? $resolved->id;
                $attrs['category_id'] = $resolved->parent_id;
            }
        }

        if (array_key_exists('organization_code', $data) && $data['organization_code']) {
            $attrs['organization_id'] = \App\Models\Organization::where('code', $data['organization_code'])->value('id');
        }

        // Workflow transitions must use submit/review/publish actions, which
        // validate readiness and record the submission version and audit.

        foreach (['schedule_start', 'schedule_end', 'registration_end'] as $dateField) {
            if (array_key_exists($dateField, $attrs)) {
                $attrs[$dateField] = $attrs[$dateField]
                    ? Carbon::parse($attrs[$dateField])->utc()
                    : null;
            }
        }

        return $attrs;
    }

    public function notes(Request $request, string $code): JsonResponse
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        $this->assertCanViewAuction($request, $auction);

        return response()->json([
            'data' => $auction->notes()->limit(50)->get()->map(fn ($n) => [
                'id' => $n->id,
                'note' => $n->note,
                'user_name' => $n->user_name,
                'role' => $n->role,
                'created_at' => $n->created_at?->toIso8601String(),
            ]),
        ]);
    }

    public function storeNote(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:2', 'max:2000']]);
        $auction = Auction::where('code', $code)->firstOrFail();
        $user = $request->user();

        $note = $auction->notes()->create([
            'user_id' => $user?->id,
            'user_name' => $user?->name ?? 'Admin Staff',
            'role' => $user?->role ?? 'staff',
            'note' => trim($data['note']),
        ]);

        AuditLogger::write("Added internal note on {$auction->code}", 'Auction', $auction->code, [
            'note_id' => $note->id,
        ]);

        return response()->json([
            'data' => [
                'id' => $note->id,
                'note' => $note->note,
                'user_name' => $note->user_name,
                'role' => $note->role,
                'created_at' => $note->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    private function assertCanViewAuction(Request $request, Auction $auction): void
    {
        if (in_array((string) $auction->status, ['published', 'live', 'extended', 'paused', 'closed'], true)
            || ($auction->status === 'pending_readiness' && $auction->published_at)) {
            return;
        }
        $user = $request->user();
        abort_unless(
            $user && ($user->hasPermission('auctions.approve') || $auction->submitted_by === $user->id
                || ($user->hasRole('seller') && $user->organization_id !== null && $auction->organization_id === $user->organization_id)),
            404,
            'Auction not found.',
        );
    }

    private function assertCompleteCommercialSchedule(Auction $auction): void
    {
        abort_unless(
            $auction->schedule_start && $auction->schedule_end && $auction->schedule_end->greaterThan($auction->schedule_start),
            422,
            'Valid scheduled start and end times (with end after start) are required before leaving draft.',
        );
        abort_unless(
            $auction->reserve_na || (float) $auction->reserve_price > 0,
            422,
            'A positive reserve price (or reserve N/A flag) is required.',
        );
        if (! $auction->reserve_na) {
            abort_if($auction->lots()->whereNotNull('reserve_price')->where('reserve_price', '<=', 0)->exists(),
                422, 'Each entered lot reserve must be positive.');
        }
        abort_unless(
            (float) $auction->bid_increment > 0,
            422,
            'A positive bid increment is required.',
        );
    }

    private function assertScheduleWindowValid(mixed $start, mixed $end, bool $isCreate): void
    {
        if (! $start && ! $end) {
            return;
        }
        $startDt = $start ? ($start instanceof Carbon ? $start : Carbon::parse($start)->utc()) : null;
        $endDt = $end ? ($end instanceof Carbon ? $end : Carbon::parse($end)->utc()) : null;

        if ($startDt && ! $endDt) {
            throw ValidationException::withMessages([
                'schedule_end' => 'Scheduled end time is required when a start time is provided.',
            ]);
        }
        if ($startDt && $endDt && $endDt->lessThanOrEqualTo($startDt)) {
            throw ValidationException::withMessages([
                'schedule_end' => 'Scheduled end time must be strictly after the start time.',
            ]);
        }
        if ($isCreate && $endDt && $endDt->lessThanOrEqualTo(now()->utc())) {
            throw ValidationException::withMessages([
                'schedule_end' => 'Scheduled end time must be in the future.',
            ]);
        }
    }

    private function syncLots(Auction $auction, array $lots): void
    {
        foreach (array_values($lots) as $i => $lot) {
            Lot::create([
                'code' => sprintf('%s-L%d', $auction->code, $i + 1),
                'auction_id' => $auction->id,
                'name' => $lot['name'] ?? sprintf('Lot %d', $i + 1),
                'quantity' => $lot['quantity'] ?? null,
                'uom' => $lot['uom'] ?? $lot['unit'] ?? $auction->uom ?? 'MT',
                'reserve_price' => $lot['reserve_price'] ?? null,
            ]);
        }
    }

    private function syncPhotos(Auction $auction, array $photos): void
    {
        foreach (array_values($photos) as $i => $url) {
            $auction->photos()->create(['url' => $url, 'sort_order' => $i]);
        }
    }

    private function authorizeOwnerOrStaff(Request $request, Auction $auction): void
    {
        $user = $request->user();
        abort_unless($user && ($user->hasPermission('auctions.approve') || $auction->submitted_by === $user->id), 403, 'You may only manage your own auctions.');
    }
}
