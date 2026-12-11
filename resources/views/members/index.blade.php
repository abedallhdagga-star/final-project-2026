@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>البحث عن المشتركين</title>
    <meta name="color-scheme" content="light">
    @include('cash-closing.partials.styles')
</head>
<body>
@php
    $statusOptions = ['all' => 'الكل', 'active' => 'نشط', 'inactive' => 'معطّل', 'dues' => 'لديه مستحقات'];
@endphp

    @include('cash-closing.partials.topbar', ['title' => 'البحث عن المشتركين'])

    @if($searchErrors !== [])
        <div class="alert-error" role="alert">
            @foreach($searchErrors as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <div class="card" style="margin-bottom: 24px;">
        {{-- GET form: submitting it sends no page number, so a new search starts on page 1. --}}
        <form method="GET" action="{{ route('members.index') }}" class="filters" role="search">
            <div>
                <label for="q">الاسم أو الجوال أو رقم العضوية</label>
                <input type="search" id="q" name="q" value="{{ $q }}" maxlength="{{ \App\Support\MemberSearch::MAX_LENGTH }}"
                       placeholder="مثال: أحمد، 0599، ‎#000123" style="min-width: 280px;">
            </div>
            <div>
                <label for="status">الحالة</label>
                <select id="status" name="status">
                    @foreach($statusOptions as $value => $label)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @can('view-deleted-members')
                <div>
                    <label>
                        <input type="checkbox" name="deleted" value="1" @checked($withDeleted)>
                        عرض المحذوفين
                    </label>
                </div>
            @endcan
            <div>
                <button type="submit">بحث</button>
                <a class="btn-plain btn-link" href="{{ route('members.index') }}">مسح البحث</a>
            </div>
        </form>
        <div class="audit-note">
            البحث بالاسم يتجاهل الفرق بين (أ إ آ ا) و(ة ه) و(ى ي) و(ؤ و) و(ئ ي) والتشكيل. البحث بالأرقام (3 أرقام أو أكثر) يبحث في الجوال وفي رقم العضوية،
            واكتب ‎#123 أو M-123 للبحث برقم العضوية فقط.
        </div>
    </div>

    @if($members !== null)
        <table>
            <thead>
                <tr>
                    <th>رقم العضوية</th>
                    <th>الاسم</th>
                    <th>الجوال</th>
                    <th>الحالة</th>
                    <th class="num">المستحقات غير المسددة</th>
                    <th>آخر اشتراك</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($members as $member)
                    @php $unpaid = \App\Support\Money::cents($member->unpaid_cents); @endphp
                    <tr class="{{ $member->trashed() ? 'row-muted' : '' }}">
                        <td dir="ltr" style="text-align: right;">{{ $member->membershipNumber() }}</td>
                        <td>
                            {{ $member->name }}
                            @if($member->trashed())
                                <span class="badge">محذوف</span>
                            @endif
                        </td>
                        <td dir="ltr" style="text-align: right;">{{ $member->phone }}</td>
                        <td><span class="{{ $member->isActive() ? 'text-success' : 'text-danger' }}">{{ $member->statusLabel() }}</span></td>
                        <td class="num">
                            @if($unpaid > 0)
                                <span class="text-danger">{{ \App\Support\Money::display($unpaid) }}</span>
                            @else
                                <span class="text-success">0.00</span>
                            @endif
                        </td>
                        <td>{{ \App\Services\MemberSearchService::subscriptionStatusLabel($member->latest_subscription_status) }}</td>
                        <td><a href="{{ route('members.show', $member) }}">التفاصيل</a></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7">
                            @if($q !== '')
                                لا توجد نتائج مطابقة لـ «{{ $q }}».
                            @else
                                لا يوجد مشتركون مطابقون لهذا الفلتر.
                            @endif
                            <a class="btn-plain btn-link" href="{{ route('members.index') }}">مسح البحث</a>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        @include('partials.pagination', ['paginator' => $members])
    @endif
</body>
</html>
