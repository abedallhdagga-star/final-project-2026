<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\ReceiptService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Printable receipts (read only). A receipt page writes nothing: printing
 * is the browser's print dialog, and no print count is kept.
 *
 * Anything that has no receipt, or that the user may not see, is a 404,
 * whatever the reason (missing id, invoice not paid, deleted member for a
 * non-admin), so guessing ids tells nothing apart. Not having the ability
 * at all is the usual 403 from the route's can: middleware.
 */
class ReceiptController extends Controller
{
    public const FORMATS = ['a4', 'thermal'];

    public function __construct(
        private readonly ReceiptService $receipts
    ) {}

    public function payment(Request $request, Payment $payment): Response
    {
        // Only a paid invoice has a receipt: not unpaid, cancelled, or the
        // legacy "refunded" status.
        if ($payment->status !== 'paid') {
            abort(404);
        }

        $data = $this->receipts->payment($payment);
        $this->ensureMemberVisible($payment->member);

        return $this->respond('receipts.payment', $data + [
            'format' => $this->format($request),
            // The refunded total is admin-only data (like on the member
            // details page); others only see that refunds exist.
            'showRefundTotals' => Gate::allows('view-reports'),
        ]);
    }

    public function refund(Request $request, Refund $refund): Response
    {
        $data = $this->receipts->refund($refund);
        $this->ensureMemberVisible($refund->payment->member);

        return $this->respond('receipts.refund', $data + [
            'format' => $this->format($request),
        ]);
    }

    private function ensureMemberVisible(?Member $member): void
    {
        if ($member === null || ($member->trashed() && Gate::denies('view-deleted-members'))) {
            abort(404);
        }
    }

    /** A4 unless thermal is asked for; any other value means A4. */
    private function format(Request $request): string
    {
        $format = $request->query('format');

        return is_string($format) && in_array($format, self::FORMATS, true) ? $format : 'a4';
    }

    private function respond(string $view, array $data): Response
    {
        return response()
            ->view($view, $data)
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex');
    }
}
