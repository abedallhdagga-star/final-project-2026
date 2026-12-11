<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => 'UTC',

    // The club's local time zone (Palestine, with its daylight saving time).
    // It decides the business day everywhere: subscription start, end,
    // freeze and expiry dates, financial report periods, the daily cash
    // closing, and displayed times. Data is still stored in UTC (the
    // 'timezone' above stays UTC); see App\Support\BusinessDay.
    // APP_REPORT_TIMEZONE is the old name of this setting (reports and cash
    // closing only); it is still read when APP_BUSINESS_TIMEZONE is unset,
    // so an existing .env keeps the zone it chose.
    'business_timezone' => env('APP_BUSINESS_TIMEZONE', env('APP_REPORT_TIMEZONE', 'Asia/Hebron')),

    // Default period, in days, of the "subscriptions ending soon" alerts
    // (dashboard card and /subscription-alerts). Only 3, 7 or 14 (the
    // page's filters); any other value means 7. See SubscriptionAlertService.
    'subscription_alert_days' => env('SUBSCRIPTION_ALERT_DAYS', 7),

    // First business day (Y-m-d, in business_timezone) of the daily cash
    // closing. Payments and refunds before it are never counted by any
    // closing. Closing is refused until it is set.
    'cash_closing_start_date' => env('CASH_CLOSING_START_DATE'),

    // Printable payment and refund receipts (phase 10). The business name
    // printed at the top of every receipt, and the currency of every amount
    // (an ISO code; App\Support\Currency knows its symbol and Arabic name).
    'receipt_business_name' => env('RECEIPT_BUSINESS_NAME', 'الشركة العقارية'),

    'currency' => env('APP_CURRENCY', 'ILS'),

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    // Arabic (RTL) is the default interface language, and the fallback
    // when a key is missing in another language. App\Support\Locale reads
    // supported_locales; the SetLocale middleware picks each request's
    // language from it (account, then session, then this default).
    'locale' => env('APP_LOCALE', 'ar'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'ar'),

    // Interface languages the app supports, the only values the locale may
    // take. Right-to-left ones are listed in App\Support\Locale::RTL.
    'supported_locales' => ['ar', 'en'],

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache", "array"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
