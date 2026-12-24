<?php

namespace App\Console\Commands;

use App\Services\VendorPrivateFiles;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class MoveVendorEvidenceToPrivateStorage extends Command
{
    protected $signature = 'security:move-vendor-evidence {--apply : Copy, verify and remove public copies}';

    protected $description = 'Move legacy vendor KYC and registration payment evidence out of public storage';

    public function handle(): int
    {
        $public = Storage::disk('public');
        $private = Storage::disk(VendorPrivateFiles::DISK);
        $files = array_merge($public->allFiles('kyc'), $public->allFiles('registration-payments'));

        if (! $this->option('apply')) {
            $this->info(count($files).' public evidence files found. Use --apply after backing up storage.');

            return self::SUCCESS;
        }

        $moved = 0;
        $failed = 0;
        foreach ($files as $path) {
            try {
                $sourceHash = $this->digest($public, $path);
                if (! $private->exists($path)) {
                    $stream = $public->readStream($path);
                    if (! is_resource($stream)) {
                        throw new RuntimeException('Cannot read source.');
                    }
                    try {
                        if (! $private->writeStream($path, $stream)) {
                            throw new RuntimeException('Cannot write private copy.');
                        }
                    } finally {
                        fclose($stream);
                    }
                }
                if (! hash_equals($sourceHash, $this->digest($private, $path))) {
                    throw new RuntimeException('Copy verification failed.');
                }
                if (! $public->delete($path)) {
                    throw new RuntimeException('Cannot remove public copy.');
                }
                $moved++;
            } catch (Throwable $exception) {
                // Never remove a source whose private copy could not be verified.
                report($exception);
                $failed++;
            }
        }

        $this->info("Moved {$moved} files; {$failed} require review.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function digest(FilesystemAdapter $disk, string $path): string
    {
        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException('Cannot read evidence.');
        }
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }
}
