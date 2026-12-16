<?php

namespace App\Models;

use App\Services\GeneralSettings;
use Illuminate\Database\Eloquent\Model;

class GeneralSetting extends Model
{
    protected $fillable = ['key', 'value'];

    protected static function booted(): void
    {
        static::saved(fn () => GeneralSettings::flush());
        static::deleted(fn () => GeneralSettings::flush());
    }
}
