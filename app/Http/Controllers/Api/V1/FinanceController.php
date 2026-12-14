<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\EmdTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SettlementLedgerEntry;
use App\Models\Vendor;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Http\JsonResponse;

class FinanceController extends Controller
{
    public function summary(): JsonResponse
    {
        $totalWalletBalance = (float) Wallet::sum('balance');
        $totalLockedEmd = (float) Wallet::sum('locked');

        $totalPaymentsReceived = (float) Payment::where('status', 'success')->sum('amount');
        $pendingPayments = (float) Payment::where('status', 'pending')->sum('amount');

        $emdLocked = (float) EmdTransaction::where('status', 'locked')->sum('amount');
        $emdReleased = (float) EmdTransaction::where('status', 'released')->sum('amount');
        $emdForfeited = (float) EmdTransaction::where('status', 'forfeited')->sum('amount');

        $ordersAwaitingPayment = Order::where('status', 'awaiting_payment')->count();
        $totalOutstandingBalance = (float) Order::where('status', 'awaiting_payment')->sum('balance_due');

        $recentTransactions = WalletTransaction::with('wallet.user')
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn ($t) => [
                'id' => $t->id,
                'user' => $t->wallet?->user?->name,
                'type' => $t->type,
                'amount_inr' => (float) $t->amount,
                'balance_after_inr' => (float) $t->balance_after,
                'note' => $t->note,
                'at' => $t->created_at?->toIso8601String(),
            ]);

        $payments = Payment::with('payable')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(function (Payment $p): array {
                $payable = $p->payable;
                $eventCode = $payable instanceof Order
                    ? ($payable->auction?->code ?? '')
                    : (string) ($p->meta['target_code'] ?? '');
                $vendorName = match (true) {
                    $payable instanceof Order => $payable->vendor?->company_name ?? '—',
                    $payable instanceof Vendor => $payable->company_name ?? '—',
                    default => $payable?->name ?? '—',
                };
                $customerName = $payable instanceof Order
                    ? ($payable->auction?->company ?? '—')
                    : 'Platform';

                return [
                    'id' => $p->reference ?: (string) $p->id,
                    'type' => (string) ($p->meta['purpose'] ?? $p->gateway ?? 'Payment'),
                    'auction_code' => $eventCode,
                    'vendor_name' => $vendorName,
                    'customer_name' => $customerName,
                    'amount' => (float) $p->amount,
                    'provider' => $p->gateway ?: ($p->method ?? 'Manual'),
                    'status' => ucfirst((string) $p->status),
                    'created_at' => $p->created_at?->toIso8601String() ?? '',
                ];
            })
            ->values();

        $refunds = SettlementLedgerEntry::with(['vendor', 'auction'])
            ->where('operation_type', 'EMD_REFUND_QUEUED')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (SettlementLedgerEntry $entry) => [
                'id' => 'REF-'.$entry->id,
                'vendorName' => $entry->vendor?->company_name ?? '—',
                'eventId' => $entry->auction?->code ?? '',
                'amount' => (float) $entry->amount,
                'reason' => $entry->reason ?? 'EMD refund',
                'dueDate' => $entry->created_at?->addDays(3)->toIso8601String() ?? '',
                'status' => match (strtolower((string) $entry->status)) {
                    'completed' => 'Refunded',
                    'refund_processing' => 'Processing',
                    default => 'Pending',
                },
                'failureReason' => null,
            ])
            ->values();

        $orders = Order::with(['auction', 'vendor'])
            ->latest('id')
            ->limit(50)
            ->get();

        $settlements = $orders->map(fn (Order $o) => [
            'id' => 'STL-'.$o->code,
            'customerName' => $o->auction?->company ?? '—',
            'eventId' => $o->auction?->code ?? '',
            'gross' => (float) $o->winning_amount,
            'fee' => 0.0,
            'tax' => (float) $o->gst_amount + (float) $o->tcs_amount,
            'net' => (float) $o->total_amount,
            'ageDays' => $o->created_at ? (int) $o->created_at->diffInDays(now()) : 0,
            'status' => in_array($o->status, ['paid', 'pickup_scheduled', 'picked_up', 'completed'], true) ? 'Paid' : 'Pending',
        ])->values();

        $invoices = $orders->map(fn (Order $o) => [
            'id' => 'INV-'.$o->code,
            'party' => $o->vendor?->company_name ?? '—',
            'type' => 'Order Settlement',
            'amount' => (float) $o->total_amount,
            'gst' => (float) $o->gst_amount,
            'issued' => $o->created_at?->toIso8601String() ?? '',
            'due' => $o->payment_due_at?->toIso8601String() ?? ($o->created_at?->toIso8601String() ?? ''),
            'status' => match (true) {
                $o->paid_at !== null || in_array($o->status, ['paid', 'pickup_scheduled', 'picked_up', 'completed'], true) => 'Paid',
                $o->payment_due_at && $o->payment_due_at->isPast() => 'Overdue',
                default => 'Issued',
            },
        ])->values();

        $reconciliation = Payment::whereIn('status', ['failed', 'rejected'])
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (Payment $p) => [
                'id' => 'REC-'.$p->id,
                'kind' => ucfirst((string) $p->status).' Payment Proof',
                'reference' => $p->order_transfer_reference ?? $p->reference,
                'platformAmount' => (float) $p->amount,
                'providerAmount' => 0.0,
                'variance' => (float) $p->amount,
                'provider' => $p->gateway ?: ($p->method ?? 'Manual'),
                'status' => 'Open',
            ])
            ->values();

        return response()->json([
            'summary' => [
                'total_wallet_balance_inr' => $totalWalletBalance,
                'total_locked_emd_inr' => $totalLockedEmd,
                'available_balance_inr' => $totalWalletBalance - $totalLockedEmd,
                'total_payments_received_inr' => $totalPaymentsReceived,
                'pending_payments_inr' => $pendingPayments,
                'emd_locked_inr' => $emdLocked,
                'emd_released_inr' => $emdReleased,
                'emd_forfeited_inr' => $emdForfeited,
                'orders_awaiting_payment' => $ordersAwaitingPayment,
                'outstanding_balance_inr' => $totalOutstandingBalance,
            ],
            'recent_transactions' => $recentTransactions,
            'payments' => $payments,
            'refunds' => $refunds,
            'settlements' => $settlements,
            'invoices' => $invoices,
            'reconciliation' => $reconciliation,
        ]);
    }
}
