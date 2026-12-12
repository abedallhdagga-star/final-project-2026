<?php

namespace App\Services;

use App\Models\Member;
use App\Models\Subscription;
use App\Support\MemberSearch;
use App\Support\Money;
use App\Support\SearchText;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The member search page (read only). One COUNT and one SELECT per page,
 * whatever the number of members: the unpaid total (in cents) and the
 * latest subscription's status come from correlated subqueries.
 *
 * Every comparison uses bindings; the SQL expressions come from
 * SearchText and contain no user input.
 */
class MemberSearchService
{
    public const PER_PAGE = 15;

    public const STATUS_FILTERS = ['all', 'active', 'inactive', 'dues'];

    public function search(MemberSearch $search, string $status = 'all', bool $withDeleted = false): LengthAwarePaginator
    {
        $query = Member::query()
            ->select('members.*')
            ->selectSub(
                fn (QueryBuilder $q) => $q->from('payments')
                    ->selectRaw(Money::sumCentsSql('payments.amount'))
                    ->whereColumn('payments.member_id', 'members.id')
                    ->where('payments.status', 'unpaid'),
                'unpaid_cents'
            )
            ->selectSub(
                fn (QueryBuilder $q) => $q->from('subscriptions')
                    ->select('subscriptions.status')
                    ->whereColumn('subscriptions.member_id', 'members.id')
                    ->orderByDesc('subscriptions.id')
                    ->limit(1),
                'latest_subscription_status'
            );

        if ($withDeleted) {
            $query->withTrashed();
        }

        $this->applyText($query, $search);
        $this->applyStatus($query, $status);

        // Exact membership number or phone first, then by name, then by
        // id so the order is total and pages never repeat or skip a row.
        if ($search->type === MemberSearch::TYPE_PHONE) {
            $query->orderByRaw(
                'CASE WHEN members.id = ? OR '.SearchText::phoneSql('members.phone').' = ? THEN 0 ELSE 1 END',
                [$search->memberId ?? 0, $search->value]
            );
        }

        return $query
            ->orderBy('members.name')
            ->orderBy('members.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();
    }

    /** Status labels for the latest subscription column. */
    public static function subscriptionStatusLabel(?string $status): string
    {
        return $status === null ? __('members.search.no_subscription') : Subscription::statusLabel($status);
    }

    private function applyText(Builder $query, MemberSearch $search): void
    {
        match ($search->type) {
            MemberSearch::TYPE_NUMBER => $query->whereKey($search->memberId ?? 0),
            MemberSearch::TYPE_PHONE => $query->where(function (Builder $q) use ($search) {
                $q->whereRaw(SearchText::likeSql(SearchText::phoneSql('members.phone')), [SearchText::containsPattern($search->value)]);
                if ($search->memberId !== null) {
                    $q->orWhere('members.id', $search->memberId);
                }
            }),
            MemberSearch::TYPE_NAME => $query->whereRaw(
                SearchText::likeSql(SearchText::nameSql('members.name')),
                [SearchText::containsPattern($search->value)]
            ),
            default => null,
        };
    }

    private function applyStatus(Builder $query, string $status): void
    {
        match ($status) {
            'active' => $query->where('members.status', Member::STATUS_ACTIVE),
            'inactive' => $query->where('members.status', Member::STATUS_INACTIVE),
            'dues' => $query->whereExists(fn (QueryBuilder $q) => $q->from('payments')
                ->selectRaw('1')
                ->whereColumn('payments.member_id', 'members.id')
                ->where('payments.status', 'unpaid')),
            default => null,
        };
    }
}
