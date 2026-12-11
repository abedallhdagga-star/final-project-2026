<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الخصومات</title>
    <meta name="color-scheme" content="light">
    <style>
        :root {
            color-scheme: light;
            --bg: #fbfcfe;
            --surface: #ffffff;
            --surface-muted: #f5f8fc;
            --border: #e8edf3;
            --border-strong: #d6dee8;
            --text: #1e293b;
            --text-muted: #64748b;
            --primary: #3b82f6;
            --primary-hover: #2563eb;
            --primary-soft: #eff6ff;
            --warn: #f59e0b;
            --warn-hover: #d97706;
            --success: #16a34a;
            --success-hover: #15803d;
            --danger: #dc2626;
        }
        body { font-family: Tahoma, Arial, sans-serif; margin: 0; padding: 28px; background: var(--bg); color: var(--text); line-height: 1.6; }
        h2 { color: var(--text); margin: 0 0 20px; font-size: 24px; }
        h3 { color: var(--text); margin: 0 0 12px; font-size: 17px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 18px; margin-bottom: 28px; }
        .card { background: var(--surface); padding: 20px; border-radius: 12px; border: 1px solid var(--border); box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04); }
        table { width: 100%; border-collapse: separate; border-spacing: 0; background: var(--surface); margin-bottom: 28px; border: 1px solid var(--border); border-radius: 12px; overflow: hidden; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04); }
        th, td { padding: 12px 14px; border-bottom: 1px solid var(--border); text-align: right; font-size: 14px; }
        tbody tr:last-child td { border-bottom: none; }
        tbody tr:hover { background: var(--surface-muted); }
        th { background: var(--surface-muted); color: var(--text-muted); font-weight: 600; }
        input, select, button { font-family: inherit; font-size: 14px; padding: 7px 12px; margin: 4px 0; border-radius: 8px; border: 1px solid var(--border-strong); background: var(--surface); color: var(--text); }
        input:focus, select:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px var(--primary-soft); }
        input[type="checkbox"] { accent-color: var(--primary); }
        button { background: var(--primary); color: #fff; border: none; cursor: pointer; transition: background-color .15s ease; }
        button:hover { background: var(--primary-hover); }
        .btn-warn { background: var(--warn); }
        .btn-warn:hover { background: var(--warn-hover); }
        .btn-success { background: var(--success); }
        .btn-success:hover { background: var(--success-hover); }
        .btn-danger { background: var(--danger); }
        .btn-danger:hover { background: #b91c1c; }
        .row-edit { display: inline-block; margin-left: 4px; vertical-align: middle; }
        .row-edit summary { cursor: pointer; color: var(--primary-hover); padding: 7px 4px; }
        .row-edit[open] { display: block; margin-bottom: 6px; }
        textarea { font-family: inherit; font-size: 14px; padding: 7px 12px; margin: 4px 0; border-radius: 8px; border: 1px solid var(--border-strong); width: 100%; box-sizing: border-box; }
        .row-muted td { color: var(--text-muted); }
        .plan-form label { display: block; font-size: 13px; color: var(--text-muted); }
        .plan-form input, .plan-form textarea { display: block; width: 100%; max-width: 320px; box-sizing: border-box; }
        .alert-success { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; padding: 12px 14px; border-radius: 10px; margin-bottom: 18px; }
        .alert-error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; padding: 12px 14px; border-radius: 10px; margin-bottom: 18px; }
        .text-danger { color: var(--danger); font-weight: bold; }
        .text-success { color: var(--success); font-weight: bold; }
        .inline-form { display: inline-block; margin-left: 4px; }
        .audit-note { font-size: 12px; color: var(--text-muted); margin-top: 4px; }
        .topbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 20px; }
        .topbar h2 { margin: 0; }
        .user-box { display: flex; align-items: center; gap: 10px; color: var(--text-muted); font-size: 14px; }
        .badge { background: var(--primary-soft); color: var(--primary-hover); padding: 2px 10px; border-radius: 999px; font-size: 12px; }
        .btn-plain { background: var(--surface); color: var(--text); border: 1px solid var(--border-strong); }
        .btn-plain:hover { background: var(--surface-muted); }
        .topbar-link { padding: 6px 14px; border-radius: 8px; text-decoration: none; font-size: 14px; }
        .pagination { display: flex; align-items: center; gap: 10px; margin: -16px 0 28px; font-size: 14px; color: var(--text-muted); }
        .pagination a, .pagination span.disabled { padding: 5px 12px; border-radius: 8px; border: 1px solid var(--border-strong); text-decoration: none; color: var(--text); background: var(--surface); }
        .pagination span.disabled { color: var(--text-muted); opacity: .6; }
        .pagination span.current { padding: 5px 12px; border-radius: 8px; background: var(--primary); color: #fff; border: 1px solid var(--primary); }
        .pagination .pages { display: flex; gap: 6px; flex-wrap: wrap; }
        .pagination .summary { margin-inline-start: auto; }
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; margin-bottom: 24px; }
        .stat { background: var(--surface); border: 1px solid var(--border); border-radius: 12px; padding: 14px 16px; }
        .stat .label { color: var(--text-muted); font-size: 13px; }
        .stat .value { font-size: 22px; font-weight: bold; margin-top: 4px; }
        .stat .hint { color: var(--text-muted); font-size: 12px; }
        .form-row label { display: block; font-size: 13px; color: var(--text-muted); }
        .form-row input, .form-row select { display: block; width: 100%; max-width: 320px; box-sizing: border-box; }
        .status-on { color: var(--success); font-weight: bold; }
        .status-off { color: var(--danger); font-weight: bold; }
        .note { background: var(--surface-muted); border: 1px solid var(--border); padding: 10px 14px; border-radius: 10px; font-size: 13px; color: var(--text-muted); margin-bottom: 18px; }
    </style>
