<?php

namespace Tests\Feature\Localization;

use App\Support\Locale;
use Illuminate\Support\Env;
use Tests\TestCase;

/**
 * Phase E-1: Arabic is the default and fallback language, the supported
 * languages are Arabic and English only, and lang/ar and lang/en have the
 * same translation keys.
 */
class LocaleConfigTest extends TestCase
{
    public function test_arabic_is_the_default_and_fallback_locale_without_any_setting(): void
    {
        $config = $this->configWithoutEnv(['APP_LOCALE', 'APP_FALLBACK_LOCALE']);

        $this->assertSame('ar', $config['locale']);
        $this->assertSame('ar', $config['fallback_locale']);
    }

    public function test_the_tests_run_in_arabic(): void
    {
        $this->assertSame('ar', config('app.locale'));
        $this->assertSame('ar', config('app.fallback_locale'));
        $this->assertSame('ar', app()->getLocale());
        $this->assertSame('ar', Locale::default());
    }

    public function test_only_arabic_and_english_are_supported(): void
    {
        $this->assertSame(['ar', 'en'], config('app.supported_locales'));
        $this->assertSame(['ar', 'en'], Locale::supported());

        $this->assertTrue(Locale::isSupported('ar'));
        $this->assertTrue(Locale::isSupported('en'));
        foreach (['fr', 'AR', 'En', 'ar ', '', 'ar_PS', '../en', null, 1, ['ar']] as $value) {
            $this->assertFalse(Locale::isSupported($value), var_export($value, true));
        }
    }

    public function test_direction_is_rtl_for_arabic_and_ltr_for_english(): void
    {
        $this->assertSame('rtl', Locale::dir('ar'));
        $this->assertSame('ltr', Locale::dir('en'));
        $this->assertTrue(Locale::isRtl('ar'));
        $this->assertFalse(Locale::isRtl('en'));

        app()->setLocale('en');
        $this->assertSame('ltr', Locale::dir());
        app()->setLocale('ar');
        $this->assertSame('rtl', Locale::dir());
    }

    public function test_an_unsupported_configured_locale_falls_back_to_arabic(): void
    {
        config(['app.locale' => 'fr']);

        $this->assertSame('ar', Locale::default());
    }

    public function test_arabic_and_english_translation_files_have_the_same_keys(): void
    {
        $files = fn (string $locale) => array_map('basename', glob(lang_path($locale).'/*.php'));

        $this->assertNotEmpty($files('ar'));
        $this->assertSame($files('ar'), $files('en'));

        foreach ($files('ar') as $file) {
            $ar = require lang_path('ar/'.$file);
            $en = require lang_path('en/'.$file);
            $this->assertIsArray($ar, $file);
            $this->assertIsArray($en, $file);
            $this->assertSame(array_keys($this->flatten($ar)), array_keys($this->flatten($en)), $file);
        }
    }

    public function test_each_language_name_is_written_in_that_language(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->assertSame('العربية', __('common.languages.ar'));
            $this->assertSame('English', __('common.languages.en'));
        }
    }

    /**
     * Phase E-4: Laravel's default validation messages and field names are
     * in Arabic for the Arabic interface and in English for the English one,
     * never a raw key such as "validation.max.string".
     */
    public function test_default_validation_messages_follow_the_language(): void
    {
        $data = ['phone' => str_repeat('1', 31), 'status' => 'x'];
        $rules = ['phone' => 'max:30', 'status' => 'in:a'];

        app()->setLocale('ar');
        $errors = validator($data, $rules)->errors();
        $this->assertSame('يجب ألا يزيد طول حقل الجوال على 30 حرفاً.', $errors->first('phone'));
        $this->assertSame('قيمة الحالة المحددة غير صالحة.', $errors->first('status'));

        app()->setLocale('en');
        $errors = validator($data, $rules)->errors();
        $this->assertSame('The phone field must not be greater than 30 characters.', $errors->first('phone'));
        $this->assertSame('The selected status is invalid.', $errors->first('status'));
    }

    /**
     * config/app.php as it reads when the given variables are not set in
     * any of the places Env reads ($_SERVER, $_ENV, getenv()).
     *
     * @return array<string, mixed>
     */
    private function configWithoutEnv(array $names): array
    {
        $saved = [];
        foreach ($names as $name) {
            $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        }

        try {
            foreach ($names as $name) {
                $this->assertNull(Env::get($name), "{$name} is still set");
            }

            return require config_path('app.php');
        } finally {
            foreach ($saved as $name => [$server, $env, $process]) {
                if ($server !== null) {
                    $_SERVER[$name] = $server;
                }
                if ($env !== null) {
                    $_ENV[$name] = $env;
                }
                if ($process !== false) {
                    putenv("{$name}={$process}");
                }
            }
        }
    }

    /** @return array<string, mixed> */
    private function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];
        foreach ($values as $key => $value) {
            if (is_array($value) && $value !== []) {
                $flat += $this->flatten($value, $prefix.$key.'.');
            } else {
                $flat[$prefix.$key] = $value;
            }
        }
        ksort($flat);

        return $flat;
    }
}
