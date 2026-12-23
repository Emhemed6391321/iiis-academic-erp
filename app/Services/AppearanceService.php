<?php

namespace App\Services;

use App\Models\AdministrativeSetting;
use App\Models\SystemAuditTrail;
use Illuminate\Support\Facades\DB;

/** Colours, font and text size of the whole system (config/appearance.php): one saved value, turned into the CSS every page loads. */
class AppearanceService
{
    public const KEY = 'appearance';

    /** Share of white (positive) or black (negative) mixed into a colour for each step of its scale, as in Tailwind's own scales. */
    private const SCALE = [50 => .93, 100 => .86, 200 => .72, 300 => .5, 400 => .26, 500 => .1, 600 => 0, 700 => -.18, 800 => -.34, 900 => -.48, 950 => -.66];

    /** The saved look. A missing or damaged value falls back to the default, so a page never loses its style. */
    public static function current(): array
    {
        $default = config('appearance.default');
        try {
            $saved = json_decode((string) AdminSettingsService::getSetting(self::KEY, ''), true);
        } catch (\Throwable $e) {
            report($e);
            $saved = null;
        }

        return is_array($saved) && self::valid($saved) ? array_intersect_key($saved, $default) : $default;
    }

    public static function save(array $look, int $userId): void
    {
        $old = self::current();
        DB::transaction(function () use ($look, $old, $userId) {
            $setting = AdministrativeSetting::updateOrCreate(['key' => self::KEY], [
                'setting_group' => 'appearance', 'label' => 'ألوان النظام وخطه', 'type' => 'json', 'updated_by' => $userId,
                'value' => json_encode($look),
            ]);
            SystemAuditTrail::log('update_setting', 'تعديل ألوان النظام وخطه', [], $userId, null, 'AdministrativeSetting', $setting->id, $old, $look, 'INFO') ?? throw new \RuntimeException('appearance change was not recorded');
        });
        AdminSettingsService::clearCache();
    }

    /** Contrast between white and a #rrggbb colour (WCAG). */
    public static function contrastWithWhite(string $hex): float
    {
        return 1.05 / (self::luminance(self::rgb($hex)) + .05);
    }

    /** The style sheet of one look. Its values come only from checked colours and from the configuration, never from raw input. */
    public static function css(array $look): string
    {
        $default = config('appearance.default');
        $primary = self::rgb($look['primary']);
        $dark = self::rgb($look['dark']);
        $vars = [
            'primary-rgb' => $primary, 'primary-dark-rgb' => $dark, 'primary-hover-rgb' => self::mix($dark, -.25),
        ];
        // the default colours keep the exact tints the pages were designed with (the fallbacks beside each variable)
        $isDefault = strcasecmp($look['primary'], $default['primary']) === 0 && strcasecmp($look['dark'], $default['dark']) === 0;
        if (!$isDefault) {
            $vars['primary-soft-rgb'] = self::mix($primary, .93);
            $vars['primary-light-rgb'] = self::readableOnDark($primary, 7);
            foreach (['shade' => $primary, 'shade-d' => $dark] as $name => $base) {
                foreach (self::SCALE as $step => $share) {
                    $vars["{$name}-{$step}"] = self::mix($base, $share);
                }
                // these two are the text colours of dark mode, so they stay readable whatever the colour is
                $vars["{$name}-300"] = self::readableOnDark($vars["{$name}-300"], 7);
                $vars["{$name}-400"] = self::readableOnDark($vars["{$name}-400"], 4.5);
            }
        }
        $css = $print = '';
        foreach ($vars as $name => $rgb) {
            $css .= "--{$name}:" . implode(' ', $rgb) . ';';
            $print .= "--{$name}:initial;"; // the pages fall back to the default tints
        }
        $css = ":root{{$css}" . self::base($look) . '}'
            . ($isDefault ? '' : ':root.dark{--primary-rgb:' . implode(' ', self::readableOnDark($primary, 3)) . '}');
        if ($look === $default) {
            return $css;
        }

        // transcripts, cards and lists are printed from the dashboard page itself: paper always gets the approved look
        return $css . "@media print{:root,:root.dark{{$print}--primary-rgb:" . implode(' ', self::rgb($default['primary']))
            . ';--primary-dark-rgb:' . implode(' ', self::rgb($default['dark'])) . ';--primary-hover-rgb:' . implode(' ', self::mix(self::rgb($default['dark']), -.25)) . ';'
            . self::base($default) . '}}';
    }

    /** The part every look has: names built on the colour numbers, the font and the text size. */
    private static function base(array $look): string
    {
        return '--primary:rgb(var(--primary-rgb));--primary-dark:rgb(var(--primary-dark-rgb));--primary-hover:rgb(var(--primary-hover-rgb));'
            . '--app-font-family:' . config("appearance.fonts.{$look['font']}.family") . ",'IBM Plex Sans Arabic',Tahoma,Arial,sans-serif;"
            . '--ui-scale:' . config("appearance.sizes.{$look['size']}.scale") . ';font-size:calc(16px * var(--ui-scale))';
    }

    private static function valid(array $look): bool
    {
        foreach (['primary', 'dark'] as $key) {
            if (!is_string($look[$key] ?? null) || !preg_match('/^#[0-9a-f]{6}$/iD', $look[$key])) {
                return false;
            }
        }

        return isset(config('appearance.fonts')[$look['font'] ?? '']) && isset(config('appearance.sizes')[$look['size'] ?? '']);
    }

    private static function rgb(string $hex): array
    {
        return array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    }

    private static function mix(array $rgb, float $share): array
    {
        $to = $share > 0 ? 255 : 0;

        return array_map(fn ($c) => (int) round($c + ($to - $c) * abs($share)), $rgb);
    }

    /** Lightens a colour until it reaches the wanted contrast on the dark mode card (#151f32). */
    private static function readableOnDark(array $rgb, float $contrast): array
    {
        $card = self::luminance([21, 31, 50]) + .05;
        while ((self::luminance($rgb) + .05) / $card < $contrast) {
            $rgb = self::mix($rgb, .06);
        }

        return $rgb;
    }

    private static function luminance(array $rgb): float
    {
        [$r, $g, $b] = array_map(function ($c) {
            $c /= 255;

            return $c <= .04045 ? $c / 12.92 : (($c + .055) / 1.055) ** 2.4;
        }, $rgb);

        return .2126 * $r + .7152 * $g + .0722 * $b;
    }
}
