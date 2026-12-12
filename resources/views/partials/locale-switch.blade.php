{{--
    Language switch (phase E-3): one button that offers the other language,
    named in that language («English» on an Arabic page, «العربية» on an
    English one), with its own lang and dir. POST /locale, CSRF protected.
--}}
@php($otherLocale = \App\Support\Locale::other())
<form class="{{ $class ?? 'inline-form' }}" method="POST" action="{{ route('locale.update') }}">
    @csrf
    <input type="hidden" name="locale" value="{{ $otherLocale }}">
    <button class="btn-plain" type="submit" lang="{{ $otherLocale }}" dir="{{ \App\Support\Locale::dir($otherLocale) }}">{{ \App\Support\Locale::nativeName($otherLocale) }}</button>
</form>
