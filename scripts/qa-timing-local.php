<?php

// Disposable localhost fixture and concurrent bid worker. Never use with a shared database.
use App\Models\Auction;
use App\Models\AuctionConfigSnapshot;
use App\Models\AuctionSlot;
use App\Models\BusinessVerification;
use App\Models\User;
use App\Models\Vendor;
use App\Services\BiddingService;
use App\Services\EmdService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = config('database.connections.mysql');
if (! app()->environment('local') || config('database.default') !== 'mysql' || $db['host'] !== '127.0.0.1'
    || (string) $db['port'] !== '33316' || $db['database'] !== 'scrapify_qa') {
    fwrite(STDERR, "Refusing to run outside the isolated localhost QA database.\n");
    exit(2);
}

if (($argv[1] ?? '') === 'bid') {
    [, , $auctionId, $userId, $start] = $argv;
    $auction = Auction::findOrFail($auctionId);
    $user = User::findOrFail($userId);
    while (microtime(true) < (float) $start) usleep(1000);
    try {
        app(BiddingService::class)->place($auction, $user->vendor, $user, 50000, null, null, false, 'timing-race-'.$user->id);
        echo "accepted\n";
    } catch (ValidationException $e) {
        echo "rejected\n";
    }
    exit;
}

if (($argv[1] ?? '') !== 'seed') exit(2);
$suffix = bin2hex(random_bytes(4));
$seller = User::create(['name' => 'Local QA Seller', 'email' => "seller-$suffix@example.test", 'password' => bin2hex(random_bytes(24)), 'role' => 'seller', 'status' => 'active']);
$buyers = [];
foreach (['web', 'mobile'] as $name) {
    $user = User::create(['name' => "Local QA $name", 'email' => "$name-$suffix@example.test", 'password' => bin2hex(random_bytes(24)), 'role' => 'buyer', 'status' => 'active']);
    $vendor = Vendor::create(['user_id' => $user->id, 'company_name' => "Local QA $name $suffix", 'contact_name' => 'QA', 'email' => $user->email, 'phone' => '9999999999', 'status' => 'approved']);
    $user->update(['vendor_id' => $vendor->id]);
    BusinessVerification::create(['user_id' => $user->id, 'vendor_id' => $vendor->id, 'role_type' => 'buyer',
        'gstin_status' => 'GSTIN_VERIFIED', 'bank_verification_status' => 'BANK_VERIFIED', 'overall_kyb_status' => 'VERIFIED']);
    $buyers[$name] = $user;
}
$auction = Auction::create(['title' => 'Local timing QA '.$suffix, 'company' => 'Local QA', 'status' => 'live',
    'direction' => 'forward', 'submitted_by' => $seller->id, 'starting_price' => 50000, 'bid_increment' => 1000,
    'reserve_na' => true, 'actual_started_at' => now()->subMinute(), 'schedule_start' => now()->subMinute(), 'schedule_end' => now()->addMinutes(30)]);
$snapshot = AuctionConfigSnapshot::create(['auction_id' => $auction->id, 'version' => 1, 'frozen_by' => $seller->id,
    'frozen_at' => now(), 'config' => ['bid_extension_minutes' => 5, 'maximum_auction_duration_minutes' => 120, 'emd_required' => false]]);
$auction->update(['config_snapshot_id' => $snapshot->id]);
AuctionSlot::create(['auction_id' => $auction->id, 'sequence' => 1, 'type' => 'initial', 'starts_at' => now()->subMinute(),
    'ends_at' => now()->addMinutes(15), 'cutoff_at' => now()->addMinutes(15)->subSecond(), 'status' => 'active']);
foreach ($buyers as $buyer) app(EmdService::class)->ensureLocked($auction->fresh(), $buyer->vendor);
$result = ['code' => $auction->code, 'auction_id' => $auction->id,
    'seller_token' => $seller->createToken('local-qa', ['public:web'])->plainTextToken];
foreach ($buyers as $name => $buyer) {
    $result[$name.'_id'] = $buyer->id;
    $result[$name.'_token'] = $buyer->createToken('local-qa', ['public:web'])->plainTextToken;
}
echo json_encode($result, JSON_THROW_ON_ERROR);
