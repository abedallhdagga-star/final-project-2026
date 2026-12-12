<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Services\MemberProfileService;
use App\Services\MemberSearchService;
use App\Services\MemberService;
use App\Support\MemberSearch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class MemberController extends Controller
{
    public function __construct(
        private readonly MemberService $memberService
    ) {}

    /**
     * Member search (read only). Invalid input shows the page with the
     * error instead of redirecting back (a GET has nowhere to go back to)
     * and runs no member query. The search text is never logged.
     */
    public function index(Request $request, MemberSearchService $searchService): Response
    {
        $validator = Validator::make($request->query(), [
            'q' => ['nullable', 'string', 'max:'.MemberSearch::MAX_LENGTH],
            'status' => ['nullable', Rule::in(MemberSearchService::STATUS_FILTERS)],
            'deleted' => ['nullable', Rule::in(['0', '1'])],
        ], [
            'q.max' => __('members.search.too_long', ['max' => MemberSearch::MAX_LENGTH]),
            'q.string' => __('members.search.invalid_text'),
            'status.in' => __('members.search.invalid_status'),
            'deleted.in' => __('members.search.invalid_deleted'),
        ]);

        $withDeleted = $request->query('deleted') === '1';

        // Deleted members are for admins only; the option is checked here,
        // not just hidden in the form.
        if ($withDeleted && Gate::denies('view-deleted-members')) {
            abort(403);
        }

        $q = is_string($request->query('q')) ? $request->query('q') : '';
        $status = is_string($request->query('status')) && in_array($request->query('status'), MemberSearchService::STATUS_FILTERS, true)
            ? $request->query('status')
            : 'all';

        $search = MemberSearch::fromInput($q);
        $errors = $validator->fails() ? $validator->errors()->all() : (array) $search->error;

        $members = $errors === [] ? $searchService->search($search, $status, $withDeleted) : null;

        return response()->view('members.index', [
            'members' => $members,
            'q' => $q,
            'status' => $status,
            'withDeleted' => $withDeleted,
            'searchErrors' => $errors,
        ], $errors === [] ? 200 : 422);
    }

    /**
     * Member details (read only). The route binds deleted members too:
     * admins see them marked as deleted, anyone else gets a 404, as if
     * the member did not exist.
     */
    public function show(Member $member, MemberProfileService $profiles): Response
    {
        if ($member->trashed() && Gate::denies('view-deleted-members')) {
            abort(404);
        }

        return response()->view('members.show', [
            'member' => $member,
            'summary' => $profiles->summary($member, withRefunds: Gate::allows('view-reports')),
            'subscriptions' => $profiles->subscriptions($member),
            'payments' => $profiles->payments($member),
            'timeline' => $profiles->timeline($member),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:30', 'unique:members,phone'],
            'email' => ['nullable', 'email', 'max:255', 'unique:members,email'],
        ]);

        Member::create($validated);

        return redirect()
            ->route('dashboard')
            ->with('success', __('members.flash.created'));
    }

    public function update(Request $request, Member $member): RedirectResponse
    {
        // The unique rules also count soft-deleted members, matching the
        // database's unique indexes.
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:30', Rule::unique('members', 'phone')->ignore($member->id)],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('members', 'email')->ignore($member->id)],
        ]);

        $this->memberService->updateMember($member, $validated);

        return redirect()
            ->route('dashboard')
            ->with('success', __('members.flash.updated'));
    }

    public function updateStatus(Request $request, Member $member): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in([Member::STATUS_ACTIVE, Member::STATUS_INACTIVE])],
        ]);

        $this->memberService->setStatus($member, $validated['status']);

        return redirect()
            ->route('dashboard')
            ->with('success', $validated['status'] === Member::STATUS_ACTIVE
                ? __('members.flash.activated')
                : __('members.flash.deactivated'));
    }

    public function destroy(Member $member): RedirectResponse
    {
        $this->memberService->deleteMember($member);

        return redirect()
            ->route('dashboard')
            ->with('success', __('members.flash.deleted'));
    }
}
