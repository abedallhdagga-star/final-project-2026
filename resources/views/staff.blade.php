@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الموظفون</title>
    <meta name="color-scheme" content="light">
    <style>
        @include('partials.styles')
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
            <span><bdi>{{ auth()->user()->name }}</bdi></span>
            <span class="badge">{{ __('common.roles.'.auth()->user()->role) }}</span>
            <a class="btn-plain topbar-link" href="{{ route('dashboard') }}">{{ __('common.nav.dashboard') }}</a>
            @include('partials.locale-switch')
            <form class="inline-form" method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="btn-plain" type="submit">{{ __('common.nav.logout') }}</button>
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
                <input id="new-name" type="text" name="name" dir="auto" value="{{ old('name') }}" required maxlength="255">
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
                    <td><bdi>{{ $account->name }}</bdi> @if($isMe)<span class="badge">أنت</span>@endif</td>
                    <td><bdi dir="ltr">{{ $account->email }}</bdi></td>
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
                                @if($account->deactivatedBy) بواسطة <bdi>{{ $account->deactivatedBy->name }}</bdi> @endif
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
                                <input type="text" name="name" dir="auto" value="{{ $account->name }}" required maxlength="255">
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
