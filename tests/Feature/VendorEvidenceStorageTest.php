<?php

namespace Tests\Feature;

use App\Services\VendorPrivateFiles;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VendorEvidenceStorageTest extends TestCase
{
    public function test_legacy_evidence_is_moved_only_after_explicit_apply(): void
    {
        Storage::fake('public');
        $public = Storage::disk('public');
        $private = Storage::disk(VendorPrivateFiles::DISK);
        $public->put('kyc/certificate.pdf', 'certificate');
        $public->put('registration-payments/V-1/proof.pdf', 'proof');
        $public->put('avatars/photo.jpg', 'avatar');

        $this->artisan('security:move-vendor-evidence')->assertSuccessful();
        $public->assertExists('kyc/certificate.pdf');
        $private->assertMissing('kyc/certificate.pdf');
        $this->assertTrue(VendorPrivateFiles::exists('kyc/certificate.pdf'));

        $this->artisan('security:move-vendor-evidence', ['--apply' => true])->assertSuccessful();
        $public->assertMissing('kyc/certificate.pdf');
        $public->assertMissing('registration-payments/V-1/proof.pdf');
        $public->assertExists('avatars/photo.jpg');
        $this->assertSame('certificate', $private->get('kyc/certificate.pdf'));
        $this->assertSame('proof', $private->get('registration-payments/V-1/proof.pdf'));
        $this->assertTrue(VendorPrivateFiles::exists('kyc/certificate.pdf'));
    }

    public function test_conflicting_private_copy_does_not_remove_public_source(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('kyc/certificate.pdf', 'original');
        Storage::disk(VendorPrivateFiles::DISK)->put('kyc/certificate.pdf', 'different');

        $this->artisan('security:move-vendor-evidence', ['--apply' => true])->assertFailed();
        $this->assertSame('original', Storage::disk('public')->get('kyc/certificate.pdf'));
        $this->assertSame('different', Storage::disk(VendorPrivateFiles::DISK)->get('kyc/certificate.pdf'));
    }
}
