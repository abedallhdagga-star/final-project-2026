<?php

namespace App\Http\Controllers;

use App\Models\CashClosing;
use App\Models\User;
use App\Services\CashClosingService;
use App\Services\FinancialReportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Daily cash closing. Staff close their own drawer (close-own-cash); admins
 * see every drawer and closing (view-cash-closings), close a drawer on a
 * staff member's behalf (close-cash-for-others), approve closings and add
 * corrections (approve-cash-closing). Whose drawer is closed comes from the
 * login or from the route, never from request input.
 */
class CashClosingController extends Controller
{
    private const PER_PAGE = 15;

    public function __construct(
        private readonly CashClosingService $closings
    ) {}

    /** The signed-in staff member's open drawer and their past closings. */
    public function own(Request $request): View
    {
        $user = $request->user();

        return view('cash-closing.own', [
            'drawer' => $this->closings->openDrawer($user),
            'history' => CashClosing::query()->where('user_id', $user->id)
                ->withSum('adjustments', 'amount')
                ->orderByDesc('business_date')
                ->paginate(self::PER_PAGE)
                ->withQueryString(),
        ]);
    }

    public function storeOwn(Request $request): RedirectResponse
    {
        return $this->close($request, $request->user());
    }

    /** Admin overview: every staff drawer and every closing. */
    public function index(): View
    {
        $open = $this->closings->openCountsByOwner();
        $lastClosed = CashClosing::query()->groupBy('user_id')
            ->selectRaw('user_id, MAX(business_date) as last_date')
            ->pluck('last_date', 'user_id')
            ->map(fn ($date) => substr((string) $date, 0, 10));
        $today = FinancialReportService::today()->format('Y-m-d');

        $staff = User::query()->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'role', 'is_active'])
            ->map(function (User $user) use ($open, $lastClosed, $today) {
                $last = $lastClosed[$user->id] ?? null;
                $oldest = $open[$user->id]['oldest'] ?? null;

                return [
                    'user' => $user,
                    'open_count' => $open[$user->id]['count'] ?? 0,
                    'last_closed' => $last,
                    // A suggestion only: the service checks the order again.
                    'next_date' => $oldest !== null && ($last === null || $oldest > $last) ? $oldest : $today,
                ];
            });

        return view('cash-closing.index', [
            'configured' => CashClosingService::startDate() !== null,
            'startDate' => CashClosingService::startDate(),
            'staff' => $staff,
            'closings' => CashClosing::query()
                ->with(['user:id,name', 'closedBy:id,name', 'approvedBy:id,name'])
                ->withSum('adjustments', 'amount')
                ->orderByDesc('business_date')->orderByDesc('id')
                ->paginate(self::PER_PAGE)
                ->withQueryString(),
        ]);
    }

    public function storeFor(Request $request, User $user): RedirectResponse
    {
        return $this->close($request, $user);
    }

    public function show(Request $request, CashClosing $closing): View
    {
        Gate::authorize('view-cash-closing', $closing);

        $closing->load([
            'user:id,name', 'closedBy:id,name', 'approvedBy:id,name',
            'items' => fn ($q) => $q->orderBy('occurred_at')->orderBy('id'),
            'items.payment:id,member_id,amount,payment_method',
            'items.payment.member' => fn ($q) => $q->withTrashed()->select('id', 'name', 'deleted_at'),
            'items.refund:id,payment_id,refunded_by,reason',
            'items.refund.refundedBy:id,name',
            'items.refund.payment:id,member_id',
            'items.refund.payment.member' => fn ($q) => $q->withTrashed()->select('id', 'name', 'deleted_at'),
            'adjustments' => fn ($q) => $q->orderBy('id'),
            'adjustments.createdBy:id,name',
        ]);

        return view('cash-closing.show', [
            'closing' => $closing,
            'selfApprovalBlocked' => Gate::allows('approve-cash-closing') && ! $closing->isApproved()
                && CashClosingService::selfApprovalBlocked($closing, $request->user()),
        ]);
    }

    public function approve(Request $request, CashClosing $closing): RedirectResponse
    {
        $this->closings->approve($closing, $request->user());

        return redirect()->route('cash-closings.show', $closing)->with('success', 'تم اعتماد الإغلاق. لا يمكن تعديله بعد الآن.');
    }

    public function storeAdjustment(Request $request, CashClosing $closing): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'not_in:0', 'min:-99999999.99', 'max:99999999.99'],
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'amount.required' => 'يجب إدخال مبلغ التصحيح.',
            'amount.numeric' => 'يجب أن يكون مبلغ التصحيح رقماً.',
            'amount.decimal' => 'يجب ألا يزيد مبلغ التصحيح عن منزلتين عشريتين.',
            'amount.not_in' => 'يجب ألا يكون مبلغ التصحيح صفراً.',
            'amount.min' => 'مبلغ التصحيح كبير جداً.',
            'amount.max' => 'مبلغ التصحيح كبير جداً.',
            'reason.required' => 'يجب كتابة سبب التصحيح.',
            'reason.string' => 'سبب التصحيح غير صالح.',
            'reason.max' => 'يجب ألا يتجاوز سبب التصحيح 500 حرف.',
        ]);

        $this->closings->addAdjustment($closing, $request->user(), (string) $validated['amount'], $validated['reason']);

        return redirect()->route('cash-closings.show', $closing)->with('success', 'تمت إضافة قيد التصحيح. بقي الإغلاق الأصلي كما هو.');
    }

    private function close(Request $request, User $owner): RedirectResponse
    {
        $validated = $request->validate([
            'business_date' => ['required', 'date_format:Y-m-d'],
            'counted_cash' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ], [
            'business_date.required' => 'يجب اختيار يوم العمل.',
            'business_date.date_format' => 'تاريخ يوم العمل غير صالح.',
            'counted_cash.required' => 'يجب إدخال المبلغ النقدي المعدود في الدرج.',
            'counted_cash.numeric' => 'يجب أن يكون المبلغ المعدود رقماً.',
            'counted_cash.decimal' => 'يجب ألا يزيد المبلغ المعدود عن منزلتين عشريتين.',
            'counted_cash.min' => 'لا يمكن أن يكون المبلغ المعدود سالباً.',
            'counted_cash.max' => 'المبلغ المعدود كبير جداً.',
            'notes.string' => 'الملاحظة غير صالحة.',
            'notes.max' => 'يجب ألا تتجاوز الملاحظة 500 حرف.',
            'idempotency_key.string' => 'الطلب غير صالح.',
            'idempotency_key.max' => 'الطلب غير صالح.',
        ]);

        $closing = $this->closings->close(
            owner: $owner,
            by: $request->user(),
            businessDate: $validated['business_date'],
            countedCash: (string) $validated['counted_cash'],
            notes: $validated['notes'] ?? null,
            idempotencyKey: $validated['idempotency_key'] ?? null,
        );

        return redirect()->route('cash-closings.show', $closing)->with('success', 'تم إغلاق الصندوق. لا يمكن تعديل هذا الإغلاق.');
    }
}
