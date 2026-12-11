<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة الاشتراكات </title>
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
    </style>
</head>
<body>

    <div class="topbar">
        <h2>ادارة اشتراكات</h2>
        <div class="user-box">
            <span>{{ auth()->user()->name }}</span>
            <span class="badge">{{ auth()->user()->roleLabel() }}</span>
            @can('view-members')
                <a class="btn-plain topbar-link" href="{{ route('members.index') }}">البحث عن المشتركين</a>
            @endcan
            @can('view-reports')
                <a class="btn-plain topbar-link" href="{{ route('reports.index') }}">التقارير المالية</a>
            @endcan
            @can('manage-staff')
                <a class="btn-plain topbar-link" href="{{ route('staff.index') }}">الموظفون</a>
            @endcan
            @can('manage-discounts')
                <a class="btn-plain topbar-link" href="{{ route('discounts.index') }}">الخصومات</a>
            @endcan
            @can('close-own-cash')
                <a class="btn-plain topbar-link" href="{{ route('cash-closing.own') }}">إغلاق الصندوق</a>
            @endcan
            @can('view-subscription-alerts')
                <a class="btn-plain topbar-link" href="{{ route('subscription-alerts.index') }}">تنبيهات الاشتراكات</a>
            @endcan
            @can('view-cash-closings')
                <a class="btn-plain topbar-link" href="{{ route('cash-closings.index') }}">إغلاقات الصندوق</a>
            @endcan
            <a class="btn-plain topbar-link" href="{{ route('account.password.edit') }}">كلمة المرور</a>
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

    <div class="stats" aria-label="ملخص">
        <div class="stat">
            <div class="label">عدد المشتركين</div>
            <div class="value">{{ $stats['members'] }}</div>
        </div>
        <div class="stat">
            <div class="label">الاشتراكات النشطة</div>
            <div class="value">{{ $stats['subscriptions_by_status']['active'] ?? 0 }}</div>
            <div class="hint">من أصل {{ $stats['subscriptions'] }} اشتراك (مجمدة: {{ $stats['subscriptions_by_status']['frozen'] ?? 0 }}، بانتظار الدفع: {{ $stats['subscriptions_by_status']['pending'] ?? 0 }})</div>
        </div>
        @can('view-subscription-alerts')
        <div class="stat">
            <div class="label">اشتراكات تنتهي خلال {{ $endingSoon['days'] }} أيام</div>
            <div class="value {{ $endingSoon['count'] > 0 ? 'text-danger' : '' }}">{{ $endingSoon['count'] }}</div>
            <div class="hint"><a href="{{ route('subscription-alerts.index') }}">تنبيهات الاشتراكات</a></div>
        </div>
        @endcan
        <div class="stat">
            <div class="label">المستحقات غير المدفوعة</div>
            <div class="value text-danger">{{ number_format($stats['unpaid_amount'], 2) }}</div>
            <div class="hint">{{ $stats['unpaid_count'] }} فاتورة</div>
        </div>
        <div class="stat">
            <div class="label">إجمالي الدفعات المسددة قبل الاستردادات</div>
            <div class="value text-success">{{ number_format($stats['paid_amount'], 2) }}</div>
            <div class="hint">{{ $stats['paid_count'] }} دفعة</div>
        </div>
        @can('view-reports')
        <div class="stat">
            <div class="label">صافي الإيراد</div>
            <div class="value {{ $stats['net_cents'] < 0 ? 'text-danger' : 'text-success' }}">{{ \App\Support\Money::display($stats['net_cents']) }}</div>
            <div class="hint">المسدد ناقص الاستردادات ({{ \App\Support\Money::display($stats['refunded_cents']) }}) · <a href="{{ route('reports.index') }}">التقارير المالية</a></div>
        </div>
        @endcan
    </div>

    <div class="grid">
        @can('create-member')
        <div class="card">
            <h3>إضافة مشترك جديد</h3>
            <form method="POST" action="{{ route('members.store') }}">
                @csrf
                <div><input type="text" name="name" value="{{ old('name') }}" placeholder="اسم المشترك" required></div>
                <div><input type="text" name="phone" value="{{ old('phone') }}" placeholder="رقم الجوال" required></div>
                <div><input type="email" name="email" value="{{ old('email') }}" placeholder="البريد الإلكتروني (اختياري)"></div>
                <button type="submit">اضافة</button>
            </form>
        </div>
        @endcan

        @can('create-subscription')
        <div class="card">
            <h3>إنشاء اشتراك جديد</h3>
            <form method="POST" action="{{ route('subscriptions.store') }}">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div>
                    <select name="member_id" required>
                        <option value="">اختر المشترك</option>
                        @foreach($memberOptions as $member)
                            <option value="{{ $member->id }}" @selected(old('member_id') == $member->id)>
                                {{ $member->name }} ({{ $member->phone }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <select name="plan_id" required>
                        <option value="">اختر الباقة</option>
                        @foreach($plans as $plan)
                            <option value="{{ $plan->id }}" @selected(old('plan_id') == $plan->id)>
                                {{ $plan->name }} - {{ $plan->price }} ({{ $plan->duration_days }} يوم)
                            </option>
                        @endforeach
                    </select>
                </div>
                @can('apply-discount')
                @if($discountOptions->isNotEmpty())
                <div>
                    <select name="discount_id">
                        <option value="">بدون خصم</option>
                        @foreach($discountOptions as $discount)
                            <option value="{{ $discount->id }}" @selected(old('discount_id') == $discount->id)>
                                {{ $discount->name }} - {{ $discount->valueLabel() }} ({{ $discount->plan_name ?? 'كل الباقات' }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <input type="text" name="discount_note" value="{{ old('discount_note') }}" placeholder="ملاحظة الخصم (اختيارية)" maxlength="500">
                </div>
                @endif
                @endcan
                <div>
                    <label>
                        <input type="checkbox" name="pay_now" value="1" @checked(old('pay_now'))>
                        دفع فوري وتفعيل الاشتراك
                    </label>
                </div>
                <div>
                    <select name="payment_method">
                        <option value="cash">نقداً</option>
                        <option value="card">بطاقة</option>
                        <option value="transfer">تحويل بنكي</option>
                    </select>
                </div>
                <button type="submit">إنشاء الاشتراك</button>
            </form>
        </div>
        @endcan

        @can('manage-plans')
        <div class="card">
            <h3>إضافة باقة جديدة</h3>
            <form class="plan-form" method="POST" action="{{ route('plans.store') }}">
                @csrf
                <div><label>اسم الباقة<input type="text" name="name" value="{{ old('name') }}" placeholder="اسم الباقة" required maxlength="255"></label></div>
                <div><label>السعر<input type="number" name="price" value="{{ old('price') }}" placeholder="السعر" required min="0.01" step="0.01"></label></div>
                <div><label>المدة بالأيام<input type="number" name="duration_days" value="{{ old('duration_days') }}" placeholder="المدة بالأيام" required min="1" max="3650"></label></div>
                <div><label>أيام التجميد المسموحة<input type="number" name="max_freeze_days" value="{{ old('max_freeze_days', 0) }}" placeholder="أيام التجميد المسموحة" required min="0" max="365"></label></div>
                <div><label>الوصف (اختياري)<textarea name="description" placeholder="الوصف (اختياري)" maxlength="1000" rows="2">{{ old('description') }}</textarea></label></div>
                <button type="submit">إضافة الباقة</button>
            </form>
        </div>
        @endcan
    </div>

    <h3>الباقات</h3>
    <table>
        <thead>
            <tr>
                <th>الباقة</th>
                <th>الوصف</th>
                <th>السعر</th>
                <th>المدة</th>
                <th>أيام التجميد</th>
                <th>الحالة</th>
                @can('manage-plans')
                <th>الإجراءات</th>
                @endcan
            </tr>
        </thead>
        <tbody>
            @forelse($visiblePlans as $plan)
                <tr @class(['row-muted' => ! $plan->is_active])>
                    <td>{{ $plan->name }}</td>
                    <td>{{ $plan->description }}</td>
                    <td>{{ number_format((float) $plan->price, 2) }}</td>
                    <td>{{ $plan->duration_days }} يوم</td>
                    <td>{{ $plan->max_freeze_days }}</td>
                    <td>
                        <span class="{{ $plan->is_active ? 'text-success' : 'text-danger' }}">{{ $plan->statusLabel() }}</span>
                    </td>
                    @can('manage-plans')
                    <td>
                        <details class="row-edit">
                            <summary>تعديل</summary>
                            <form class="plan-form" method="POST" action="{{ route('plans.update', $plan) }}">
                                @csrf
                                @method('PUT')
                                <div><label>اسم الباقة<input type="text" name="name" value="{{ $plan->name }}" placeholder="اسم الباقة" required maxlength="255"></div>
                                <div><label>السعر<input type="number" name="price" value="{{ $plan->price }}" placeholder="السعر" required min="0.01" step="0.01"></div>
                                <div><label>المدة بالأيام<input type="number" name="duration_days" value="{{ $plan->duration_days }}" placeholder="المدة بالأيام" required min="1" max="3650"></div>
                                <div><label>أيام التجميد المسموحة<input type="number" name="max_freeze_days" value="{{ $plan->max_freeze_days }}" placeholder="أيام التجميد المسموحة" required min="0" max="365"></div>
                                <div><label>الوصف (اختياري)<textarea name="description" placeholder="الوصف (اختياري)" maxlength="1000" rows="2">{{ $plan->description }}</textarea></label></div>
                                <button type="submit">حفظ التعديلات</button>
                            </form>
                        </details>

                        @if($plan->is_active)
                            <form class="inline-form" method="POST" action="{{ route('plans.status', $plan) }}"
                                  onsubmit="return confirm('هل تريد تعطيل هذه الباقة؟ لن تظهر في الاشتراكات الجديدة، والاشتراكات الحالية لن تتغير.');">
                                @csrf
                                <input type="hidden" name="is_active" value="0">
                                <button class="btn-warn" type="submit">تعطيل</button>
                            </form>
                        @else
                            <form class="inline-form" method="POST" action="{{ route('plans.status', $plan) }}">
                                @csrf
                                <input type="hidden" name="is_active" value="1">
                                <button class="btn-success" type="submit">تفعيل</button>
                            </form>
                        @endif

                        <form class="inline-form" method="POST" action="{{ route('plans.destroy', $plan) }}"
                              onsubmit="return confirm('هل تريد حذف هذه الباقة نهائياً؟ لا يمكن حذف باقة مرتبطة بأي اشتراك؛ عطّلها بدلاً من ذلك.');">
                            @csrf
                            @method('DELETE')
                            <button class="btn-danger" type="submit">حذف</button>
                        </form>
                    </td>
                    @endcan
                </tr>
            @empty
                <tr><td colspan="7">لا توجد باقات.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h3>المشتركون وحالة المستحقات</h3>
    @can('view-members')
        <p><a href="{{ route('members.index') }}">ابحث عن مشترك بالاسم أو الجوال أو رقم العضوية، واعرض تفاصيله الكاملة</a></p>
    @endcan
    <table>
        <thead>
            <tr>
                <th>الاسم</th>
                <th>الجوال</th>
                <th>الحالة</th>
                <th>المستحقات غير المدفوعة</th>
                @canany(['manage-members', 'change-member-status'])
                <th>الإجراءات</th>
                @endcanany
            </tr>
        </thead>
        <tbody>
            @forelse($members as $member)
                <tr>
                    <td>
                        @can('view-members')
                            <a href="{{ route('members.show', $member) }}">{{ $member->name }}</a>
                        @else
                            {{ $member->name }}
                        @endcan
                    </td>
                    <td>{{ $member->phone }}</td>
                    <td>
                        <span class="{{ $member->isActive() ? 'text-success' : 'text-danger' }}">{{ $member->statusLabel() }}</span>
                    </td>
                    <td>
                        @if((float) $member->unpaid_amount > 0)
                            <span class="text-danger">{{ number_format((float) $member->unpaid_amount, 2) }} (يوجد مستحق يمنع التجديد)</span>
                        @else
                            <span class="text-success">لا توجد مستحقات</span>
                        @endif
                    </td>
                    @canany(['manage-members', 'change-member-status'])
                    <td>
                        @can('manage-members')
                        <details class="row-edit">
                            <summary>تعديل</summary>
                            <form method="POST" action="{{ route('members.update', $member) }}">
                                @csrf
                                @method('PUT')
                                <div><input type="text" name="name" value="{{ $member->name }}" placeholder="اسم المشترك" required maxlength="255"></div>
                                <div><input type="text" name="phone" value="{{ $member->phone }}" placeholder="رقم الجوال" required maxlength="30"></div>
                                <div><input type="email" name="email" value="{{ $member->email }}" placeholder="البريد الإلكتروني (اختياري)" maxlength="255"></div>
                                <button type="submit">حفظ التعديلات</button>
                            </form>
                        </details>
                        @endcan

                        @can('change-member-status')
                        @if($member->isActive())
                            <form class="inline-form" method="POST" action="{{ route('members.status', $member) }}"
                                  onsubmit="return confirm('هل تريد تعطيل هذا المشترك؟ لن يمكن إنشاء اشتراكات أو تجديدات له حتى يُعاد تفعيله.');">
                                @csrf
                                <input type="hidden" name="status" value="inactive">
                                <button class="btn-warn" type="submit">تعطيل</button>
                            </form>
                        @else
                            <form class="inline-form" method="POST" action="{{ route('members.status', $member) }}">
                                @csrf
                                <input type="hidden" name="status" value="active">
                                <button class="btn-success" type="submit">تفعيل</button>
                            </form>
                        @endif
                        @endcan

                        @can('manage-members')
                        <form class="inline-form" method="POST" action="{{ route('members.destroy', $member) }}"
                              onsubmit="return confirm('هل تريد حذف هذا المشترك؟ سيُخفى من القوائم مع الاحتفاظ بسجلاته المالية. لا يمكن حذف من لديه اشتراك نشط أو مجمد أو مستحقات غير مسددة.');">
                            @csrf
                            @method('DELETE')
                            <button class="btn-danger" type="submit">حذف</button>
                        </form>
                        @endcan
                    </td>
                    @endcanany
                </tr>
            @empty
                <tr><td colspan="6">لا يوجد مشتركون حتى الآن.</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $members])

    <h3>الاشتراكات</h3>
    <table>
        <thead>
            <tr>
                <th>المشترك</th>
                <th>الباقة</th>
                <th>تاريخ البداية</th>
                <th>تاريخ الانتهاء</th>
                <th>الحالة</th>
                <th>أيام التجميد</th>
                <th>الإجراءات</th>
            </tr>
        </thead>
        <tbody>
            @forelse($subscriptions as $sub)
                <tr>
                    <td>{{ $sub->member->name }}@if($sub->member->trashed()) <span class="badge">محذوف</span>@endif</td>
                    <td>
                        {{ $sub->plan->name }}
                        @if($sub->createdBy)
                            <div class="audit-note">أنشأه: {{ $sub->createdBy->name }}</div>
                        @endif
                    </td>
                    <td>{{ $sub->starts_at?->toDateString() }}</td>
                    <td>{{ $sub->ends_at?->toDateString() }}</td>
                    <td>
                        {{ $sub->status }}
                        @if($sub->status === 'cancelled' && $sub->cancelled_at)
                            <div class="audit-note">ملغى في {{ $sub->cancelled_at->format('Y-m-d H:i') }} بواسطة {{ $sub->cancelledBy?->name }}<br>السبب: {{ $sub->cancellation_reason }}</div>
                        @endif
                    </td>
                    <td>{{ $sub->frozen_days_used }} / {{ $sub->plan->max_freeze_days }}</td>
                    <td>
                        @can('renew-subscription')
                        @if($sub->status !== 'cancelled')
                        <form class="inline-form" method="POST" action="{{ route('subscriptions.renew', $sub) }}">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            @can('apply-discount')
                            @php
                                $renewDiscounts = $discountOptions->filter(fn ($d) => $d->plan_id === null || (int) $d->plan_id === (int) $sub->plan_id);
                            @endphp
                            @if($renewDiscounts->isNotEmpty())
                            <select name="discount_id" aria-label="خصم التجديد">
                                <option value="">بدون خصم</option>
                                @foreach($renewDiscounts as $discount)
                                    <option value="{{ $discount->id }}">{{ $discount->name }} - {{ $discount->valueLabel() }}</option>
                                @endforeach
                            </select>
                            @endif
                            @endcan
                            <button type="submit">طلب تجديد</button>
                        </form>
                        @endif
                        @endcan

                        @can('freeze-subscription')
                        @if($sub->status === 'active')
                            <form class="inline-form" method="POST" action="{{ route('subscriptions.freeze', $sub) }}">
                                @csrf
                                <button class="btn-warn" type="submit">تجميد</button>
                            </form>
                        @endif

                        @if($sub->status === 'frozen')
                            <form class="inline-form" method="POST" action="{{ route('subscriptions.unfreeze', $sub) }}">
                                @csrf
                                <button class="btn-success" type="submit">فك التجميد</button>
                            </form>
                        @endif
                        @endcan

                        @can('cancel-subscription')
                        @if(in_array($sub->status, ['active', 'frozen', 'pending'], true))
                        <details class="row-edit">
                            <summary>إلغاء الاشتراك</summary>
                            <form method="POST" action="{{ route('subscriptions.cancel', $sub) }}"
                                  onsubmit="return confirm('هل تريد إلغاء هذا الاشتراك فوراً؟ ستُلغى معه فواتيره غير المسددة. لن تتغير الدفعات المسددة ولن يُنشأ استرداد تلقائي.');">
                                @csrf
                                <label>سبب الإلغاء<textarea name="reason" required maxlength="500" rows="2"></textarea></label>
                                <button class="btn-danger" type="submit">تأكيد إلغاء الاشتراك</button>
                            </form>
                        </details>
                        @endif
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="7">لا توجد اشتراكات مسجلة.</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $subscriptions])

    <h3>المدفوعات والمستحقات</h3>
    <table>
        <thead>
            <tr>
                <th>المشترك</th>
                <th>المبلغ</th>
                <th>الحالة</th>
                <th>البيان</th>
                <th>تسجيل السداد</th>
            </tr>
        </thead>
        <tbody>
            @forelse($payments as $payment)
                <tr>
                    <td>{{ $payment->member->name }}@if($payment->member->trashed()) <span class="badge">محذوف</span>@endif</td>
                    <td>
                        {{ $payment->amount }}
                        @if($payment->refunds->isNotEmpty())
                            <div class="audit-note">المسترد: {{ \App\Services\RefundService::refundedAmount($payment) }}</div>
                        @endif
                    </td>
                    <td>
                        <span class="{{ $payment->status === 'paid' ? 'text-success' : 'text-danger' }}">
                            {{ $payment->status }}
                        </span>
                        @if($payment->status === 'cancelled' && $payment->cancelled_at)
                            <div class="audit-note">ملغاة في {{ $payment->cancelled_at->format('Y-m-d H:i') }} بواسطة {{ $payment->cancelledBy?->name }}<br>السبب: {{ $payment->cancellation_reason }}</div>
                        @endif
                        @foreach($payment->refunds as $refund)
                            <div class="audit-note">استرداد {{ $refund->amount }} في {{ $refund->refunded_at->format('Y-m-d H:i') }} بواسطة {{ $refund->refundedBy?->name }}<br>
                                @if($refund->refunded_from_user_id)
                                    من صندوق: {{ $refund->refundedFrom?->name }} · الوسيلة: {{ \App\Http\Controllers\ReportController::METHOD_LABELS[$refund->refund_method] ?? $refund->refund_method }}<br>
                                @else
                                    الصندوق والوسيلة: غير مسجّلين (استرداد قديم)<br>
                                @endif
                                السبب: {{ $refund->reason }}
                                @can('view-refund-receipt')
                                    <br><a href="{{ route('receipts.refund', $refund) }}" target="_blank" rel="noopener">طباعة إيصال الاسترداد</a>
                                @endcan</div>
                        @endforeach
                    </td>
                    <td>
                        {{ $payment->notes }}
                        @if($payment->createdBy)
                            <div class="audit-note">أصدرها: {{ $payment->createdBy->name }}</div>
                        @endif
                        @if($payment->paidBy)
                            <div class="audit-note">سجّل السداد: {{ $payment->paidBy->name }}@if($payment->paid_at) في {{ $payment->paid_at->format('Y-m-d H:i') }}@endif</div>
                        @endif
                        @if($payment->status === 'paid' && auth()->user()->can('view-payment-receipt') && (! $payment->member->trashed() || auth()->user()->can('view-deleted-members')))
                            <div class="audit-note"><a href="{{ route('receipts.payment', $payment) }}" target="_blank" rel="noopener">طباعة إيصال الدفع</a></div>
                        @endif
                    </td>
                    <td>
                        @if($payment->status === 'unpaid')
                            @can('record-payment')
                            <form class="inline-form" method="POST" action="{{ route('payments.pay', $payment) }}">
                                @csrf
                                <select name="payment_method">
                                    <option value="cash">نقداً</option>
                                    <option value="card">بطاقة</option>
                                    <option value="transfer">تحويل بنكي</option>
                                </select>
                                <button class="btn-success" type="submit">تأكيد الدفع والتجديد</button>
                            </form>
                            @else
                                غير مدفوع
                            @endcan

                            @can('cancel-invoice')
                            <details class="row-edit">
                                <summary>إلغاء الفاتورة</summary>
                                <form method="POST" action="{{ route('payments.cancel', $payment) }}"
                                      onsubmit="return confirm('هل تريد إلغاء هذه الفاتورة غير المسددة؟ لن تُحذف، ولن تُحسب مستحقاً على المشترك.{{ $payment->subscription?->status === 'pending' ? ' سيُلغى معها اشتراكها المعلّق.' : '' }}');">
                                    @csrf
                                    <label>سبب الإلغاء<textarea name="reason" required maxlength="500" rows="2"></textarea></label>
                                    <button class="btn-danger" type="submit">تأكيد إلغاء الفاتورة</button>
                                </form>
                            </details>
                            @endcan
                        @elseif($payment->status === 'paid')
                            مدفوع ({{ $payment->paid_at ? \App\Support\BusinessDay::dateOf($payment->paid_at) : '' }})

                            @can('refund-payment')
                            <details class="row-edit">
                                <summary>استرداد</summary>
                                <form method="POST" action="{{ route('payments.refunds.store', $payment) }}"
                                      onsubmit="return confirm('هل تريد تسجيل هذا الاسترداد؟ لا يمكن حذفه أو تعديله بعد تسجيله، ولن يُلغى الاشتراك تلقائياً.');">
                                    @csrf
                                    <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                    <label>المبلغ (الحد الأقصى {{ number_format((float) $payment->amount - (float) \App\Services\RefundService::refundedAmount($payment), 2, '.', '') }})<input type="number" name="amount" step="0.01" min="0.01" required></label>
                                    <label>من صندوق (الموظف الذي خرج المبلغ من درجه)
                                        <select name="refunded_from_user_id" required>
                                            @php $defaultSource = $refundSources->contains('id', $payment->paid_by) ? $payment->paid_by : auth()->id(); @endphp
                                            @foreach($refundSources as $source)
                                                <option value="{{ $source->id }}" @selected($source->id === $defaultSource)>{{ $source->name }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label>وسيلة الاسترداد
                                        <select name="refund_method" required>
                                            @foreach(['cash' => 'نقداً', 'card' => 'بطاقة', 'transfer' => 'تحويل بنكي'] as $value => $label)
                                                <option value="{{ $value }}" @selected($value === ($payment->payment_method ?? 'cash'))>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label>سبب الاسترداد<textarea name="reason" required maxlength="500" rows="2"></textarea></label>
                                    <button class="btn-danger" type="submit">تأكيد الاسترداد</button>
                                </form>
                            </details>
                            @endcan
                        @elseif($payment->status === 'cancelled')
                            ملغاة
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">لا توجد سجلات مالية.</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $payments])

</body>
</html>