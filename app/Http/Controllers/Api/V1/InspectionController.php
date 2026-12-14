<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Auction;
use App\Models\GatePass;
use App\Models\InspectionBooking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InspectionController extends Controller
{
    public function index(Request $request, string $code): JsonResponse
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        $user = $request->user();
        $isStaff = $user?->hasPermission('auctions.approve') || $user?->hasPermission('orders.manage');
        $isSellerOwner = $user?->hasRole('seller') && (int) $auction->submitted_by === (int) $user->id;

        abort_unless($isStaff || $isSellerOwner || $user?->vendor_id, 403, 'You are not authorized to view inspections.');

        $query = InspectionBooking::where('auction_id', $auction->id)
            ->with(['vendor', 'gatePass'])
            ->orderBy('slot_date');

        if (! $isStaff && ! $isSellerOwner) {
            $query->where('vendor_id', $user->vendor_id);
        }

        $bookings = $query->get();

        return response()->json([
            'success' => true,
            'data' => $bookings,
        ]);
    }

    public function book(Request $request, string $code): JsonResponse
    {
        $auction = Auction::where('code', $code)->firstOrFail();
        $user = $request->user();
        $vendor = $user->vendor;

        if (! $vendor) {
            return response()->json(['success' => false, 'message' => 'Vendor profile required to book an inspection.'], 403);
        }

        $validated = $request->validate([
            'visitor_name' => 'required|string|max:120',
            'visitor_mobile' => 'required|string|max:20',
            'visitor_govt_id' => 'required|string|max:40',
            'vehicle_number' => 'nullable|string|max:30',
            'number_of_visitors' => 'nullable|integer|min:1|max:10',
            'slot_date' => 'required|date',
            'slot_time' => 'required|string',
            'notes' => 'nullable|string',
        ]);

        $booking = InspectionBooking::create([
            'code' => InspectionBooking::nextCode(),
            'auction_id' => $auction->id,
            'vendor_id' => $vendor->id,
            'user_id' => $user->id,
            'visitor_name' => $validated['visitor_name'],
            'visitor_mobile' => $validated['visitor_mobile'],
            'visitor_govt_id' => $validated['visitor_govt_id'],
            'vehicle_number' => $validated['vehicle_number'] ?? null,
            'number_of_visitors' => $validated['number_of_visitors'] ?? 1,
            'slot_date' => $validated['slot_date'],
            'slot_time' => $validated['slot_time'],
            'status' => 'confirmed',
            'notes' => $validated['notes'] ?? null,
        ]);

        // Auto-generate Gate Pass with QR Token using a locked prefix scan.
        $gatePass = DB::transaction(function () use ($auction, $booking, $vendor, $validated) {
            $prefix = 'GP-'.now()->year.'-';
            $nextNumber = (GatePass::where('pass_number', 'like', $prefix.'%')
                ->lockForUpdate()
                ->pluck('pass_number')
                ->map(fn (string $value) => (int) preg_replace('/\D/', '', substr($value, strlen($prefix))))
                ->max() ?? 0) + 1;
            $passNumber = $prefix.str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
            $qrToken = 'SCRAPIFY-GP-'.$auction->code.'-'.strtoupper(Str::random(6));

            return GatePass::create([
                'pass_number' => $passNumber,
                'qr_token' => $qrToken,
                'type' => 'inspection',
                'auction_id' => $auction->id,
                'inspection_booking_id' => $booking->id,
                'vendor_id' => $vendor->id,
                'visitor_name' => $validated['visitor_name'],
                'company_name' => $vendor->company_name,
                'facility_name' => $auction->plant ?? $auction->location ?? 'Main Yard',
                'vehicle_number' => $validated['vehicle_number'] ?? null,
                'valid_from' => now()->startOfDay(),
                'valid_until' => now()->addDays(7)->endOfDay(),
                'status' => 'active',
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Inspection booked and Gate Pass generated.',
            'data' => [
                'booking' => $booking,
                'gate_pass' => $gatePass,
            ],
        ], 201);
    }

    public function verifyGatePass(string $qrToken): JsonResponse
    {
        $pass = GatePass::where('qr_token', $qrToken)
            ->with(['auction:id,code,title'])
            ->first();

        if (! $pass) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or unverified Gate Pass QR token.',
                'error' => ['code' => 'GATE_PASS_NOT_FOUND'],
            ], 404);
        }

        // Public verification endpoint returns only non-PII pass validity details.
        return response()->json([
            'success' => true,
            'data' => [
                'pass_number' => $pass->pass_number,
                'qr_token' => $pass->qr_token,
                'type' => $pass->type,
                'facility_name' => $pass->facility_name,
                'status' => $pass->status,
                'valid_from' => $pass->valid_from?->toIso8601String(),
                'valid_until' => $pass->valid_until?->toIso8601String(),
                'scanned_at' => $pass->scanned_at?->toIso8601String(),
                'auction' => $pass->auction ? [
                    'code' => $pass->auction->code,
                    'title' => $pass->auction->title,
                ] : null,
            ],
        ]);
    }

    public function scanGatePass(Request $request, string $qrToken): JsonResponse
    {
        $pass = GatePass::with('auction')->where('qr_token', $qrToken)->firstOrFail();
        $user = $request->user();
        $isStaff = $user?->hasPermission('orders.manage') || $user?->hasPermission('auctions.approve');
        $isSellerOwner = $user?->hasRole('seller') && $pass->auction && (int) $pass->auction->submitted_by === (int) $user->id;

        abort_unless($isStaff || $isSellerOwner, 403, 'You are not authorized to scan this gate pass.');

        if ($pass->status === 'used') {
            return response()->json([
                'success' => false,
                'message' => 'Gate Pass has already been used on '.$pass->scanned_at,
                'error' => ['code' => 'GATE_PASS_ALREADY_USED'],
            ], 400);
        }

        $pass->update([
            'status' => 'used',
            'scanned_at' => now(),
            'scanned_by' => $user?->id,
        ]);

        if ($pass->booking) {
            $pass->booking->update(['status' => 'attended']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Gate Pass verified and scanned at plant gate.',
            'data' => $pass,
        ]);
    }
}
