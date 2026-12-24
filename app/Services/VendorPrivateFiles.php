<?php

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

class VendorPrivateFiles
{
    public const DISK = 'vendor_private';

    /** Read legacy files until the private-file migration has been applied. */
    public static function diskFor(string $path): FilesystemAdapter
    {
        $private = Storage::disk(self::DISK);
        if ($private->exists($path)) {
            return $private;
        }

        $legacy = Storage::disk('public');

        return $legacy->exists($path) ? $legacy : $private;
    }

    public static function exists(?string $path): bool
    {
        return $path !== null && $path !== '' && self::diskFor($path)->exists($path);
    }

    public static function delete(string $path): void
    {
        Storage::disk(self::DISK)->delete($path);
        Storage::disk('public')->delete($path);
    }
}
