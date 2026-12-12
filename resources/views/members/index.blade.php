@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('members.search.title') }}</title>
    <meta name="color-scheme" content="light">
    @include('cash-closing.partials.styles')
</head>
<body>
@php
    $statusOptions = collect(['all', 'active', 'inactive', 'dues'])->mapWithKeys(fn ($value) => [$value => __('members.search.filters.'.$value)])->all();
@endphp

    @include('cash-closing.partials.topbar', ['title' => __('members.search.title')])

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
                <label for="q">{{ __('members.search.query') }}</label>
                <input type="search" id="q" name="q" dir="auto" value="{{ $q }}" maxlength="{{ \App\Support\MemberSearch::MAX_LENGTH }}"
                       placeholder="{{ __('members.search.placeholder') }}" style="min-width: 280px;">
            </div>
            <div>
                <label for="status">{{ __('members.search.status') }}</label>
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
                        {{ __('members.search.show_deleted') }}
                    </label>
                </div>
            @endcan
            <div>
                <button type="submit">{{ __('members.search.submit') }}</button>
                <a class="btn-plain btn-link" href="{{ route('members.index') }}">{{ __('members.search.clear') }}</a>
            </div>
        </form>
        <div class="audit-note">
            {{ __('members.search.help_name') }}
            {{ __('members.search.help_number') }}
        </div>
    </div>

    @if($members !== null)
        <table>
            <thead>
                <tr>
                    <th>{{ __('members.search.columns.number') }}</th>
                    <th>{{ __('members.search.columns.name') }}</th>
                    <th>{{ __('members.search.columns.phone') }}</th>
                    <th>{{ __('members.search.columns.status') }}</th>
                    <th class="num">{{ __('members.search.columns.unpaid') }}</th>
                    <th>{{ __('members.search.columns.latest') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($members as $member)
                    @php $unpaid = \App\Support\Money::cents($member->unpaid_cents); @endphp
                    <tr class="{{ $member->trashed() ? 'row-muted' : '' }}">
                        <td><bdi dir="ltr">{{ $member->membershipNumber() }}</bdi></td>
                        <td>
                            <bdi>{{ $member->name }}</bdi>
                            @if($member->trashed())
                                <span class="badge">{{ __('members.deleted_badge') }}</span>
                            @endif
                        </td>
                        <td><bdi dir="ltr">{{ $member->phone }}</bdi></td>
                        <td><span class="{{ $member->isActive() ? 'text-success' : 'text-danger' }}">{{ $member->statusLabel() }}</span></td>
                        <td class="num">
                            @if($unpaid > 0)
                                <span class="text-danger">{{ \App\Support\Money::display($unpaid) }}</span>
                            @else
                                <span class="text-success">0.00</span>
                            @endif
                        </td>
                        <td>{{ \App\Services\MemberSearchService::subscriptionStatusLabel($member->latest_subscription_status) }}</td>
                        <td><a href="{{ route('members.show', $member) }}">{{ __('members.search.details') }}</a></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7">
                            @if($q !== '')
                                {{ __('members.search.no_results', ['q' => $q]) }}
                            @else
                                {{ __('members.search.no_filter_results') }}
                            @endif
                            <a class="btn-plain btn-link" href="{{ route('members.index') }}">{{ __('members.search.clear') }}</a>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        @include('partials.pagination', ['paginator' => $members])
    @endif
</body>
</html>
