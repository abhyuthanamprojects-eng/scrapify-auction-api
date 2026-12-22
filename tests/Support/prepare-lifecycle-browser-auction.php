<?php

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite'
    || basename((string) getenv('DB_DATABASE')) !== 'lifecycle-browser.sqlite' || empty($argv[1])) {
    fwrite(STDERR, "Requires an isolated QA database and a fresh draft code.\n");
    exit(1);
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$auction = App\Models\Auction::where('code', $argv[1])->firstOrFail();
if ($auction->status !== 'draft' || ! str_starts_with($auction->title, 'QA-LIFECYCLE-BROWSER-')
    || $auction->documents()->exists() || $auction->templateUploads()->exists()) {
    throw new RuntimeException('Only an untouched lifecycle QA draft may receive fixture documents.');
}
$operator = App\Models\User::where('email', 'operator@lifecycle.example.test')->firstOrFail();
foreach (App\Models\AuctionDocument::requiredDocsForDirection($auction->direction) as $type => $required) {
    if (! $required) continue;
    App\Models\AuctionDocument::create(['auction_id' => $auction->id, 'doc_type' => $type,
        'file_name' => $type.'.pdf', 'file_path' => 'qa/'.$auction->code.'/'.$type.'.pdf', 'disk' => 'local',
        'mime_type' => 'application/pdf', 'file_size' => 1, 'file_hash' => hash('sha256', $auction->code.$type),
        'status' => 'verified', 'required' => true, 'submission_version' => 1,
        'reviewed_by' => $operator->id, 'reviewed_at' => now(), 'uploaded_by' => $auction->submitted_by, 'uploaded_at' => now()]);
}
$template = App\Models\AuctionTemplate::where('template_code', 'LIFECYCLE_QA')->firstOrFail();
App\Models\AuctionTemplateUpload::create(['auction_id' => $auction->id, 'template_id' => $template->id,
    'template_version' => $template->version, 'original_filename' => 'qa.xlsx', 'stored_path' => 'qa/'.$auction->code.'/qa.xlsx',
    'disk' => 'local', 'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'file_size' => 1, 'file_hash' => hash('sha256', $auction->code), 'row_count' => 1, 'total_quantity' => 1,
    'total_reference_value' => 100, 'status' => 'parsed', 'parsed_summary' => ['rows' => 1],
    'submission_version' => 1, 'uploaded_by' => $auction->submitted_by, 'confirmed_at' => now()]);
echo "Prepared QA document fixtures for {$auction->code}.\n";
