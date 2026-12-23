<?php
use App\Events\AuctionStateChanged;
use App\Models\Auction;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = config('database.connections.mysql');
if (config('database.default') !== 'mysql' || $db['host'] !== '127.0.0.1'
    || (string) $db['port'] !== '33316' || $db['database'] !== 'scrapify_qa'
    || config('broadcasting.default') !== 'reverb') {
    fwrite(STDERR, "Refusing to run outside isolated QA.\n");
    exit(2);
}
$auction = Auction::where('title', 'Isolated concurrent QA')->latest('id')->firstOrFail();
AuctionStateChanged::dispatch($auction, 'qa-reconnect');
echo $auction->code;
