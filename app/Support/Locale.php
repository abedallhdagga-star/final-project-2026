<?php

namespace App\Support;

/**
 * The interface languages (config('app.supported_locales'): Arabic, the
 * default, and English) and their text direction. This is the only place
 * that decides whether a language value is accepted and which way it reads.
 */
final class Locale
{
    /** Languages written right to left. */
    private const RTL = ['ar'];

    /** Each language's name written in that language (shown on the switch button). */
    private const NATIVE_NAMES = ['ar' => 'العربية', 'en' => 'English'];

    /** @return list<string> The supported locales, e.g. ['ar', 'en']. */
    public static function supported(): array
    {
        return array_values(array_filter(
            (array) config('app.supported_locales', []),
            fn ($locale) => is_string($locale) && $locale !== '',
        ));
    }

    /** Whether $locale is one of the supported locales (exact, case-sensitive match). */
    public static function isSupported(mixed $locale): bool
    {
        return is_string($locale) && in_array($locale, self::supported(), true);
    }

    /**
     * The default locale: config('app.locale') when it is supported,
     * otherwise the first supported locale (Arabic).
     */
    public static function default(): string
    {
        $configured = config('app.locale');

        return self::isSupported($configured) ? $configured : (self::supported()[0] ?? 'ar');
    }

    /** Whether $locale (default: the current one) is written right to left. */
    public static function isRtl(?string $locale = null): bool
    {
        return in_array($locale ?? app()->getLocale(), self::RTL, true);
    }

    /** The page direction for $locale (default: the current one): "rtl" or "ltr". */
    public static function dir(?string $locale = null): string
    {
        return self::isRtl($locale) ? 'rtl' : 'ltr';
    }

    /** $locale's name in its own language, e.g. "English" or "العربية". */
    public static function nativeName(string $locale): string
    {
        return self::NATIVE_NAMES[$locale] ?? $locale;
    }

    /**
     * The language the switch button offers: the first supported locale
     * other than $current (default: the current one).
     */
    public static function other(?string $current = null): string
    {
        $current ??= app()->getLocale();

        foreach (self::supported() as $locale) {
            if ($locale !== $current) {
                return $locale;
            }
        }

        return self::default();
    }
}
