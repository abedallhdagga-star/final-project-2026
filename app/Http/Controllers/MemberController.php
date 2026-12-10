<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Services\MemberService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MemberController extends Controller
{
    public function __construct(
        private readonly MemberService $memberService
    ) {}

    public function index(): RedirectResponse
    {
        return redirect()->route('dashboard');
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
            ->with('success', 'تم إضافة المشترك بنجاح.');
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
            ->with('success', 'تم تحديث بيانات المشترك.');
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
                ? 'تم تفعيل المشترك.'
                : 'تم تعطيل المشترك. لن يمكن إنشاء اشتراكات أو تجديدات له حتى يُفعّل.');
    }

    public function destroy(Member $member): RedirectResponse
    {
        $this->memberService->deleteMember($member);

        return redirect()
            ->route('dashboard')
            ->with('success', 'تم حذف المشترك.');
    }
}
