    <div class="topbar">
        <h2>{{ $title }}</h2>
        <div class="user-box">
            <span><bdi>{{ auth()->user()->name }}</bdi></span>
            <span class="badge">{{ auth()->user()->roleLabel() }}</span>
            <a class="btn-plain topbar-link" href="{{ route('dashboard') }}">لوحة التحكم</a>
            @can('view-members')
                <a class="btn-plain topbar-link" href="{{ route('members.index') }}">البحث عن المشتركين</a>
            @endcan
            @can('view-subscription-alerts')
                <a class="btn-plain topbar-link" href="{{ route('subscription-alerts.index') }}">تنبيهات الاشتراكات</a>
            @endcan
            @can('close-own-cash')
                <a class="btn-plain topbar-link" href="{{ route('cash-closing.own') }}">{{ __('common.nav.my_cash_closing') }}</a>
            @endcan
            @can('view-cash-closings')
                <a class="btn-plain topbar-link" href="{{ route('cash-closings.index') }}">{{ __('common.nav.cash_closings_log') }}</a>
            @endcan
            @can('view-reports')
                <a class="btn-plain topbar-link" href="{{ route('reports.index') }}">التقارير المالية</a>
            @endcan
            @include('partials.locale-switch')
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