</head>
<body>
@php
    $typeOptions = \App\Models\Discount::TYPE_LABELS;
    $planLabel = fn ($plan) => $plan->name.' - '.number_format((float) $plan->price, 2).($plan->is_active ? '' : ' (معطّلة)');
@endphp

    <div class="topbar">
        <h2>الخصومات</h2>
        <div class="user-box">
            <span>{{ auth()->user()->name }}</span>
            <span class="badge">{{ auth()->user()->roleLabel() }}</span>
            <a class="btn-plain topbar-link" href="{{ route('dashboard') }}">لوحة التحكم</a>
            <form class="inline-form" method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="btn-plain" type="submit">تسجيل الخروج</button>
            </form>
        </div>
    </div>

    @if(session('success'))
        <div class="alert-success">{{ session('success') }}</div>
    @endif

    @if($errors->any())
        <div class="alert-error">
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <div class="note">
        هذه قائمة الخصومات المعتمدة. يختار الموظف الخصم المتاح عند إنشاء اشتراك أو طلب تجديد، وتحتفظ كل فاتورة بنسخة ثابتة منه.
        الخصم المستخدم في فواتير لا يتغير نوعه أو قيمته أو باقته ولا يُحذف، ويمكن تعديل اسمه وتواريخه وملاحظاته وتعطيله.
        <strong>تنبيه: اسم الخصم يُطبع على إيصال العميل كما هو وقت إصدار الفاتورة، فاختر اسماً مناسباً للعميل.</strong> الملاحظات لا تظهر على الإيصال.
        النسبة أقل من 100% بمنزلتين عشريتين على الأكثر، والمبلغ الثابت لباقة محددة يجب أن يكون أقل من سعرها.
        التواريخ بتوقيت فلسطين وتشمل يومي البداية والانتهاء. لإيقاف خصم استخدم التعطيل.
    </div>

    <div class="grid">
        <div class="card">
            <h3>إضافة خصم</h3>
            <form method="POST" action="{{ route('discounts.store') }}" class="form-row">
                @csrf
                <label for="new-name">اسم الخصم</label>
                <input id="new-name" type="text" name="name" value="{{ old('name') }}" required maxlength="100">
                <label for="new-type">النوع</label>
                <select id="new-type" name="type" required>
                    @foreach($typeOptions as $value => $label)
                        <option value="{{ $value }}" @selected(old('type', 'percent') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <label for="new-percent">النسبة % (للخصم بالنسبة المئوية)</label>
                <input id="new-percent" type="number" name="percent" value="{{ old('percent') }}" min="0.01" max="99.99" step="0.01" dir="ltr">
                <label for="new-fixed">المبلغ {{ \App\Support\Currency::label() }} (للخصم بمبلغ ثابت)</label>
                <input id="new-fixed" type="number" name="fixed_amount" value="{{ old('fixed_amount') }}" min="0.01" max="99999999.99" step="0.01" dir="ltr">
                <label for="new-plan">الباقة</label>
                <select id="new-plan" name="plan_id">
                    <option value="">كل الباقات</option>
                    @foreach($plans as $plan)
                        <option value="{{ $plan->id }}" @selected((string) old('plan_id') === (string) $plan->id)>{{ $planLabel($plan) }}</option>
                    @endforeach
                </select>
                <label for="new-from">من تاريخ (اختياري)</label>
                <input id="new-from" type="date" name="valid_from" value="{{ old('valid_from') }}">
                <label for="new-until">حتى تاريخ (اختياري)</label>
                <input id="new-until" type="date" name="valid_until" value="{{ old('valid_until') }}" min="{{ $today }}">
                <label for="new-notes">ملاحظات (اختياري)</label>
                <textarea id="new-notes" name="notes" maxlength="500" rows="2">{{ old('notes') }}</textarea>
                <button type="submit">إضافة الخصم</button>
            </form>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>الرقم</th>
                <th>الاسم</th>
                <th>النوع</th>
                <th>القيمة</th>
                <th>الباقة</th>
                <th>الصلاحية</th>
                <th>الحالة اليوم</th>
                <th>السجل</th>
                <th>إجراءات</th>
            </tr>
        </thead>
        <tbody>
            @forelse($discounts as $discount)
                @php $availability = $discount->availability($today); @endphp
                <tr @class(['row-muted' => $availability !== 'available'])>
                    <td>#{{ $discount->id }}</td>
                    <td>
                        {{ $discount->name }}
                        @if($discount->is_used)<span class="badge">مستخدم</span>@endif
                        @if(filled($discount->notes))
                            <div class="audit-note">{{ $discount->notes }}</div>
                        @endif
                    </td>
                    <td>{{ $discount->typeLabel() }}</td>
                    <td><span dir="ltr">{{ $discount->valueLabel() }}</span></td>
                    <td>
                        @if($discount->plan)
                            {{ $discount->plan->name }}
                            @unless($discount->plan->is_active)<span class="badge">معطّلة</span>@endunless
                        @else
                            كل الباقات
                        @endif
                    </td>
                    <td>
                        من {{ $discount->valid_from?->format('Y-m-d') ?? 'مفتوح' }}<br>
                        حتى {{ $discount->valid_until?->format('Y-m-d') ?? 'مفتوح' }}
                    </td>
                    <td>
                        <span class="{{ $availability === 'available' ? 'status-on' : 'status-off' }}">{{ $discount->availabilityLabel($today) }}</span>
                    </td>
                    <td>
                        <div class="audit-note">أنشأه {{ $discount->createdBy?->name ?? 'غير مسجّل' }} في {{ \App\Support\BusinessDay::local($discount->created_at)->format('Y-m-d H:i') }}</div>
                        @if($discount->updatedBy && $discount->updated_at && ! $discount->updated_at->equalTo($discount->created_at))
                            <div class="audit-note">آخر تعديل: {{ $discount->updatedBy->name }} في {{ \App\Support\BusinessDay::local($discount->updated_at)->format('Y-m-d H:i') }}</div>
                        @endif
                    </td>
                    <td>
                        <details class="row-edit">
                            <summary>تعديل</summary>
                            <form method="POST" action="{{ route('discounts.update', $discount) }}" class="form-row">
                                @csrf
                                @method('PUT')
                                <label>اسم الخصم</label>
                                <input type="text" name="name" value="{{ $discount->name }}" required maxlength="100">
                                @if($discount->is_used)
                                    {{-- A used discount keeps its type, value and plan: the fields are shown
                                         disabled and the stored values are sent unchanged. --}}
                                    <div class="audit-note">هذا الخصم مستخدم في فواتير: لا يمكن تغيير نوعه أو قيمته أو باقته.</div>
                                    <input type="hidden" name="type" value="{{ $discount->type }}">
                                    <input type="hidden" name="percent" value="{{ $discount->type === 'percent' ? \App\Support\Percent::format((int) $discount->percent_bp) : '' }}">
                                    <input type="hidden" name="fixed_amount" value="{{ $discount->type === 'fixed' ? $discount->fixed_amount : '' }}">
                                    <input type="hidden" name="plan_id" value="{{ $discount->plan_id }}">
                                @endif
                                <label>النوع</label>
                                <select name="type" required @disabled($discount->is_used)>
                                    @foreach($typeOptions as $value => $label)
                                        <option value="{{ $value }}" @selected($discount->type === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                                <label>النسبة %</label>
                                <input type="number" name="percent" value="{{ $discount->type === 'percent' ? \App\Support\Percent::format((int) $discount->percent_bp) : '' }}" min="0.01" max="99.99" step="0.01" dir="ltr" @disabled($discount->is_used)>
                                <label>المبلغ {{ \App\Support\Currency::label() }}</label>
                                <input type="number" name="fixed_amount" value="{{ $discount->type === 'fixed' ? $discount->fixed_amount : '' }}" min="0.01" max="99999999.99" step="0.01" dir="ltr" @disabled($discount->is_used)>
                                <label>الباقة</label>
                                <select name="plan_id" @disabled($discount->is_used)>
                                    <option value="">كل الباقات</option>
                                    @foreach($plans as $plan)
                                        <option value="{{ $plan->id }}" @selected($discount->plan_id === $plan->id)>{{ $planLabel($plan) }}</option>
                                    @endforeach
                                </select>
                                <label>من تاريخ</label>
                                <input type="date" name="valid_from" value="{{ $discount->valid_from?->format('Y-m-d') }}">
                                <label>حتى تاريخ</label>
                                <input type="date" name="valid_until" value="{{ $discount->valid_until?->format('Y-m-d') }}">
                                <label>ملاحظات</label>
                                <textarea name="notes" maxlength="500" rows="2">{{ $discount->notes }}</textarea>
                                <button type="submit">حفظ</button>
                            </form>
                        </details>
                        <form class="inline-form" method="POST" action="{{ route('discounts.status', $discount) }}">
                            @csrf
                            <input type="hidden" name="is_active" value="{{ $discount->is_active ? 0 : 1 }}">
                            @if($discount->is_active)
                                <button class="btn-warn" type="submit">تعطيل</button>
                            @else
                                <button class="btn-success" type="submit">تفعيل</button>
                            @endif
                        </form>
                        @unless($discount->is_used)
                        <form class="inline-form" method="POST" action="{{ route('discounts.destroy', $discount) }}">
                            @csrf
                            @method('DELETE')
                            <button class="btn-danger" type="submit" onclick="return confirm('حذف هذا الخصم نهائياً؟')">حذف</button>
                        </form>
                        @endunless
                    </td>
                </tr>
            @empty
                <tr><td colspan="9">لا توجد خصومات بعد.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
