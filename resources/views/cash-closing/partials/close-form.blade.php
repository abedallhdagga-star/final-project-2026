{{-- Blind count: the form never shows the expected amount. --}}
<form method="POST" action="{{ $action }}" class="plan-form"
      onsubmit="return confirm(@js(__('cash_closing.form.confirm')).replace(':date', () => this.business_date.value));">
    @csrf
    <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
    <label>{{ __('cash_closing.form.business_date') }}<input type="date" name="business_date" value="{{ old('business_date', $date) }}" required></label>
    <label>{{ __('cash_closing.form.counted_cash') }}<input type="number" name="counted_cash" step="0.01" min="0" value="{{ old('counted_cash') }}" required></label>
    <label>{{ __('cash_closing.form.notes') }}<textarea name="notes" dir="auto" maxlength="500" rows="2">{{ old('notes') }}</textarea></label>
    <button class="btn-success" type="submit">{{ $button }}</button>
</form>
