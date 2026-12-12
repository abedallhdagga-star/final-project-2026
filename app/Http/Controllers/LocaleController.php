<?php

namespace App\Http\Controllers;

use App\Support\Locale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Phase E-3: switches the interface language (POST /locale, CSRF protected,
 * rate limited, no Gate: every visitor may switch).
 *
 * The choice is kept in the session, and an active signed-in account also
 * saves it in users.locale, for itself only (the account is always the
 * signed-in one, never request input). SetLocale reads the account first,
 * then the session. Signing out invalidates the session, so the next
 * person on the same browser starts from the default (Arabic).
 */
class LocaleController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->only('locale'), [
            'locale' => ['required', 'string', Rule::in(Locale::supported())],
        ], [
            'locale.*' => __('common.locale_unsupported'),
        ]);

        // Not $request->validate(): its redirect goes to url()->previous(),
        // which can be another site's Referer.
        if ($validator->fails()) {
            return redirect()->to($this->backUrl($request))->withErrors($validator);
        }

        $locale = $validator->validated()['locale'];

        $request->session()->put('locale', $locale);

        $user = $request->user();
        if ($user !== null && $user->isActive() && $user->locale !== $locale) {
            // locale is not fillable: only this line writes it.
            $user->forceFill(['locale' => $locale])->save();
        }

        return redirect()->to($this->backUrl($request));
    }

    /** The page the switch was pressed on, if it is on this site; otherwise home. */
    private function backUrl(Request $request): string
    {
        $previous = url()->previous();
        $root = $request->getSchemeAndHttpHost();

        if ($previous === $root || Str::startsWith($previous, $root.'/')) {
            return $previous;
        }

        return $request->user() ? route('dashboard') : route('login');
    }
}
