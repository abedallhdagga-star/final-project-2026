{{-- Blind count: the form never shows the expected amount. --}}
<form method="POST" action="{{ $action }}" class="plan-form"
      onsubmit="return confirm('هل تريد إغلاق الصندوق ليوم ' + this.business_date.value + '؟ لا يمكن تعديل الإغلاق أو إعادته بعد تنفيذه.');">
    @csrf
    <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
    <label>يوم العمل<input type="date" name="business_date" value="{{ old('business_date', $date) }}" required></label>
    <label>المبلغ النقدي المعدود في الدرج<input type="number" name="counted_cash" step="0.01" min="0" value="{{ old('counted_cash') }}" required></label>
    <label>ملاحظة (اختيارية)<textarea name="notes" dir="auto" maxlength="500" rows="2">{{ old('notes') }}</textarea></label>
    <button class="btn-success" type="submit">{{ $button }}</button>
</form>
