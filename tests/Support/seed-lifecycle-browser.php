<?php

// Local browser QA only. The caller must provision a new, isolated SQLite file.
if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing'
    || getenv('DB_CONNECTION') !== 'sqlite'
    || basename((string) getenv('DB_DATABASE')) !== 'lifecycle-browser.sqlite') {
    fwrite(STDERR, "Requires the isolated lifecycle browser test database.\n");
    exit(1);
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AuctionTemplate;
use App\Models\BusinessVerification;
use App\Models\Category;
use App\Models\User;
use App\Models\Vendor;

if (User::query()->exists()) {
    fwrite(STDERR, "Refusing to reseed an existing test database.\n");
    exit(1);
}
$category = Category::create(['name' => 'Lifecycle QA', 'slug' => 'lifecycle-qa', 'is_active' => true]);
AuctionTemplate::create(['code' => 'TPL-LIFECYCLE-QA', 'template_code' => 'LIFECYCLE_QA',
    'name' => 'Lifecycle QA', 'category_id' => $category->id, 'direction' => 'forward',
    'version' => '1.0', 'status' => 'active', 'schema_definition' => ['columns' => []],
    'template_required' => true, 'allow_manual_items' => false]);
foreach (['seller', 'buyer1', 'buyer2', 'operator'] as $name) {
    $role = $name === 'operator' ? 'operations' : ($name === 'seller' ? 'seller' : 'buyer');
    $user = User::create(['name' => 'QA '.$name, 'email' => $name.'@lifecycle.example.test',
        'password' => 'Local-QA-Only-42!', 'role' => $role, 'status' => 'active']);
    if ($name === 'operator') continue;
    $vendor = Vendor::create(['user_id' => $user->id, 'company_name' => 'QA '.$name,
        'contact_name' => 'QA '.$name, 'email' => $user->email, 'phone' => '9999999999', 'status' => 'approved']);
    $user->update(['vendor_id' => $vendor->id]);
    BusinessVerification::create(['user_id' => $user->id, 'vendor_id' => $vendor->id, 'role_type' => $role,
        'gstin_status' => 'GSTIN_VERIFIED', 'bank_verification_status' => 'BANK_VERIFIED', 'overall_kyb_status' => 'VERIFIED']);
}
echo "Isolated QA users and category {$category->id} created.\n";
