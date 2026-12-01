<?php

use App\Models\Setting;
use Illuminate\Support\Facades\Storage;

if (! function_exists('setting')) {
    function setting(string $key, $default = null)
    {
        return Setting::get($key, $default);
    }
}

if (! function_exists('shop_logo_url')) {
    function shop_logo_url(): ?string
    {
        $path = setting('shop_logo_path');

        return $path ? Storage::disk('public')->url($path) : null;
    }
}

if (! function_exists('money')) {
    /**
     * Format a numeric value as currency using shop settings.
     */
    function money($amount, ?string $currency = null): string
    {
        $symbol = match ($currency) {
            'AFN' => '؋',
            'USD' => '$',
            default => Setting::get('currency_symbol', '$'),
        };
        $position = Setting::get('currency_position', 'before');
        $formatted = number_format((float) $amount, 2);

        return $position === 'after' ? "{$formatted}{$symbol}" : "{$symbol}{$formatted}";
    }
}
