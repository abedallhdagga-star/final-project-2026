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
        .alert-success { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; padding: 12px 14px; border-radius: 10px; margin-bottom: 18px; }
        .alert-error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; padding: 12px 14px; border-radius: 10px; margin-bottom: 18px; }
        .text-danger { color: var(--danger); font-weight: bold; }
        .text-success { color: var(--success); font-weight: bold; }
        .inline-form { display: inline-block; margin-left: 4px; }
    </style>
</head>
<body>

    <h2>ادارة اشتراكات</h2>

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

    <div class="grid">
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

        <div class="card">
            <h3>إنشاء اشتراك جديد</h3>
            <form method="POST" action="{{ route('subscriptions.store') }}">
                @csrf
                <div>
                    <select name="member_id" required>
                        <option value="">اختر المشترك</option>
                        @foreach($members as $member)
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
    </div>

    <h3>المشتركون وحالة المستحقات</h3>
    <table>
        <thead>
            <tr>
                <th>الاسم</th>
                <th>الجوال</th>
                <th>المستحقات غير المدفوعة</th>
            </tr>
        </thead>
        <tbody>
            @forelse($members as $member)
                <tr>
                    <td>{{ $member->name }}</td>
                    <td>{{ $member->phone }}</td>
                    <td>
                        @if($member->hasUnpaidDues())
                            <span class="text-danger">{{ $member->unpaidAmount() }} (يوجد مستحق يمنع التجديد)</span>
                        @else
                            <span class="text-success">لا توجد مستحقات</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="3">لا يوجد مشتركون حتى الآن.</td></tr>
            @endforelse
        </tbody>
    </table>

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
                    <td>{{ $sub->member->name }}</td>
                    <td>{{ $sub->plan->name }}</td>
                    <td>{{ $sub->starts_at?->toDateString() }}</td>
                    <td>{{ $sub->ends_at?->toDateString() }}</td>
                    <td>{{ $sub->status }}</td>
                    <td>{{ $sub->frozen_days_used }} / {{ $sub->plan->max_freeze_days }}</td>
                    <td>
                        <form class="inline-form" method="POST" action="{{ route('subscriptions.renew', $sub) }}">
                            @csrf
                            <button type="submit">طلب تجديد</button>
                        </form>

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
                    </td>
                </tr>
            @empty
                <tr><td colspan="7">لا توجد اشتراكات مسجلة.</td></tr>
            @endforelse
        </tbody>
    </table>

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
                    <td>{{ $payment->member->name }}</td>
                    <td>{{ $payment->amount }}</td>
                    <td>
                        <span class="{{ $payment->status === 'paid' ? 'text-success' : 'text-danger' }}">
                            {{ $payment->status }}
                        </span>
                    </td>
                    <td>{{ $payment->notes }}</td>
                    <td>
                        @if($payment->status === 'unpaid')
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
                            مدفوع ({{ $payment->paid_at?->toDateString() }})
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">لا توجد سجلات مالية.</td></tr>
            @endforelse
        </tbody>
    </table>

</body>
</html>