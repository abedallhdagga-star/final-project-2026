<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الموظفون</title>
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

    <div class="topbar">
        <h2>الموظفون</h2>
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
        لا يُحذف أي حساب نهائياً؛ يُعطَّل بدلاً من ذلك، ويبقى اسمه ظاهراً على العمليات التي نفّذها.
        تعطيل الحساب أو تعيين كلمة مرور جديدة له يُنهي كل جلساته فوراً. الموظف الذي يُعيَّن له حساب أو كلمة مرور يجب أن يغيّرها عند الدخول التالي.
    </div>

    <div class="grid">
        <div class="card">
            <h3>إضافة موظف</h3>
            <form method="POST" action="{{ route('staff.store') }}" class="form-row">
                @csrf
                <label for="new-name">الاسم</label>
                <input id="new-name" type="text" name="name" value="{{ old('name') }}" required maxlength="255">
                <label for="new-email">البريد الإلكتروني</label>
                <input id="new-email" type="email" name="email" value="{{ old('email') }}" required maxlength="255" dir="ltr">
                <label for="new-role">الدور</label>
                <select id="new-role" name="role" required>
                    <option value="cashier" @selected(old('role') === 'cashier')>كاشير</option>
                    <option value="admin" @selected(old('role') === 'admin')>مدير</option>
                </select>
                <label for="new-password">كلمة مرور مؤقتة (10 أحرف على الأقل)</label>
                <input id="new-password" type="password" name="password" required minlength="10" autocomplete="new-password">
                <label for="new-password-confirmation">تأكيد كلمة المرور</label>
                <input id="new-password-confirmation" type="password" name="password_confirmation" required minlength="10" autocomplete="new-password">
                <button type="submit">إنشاء الحساب</button>
            </form>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>الاسم</th>
                <th>البريد الإلكتروني</th>
                <th>الدور</th>
                <th>الحالة</th>
                <th>إجراءات</th>
            </tr>
        </thead>
        <tbody>
            @foreach($staff as $account)
                @php $isMe = $account->id === auth()->id(); @endphp
                <tr @class(['row-muted' => ! $account->is_active])>
                    <td>{{ $account->name }} @if($isMe)<span class="badge">أنت</span>@endif</td>
                    <td dir="ltr" style="text-align: right">{{ $account->email }}</td>
                    <td>{{ $account->roleLabel() }}</td>
                    <td>
                        @if($account->is_active)
                            <span class="status-on">فعّال</span>
                            @if($account->must_change_password)
                                <div class="audit-note">يجب تغيير كلمة المرور عند الدخول التالي</div>
                            @endif
                        @else
                            <span class="status-off">معطّل</span>
                            <div class="audit-note">
                                منذ {{ $account->deactivated_at ? \App\Support\BusinessDay::local($account->deactivated_at)->format('Y-m-d H:i') : '' }}
                                @if($account->deactivatedBy) بواسطة {{ $account->deactivatedBy->name }} @endif
                            </div>
                        @endif
                    </td>
                    <td>
                        <details class="row-edit">
                            <summary>تعديل</summary>
                            <form method="POST" action="{{ route('staff.update', $account) }}" class="form-row">
                                @csrf
                                @method('PUT')
                                <label>الاسم</label>
                                <input type="text" name="name" value="{{ $account->name }}" required maxlength="255">
                                <label>الدور</label>
                                <select name="role" required>
                                    <option value="cashier" @selected($account->role === 'cashier')>كاشير</option>
                                    <option value="admin" @selected($account->role === 'admin')>مدير</option>
                                </select>
                                <button type="submit">حفظ</button>
                            </form>
                        </details>
                        <details class="row-edit">
                            <summary>كلمة مرور جديدة</summary>
                            <form method="POST" action="{{ route('staff.password', $account) }}" class="form-row">
                                @csrf
                                <label>كلمة المرور الجديدة</label>
                                <input type="password" name="password" required minlength="10" autocomplete="new-password">
                                <label>تأكيد كلمة المرور</label>
                                <input type="password" name="password_confirmation" required minlength="10" autocomplete="new-password">
                                <button class="btn-warn" type="submit" onclick="return confirm('سيتم إنهاء كل جلسات هذا الحساب. متابعة؟')">تعيين</button>
                            </form>
                        </details>
                        @unless($isMe)
                            <form class="inline-form" method="POST" action="{{ route('staff.status', $account) }}">
                                @csrf
                                <input type="hidden" name="active" value="{{ $account->is_active ? 0 : 1 }}">
                                @if($account->is_active)
                                    <button class="btn-danger" type="submit" onclick="return confirm('تعطيل هذا الحساب وإنهاء جلساته؟')">تعطيل</button>
                                @else
                                    <button class="btn-success" type="submit">إعادة تفعيل</button>
                                @endif
                            </form>
                        @endunless
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
