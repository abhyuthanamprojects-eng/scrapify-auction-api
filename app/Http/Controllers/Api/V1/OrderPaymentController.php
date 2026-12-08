<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class OrderPaymentController extends Controller
{
    public const GATEWAY = 'auction_order_transfer';

    public function submit(Request $request, string $code): JsonResponse
    {
        $order = Order::where('code', $code)->firstOrFail();
        abort_unless((int) $order->user_id === (int) $request->user()->id, 403);
        if (is_string($request->input('transaction_id'))) {
            $request->merge(['transaction_id' => strtoupper(trim($request->input('transaction_id')))]);
        }
        $data = $request->validate([
            'transaction_id' => ['required', 'string', 'max:120', 'regex:/^[A-Z0-9][A-Z0-9.\/_-]*$/'],
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);
        abort_unless($order->status === 'awaiting_payment' && $order->balance_due > 0, 422, 'This order has no payable balance.');
        $path = $request->file('proof')->store('auction-order-payments', 'local');
        abort_unless($path, 503, 'Payment proof could not be stored.');
        try {
            $payment = DB::transaction(function () use ($order, $data, $path) {
                $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                abort_unless($locked->status === 'awaiting_payment' && $locked->balance_due > 0, 422, 'This order has no payable balance.');
                abort_if($locked->payments()->where('gateway', self::GATEWAY)->where('status', 'pending')->exists(), 409, 'Payment proof is already under review.');
                return $locked->payments()->create([
                    'reference' => 'ORDER-'.Str::uuid(),
                    'order_transfer_reference' => $data['transaction_id'],
                    'amount' => $locked->balance_due,
                    'method' => 'Manual transfer',
                    'gateway' => self::GATEWAY,
                    'status' => 'pending',
                    'meta' => ['transaction_id' => $data['transaction_id'], 'proof_path' => $path],
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            if ($exception instanceof UniqueConstraintViolationException) {
                abort(422, 'This transaction reference is already recorded.');
            }
            throw $exception;
        }

        return response()->json(['payment' => self::present($payment)], 201);
    }

    public function index(): JsonResponse
    {
        $page = Payment::where('gateway', self::GATEWAY)
            ->where('status', 'pending')->with('payable')->latest('id')->paginate(25);
        return response()->json([
            'data' => $page->getCollection()->map(fn (Payment $payment) => self::present($payment) + [
                'order_code' => $payment->payable?->code,
            ]),
            'last_page' => $page->lastPage(),
        ]);
    }

    public function proof(int $id): StreamedResponse
    {
        $payment = Payment::where('gateway', self::GATEWAY)->findOrFail($id);
        $path = $payment->meta['proof_path'];
        abort_unless(Storage::disk('local')->exists($path), 404);
        return Storage::disk('local')->download($path, basename($path), ['Cache-Control' => 'private, no-store']);
    }

    public function review(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'received_amount' => ['required_if:decision,approve', 'numeric', 'min:0.01', 'decimal:0,2'],
            'reason' => ['required_if:decision,reject', 'string', 'max:500'],
        ]);
        $payment = Payment::where('gateway', self::GATEWAY)->findOrFail($id);
        $payment = DB::transaction(function () use ($payment, $data, $request) {
            $order = Order::whereKey($payment->payable_id)->lockForUpdate()->firstOrFail();
            $payment = $order->payments()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_unless($payment->status === 'pending', 409, 'This proof has already been reviewed.');
            $meta = $payment->meta + [
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now()->toIso8601String(),
            ];
            if ($data['decision'] === 'reject') {
                $meta['rejection_reason'] = $data['reason'];
                $payment->update(['status' => 'rejected', 'order_transfer_reference' => null, 'meta' => $meta]);
            } else {
                abort_unless($order->status === 'awaiting_payment' && $order->balance_due === $payment->amount
                    && number_format((float) $data['received_amount'], 2, '.', '') === $payment->amount,
                    422, 'The received amount must match the current order balance.');
                $payment->update(['status' => 'success', 'paid_at' => now(), 'meta' => $meta]);
                $order->update(['status' => 'paid', 'paid_at' => now(), 'balance_due' => 0]);
            }
            return $payment;
        });

        return response()->json(['payment' => self::present($payment)]);
    }

    public static function present(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'amount_inr' => (float) $payment->amount,
            'status' => $payment->status,
            'transaction_id' => $payment->meta['transaction_id'] ?? null,
            'rejection_reason' => $payment->meta['rejection_reason'] ?? null,
        ];
    }
}
