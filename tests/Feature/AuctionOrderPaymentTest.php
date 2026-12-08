<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Order;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AuctionResultService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuctionOrderPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_finance_can_verify_an_uploaded_receipt_for_the_order_balance(): void
    {
        Storage::fake('local');
        $buyer = User::factory()->create(['role' => 'buyer', 'status' => 'active']);
        $vendor = Vendor::create(['user_id' => $buyer->id, 'company_name' => 'Buyer', 'contact_name' => 'Buyer', 'email' => $buyer->email, 'phone' => '9999999999', 'status' => 'approved']);
        $buyer->update(['vendor_id' => $vendor->id]);
        $auction = Auction::create(['title' => 'Auction', 'company' => 'Scrapify', 'status' => 'closed', 'direction' => 'forward']);
        $order = Order::create(['auction_id' => $auction->id, 'vendor_id' => $vendor->id, 'user_id' => $buyer->id, 'winning_amount' => 500, 'balance_due' => 500]);
        $url = "/api/v1/orders/{$order->code}";
        Sanctum::actingAs($buyer);
        $this->postJson("$url/pay", ['method' => 'manual', 'reference' => 'UTR-001'])->assertUnprocessable();
        $this->postJson('/api/v1/payments/manual', ['purpose' => 'order_payment'])->assertUnprocessable();
        $submit = fn () => $this->post("$url/pay", [
            'transaction_id' => ' utr-001 ',
            'proof' => UploadedFile::fake()->create('receipt.pdf', 20, 'application/pdf'),
        ]);
        $id = $submit()->assertCreated()->assertJsonPath('payment.status', 'pending')->json('payment.id');
        $this->assertNull($order->fresh()->paid_at);
        $this->assertSame('500.00', $order->fresh()->balance_due);
        $this->postJson("$url/pickup", ['window_start' => now()->addDay()->toIso8601String(), 'window_end' => now()->addDays(2)->toIso8601String()])->assertUnprocessable();
        $submit()->assertConflict();
        $otherOrder = Order::create(['auction_id' => $auction->id, 'vendor_id' => $vendor->id, 'user_id' => $buyer->id, 'winning_amount' => 500, 'balance_due' => 500]);
        $this->post("/api/v1/orders/{$otherOrder->code}/pay", [
            'transaction_id' => 'UTR-001',
            'proof' => UploadedFile::fake()->create('receipt.pdf', 20, 'application/pdf'),
        ])->assertUnprocessable();
        $this->getJson($url)->assertOk()->assertJsonPath('order.payment_submission.transaction_id', 'UTR-001');
        $this->getJson('/api/v1/orders')->assertOk()->assertJsonPath('data.1.payment_submission.status', 'pending');

        $review = "/api/v1/admin/order-payments/$id";
        Sanctum::actingAs(User::factory()->create(['role' => 'auditor', 'status' => 'active']));
        $this->get("$review/proof")->assertForbidden();
        $this->postJson("$review/review", ['decision' => 'approve', 'received_amount' => '500'])->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'finance_manager', 'status' => 'active']));
        $this->getJson('/api/v1/admin/order-payments')->assertOk()->assertJsonPath('data.0.order_code', $order->code);
        $this->get("$review/proof")->assertOk()->assertDownload();
        $this->postJson("$review/review", ['decision' => 'approve', 'received_amount' => '499.99'])->assertUnprocessable();
        $this->postJson("$review/review", ['decision' => 'reject', 'reason' => 'Receipt was unreadable'])->assertOk();
        Sanctum::actingAs($buyer);
        $this->getJson($url)->assertJsonPath('order.payment_submission.rejection_reason', 'Receipt was unreadable');
        $id = $submit()->assertCreated()->json('payment.id');
        Sanctum::actingAs(User::factory()->create(['role' => 'finance_manager', 'status' => 'active']));
        $review = "/api/v1/admin/order-payments/$id/review";
        $this->postJson($review, ['decision' => 'approve', 'received_amount' => '500.00'])->assertOk();
        $this->postJson($review, ['decision' => 'approve', 'received_amount' => '500.00'])->assertConflict();
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame('0.00', $order->fresh()->balance_due);
    }

    public function test_live_result_finalization_does_not_issue_an_award_below_reserve(): void
    {
        $buyer = User::factory()->create(['role' => 'buyer']);
        $vendor = Vendor::create(['user_id' => $buyer->id, 'company_name' => 'Buyer', 'contact_name' => 'Buyer', 'email' => $buyer->email, 'phone' => '9999999999', 'status' => 'approved']);
        $auction = Auction::create(['title' => 'Reserve auction', 'company' => 'Scrapify', 'status' => 'closed', 'direction' => 'forward', 'reserve_price' => 1000, 'actual_started_at' => now()->subHour()]);
        $auction->bids()->create(['user_id' => $buyer->id, 'vendor_id' => $vendor->id, 'vendor_name' => 'Buyer', 'amount' => 500]);
        $result = app(AuctionResultService::class)->finalize($auction);
        $this->assertSame('reserve_not_met', $result->status);
        $this->assertNull($result->winner_vendor_id);
        $this->assertDatabaseMissing('awards', ['auction_id' => $auction->id]);
    }
}
