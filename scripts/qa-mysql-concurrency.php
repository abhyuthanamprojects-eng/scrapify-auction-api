<?php
// Run only against the disposable localhost QA database described in the report.
use App\Events\BidPlaced;
use App\Models\Auction;
use App\Models\Bid;
use App\Models\User;
use App\Models\Vendor;
use App\Services\BiddingService;
use App\Services\WalletService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = config('database.connections.mysql');
if (config('database.default') !== 'mysql' || $db['host'] !== '127.0.0.1'
    || (string) $db['port'] !== '33316' || $db['database'] !== 'scrapify_qa') {
    fwrite(STDERR, "Refusing to run outside the isolated QA database.\n");
    exit(2);
}
Event::fake([BidPlaced::class]);
if (($argv[1] ?? '') === 'worker') {
    [, , $auctionId, $vendorId, $userId, $start] = $argv;
    $auction = Auction::findOrFail($auctionId);
    $vendor = Vendor::findOrFail($vendorId);
    $user = User::findOrFail($userId);
    while (microtime(true) < (float) $start) {
        usleep(1000);
    }
    try {
        app(BiddingService::class)->place($auction, $vendor, $user, 50000, null, null, false, 'qa-race-'.$vendorId);
        echo "accepted\n";
    } catch (ValidationException $e) {
        echo "rejected\n";
    }
    exit;
}

$auction = Auction::create(['title' => 'Isolated concurrent QA', 'company' => 'QA',
    'status' => 'live', 'direction' => 'forward', 'starting_price' => 50000,
    'bid_increment' => 1000, 'emd_amount' => 1000, 'actual_started_at' => now()->subMinute(),
    'schedule_end' => now()->addHour()]);
\App\Models\AuctionSlot::create(['auction_id' => $auction->id, 'sequence' => 1,
    'type' => 'initial', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(),
    'cutoff_at' => now()->addMinutes(59), 'status' => 'active']);
$buyerCount = filter_var(getenv('QA_BUYERS') ?: 2, FILTER_VALIDATE_INT);
if (! $buyerCount || $buyerCount < 2 || $buyerCount > 100) {
    fwrite(STDERR, "QA_BUYERS must be between 2 and 100.\n");
    exit(2);
}
$buyers = [];
foreach (range(1, $buyerCount) as $i) {
    $user = User::factory()->create(['role' => 'buyer', 'status' => 'active',
        'email' => 'race-'.$auction->id.'-'.$i.'@example.test']);
    $vendor = Vendor::create(['user_id' => $user->id, 'company_name' => 'QA '.$i,
        'contact_name' => 'QA', 'email' => $user->email, 'phone' => '9999999999', 'status' => 'approved']);
    $user->update(['vendor_id' => $vendor->id]);
    $wallet = app(WalletService::class)->forUser($user);
    app(WalletService::class)->credit($wallet, 'add_money', 100000, ['note' => 'isolated QA']);
    $buyers[] = [$vendor->id, $user->id];
}
$start = sprintf('%.6f', microtime(true) + max(2, $buyerCount / 4));
$workers = [];
foreach ($buyers as [$vendorId, $userId]) {
    $process = new Process([PHP_BINARY, __FILE__, 'worker', (string) $auction->id,
        (string) $vendorId, (string) $userId, $start], base_path());
    $process->setTimeout(60);
    $process->start();
    $workers[] = $process;
}
$results = [];
foreach ($workers as $process) {
    $process->wait();
    if (! $process->isSuccessful()) {
        fwrite(STDERR, $process->getErrorOutput().$process->getOutput());
        exit(1);
    }
    $results[] = trim($process->getOutput());
}
sort($results);
$count = Bid::where('auction_id', $auction->id)->count();
echo json_encode(['auction' => $auction->code, 'workers' => $results, 'stored_bids' => $count])."\n";
exit($results === array_merge(['accepted'], array_fill(0, $buyerCount - 1, 'rejected')) && $count === 1 ? 0 : 1);
