<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SiteSetting extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        $invalidate = static function (SiteSetting $setting): void {
            $service = app(\App\Services\Settings\SettingService::class);
            $service->forgetCache((string) $setting->key, (string) $setting->group);
            $oldKey = $setting->getOriginal('key');
            $oldGroup = $setting->getOriginal('group');
            if ($oldKey !== null && $oldGroup !== null) {
                $service->forgetCache((string) $oldKey, (string) $oldGroup);
            }
        };
        static::saved($invalidate);
        static::deleted($invalidate);
    }

    protected function casts(): array
    {
        return [
            'is_encrypted' => 'boolean',
            'is_public' => 'boolean',
        ];
    }
}
