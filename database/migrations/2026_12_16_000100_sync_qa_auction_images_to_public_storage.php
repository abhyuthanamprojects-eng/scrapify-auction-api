<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        $sourceDir = resource_path('qa-auction-images');
        if (! is_dir($sourceDir)) {
            return;
        }

        $disk = Storage::disk('public');
        foreach (File::files($sourceDir) as $file) {
            if (strtolower($file->getExtension()) !== 'png') {
                continue;
            }
            $targetPath = 'auction-photos/qa/'.$file->getFilename();
            if ($disk->exists($targetPath)) {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            if ($contents !== false) {
                $disk->put($targetPath, $contents);
            }
        }
    }

    public function down(): void
    {
        // Keep seeded public storage files intact on rollback.
    }
};
