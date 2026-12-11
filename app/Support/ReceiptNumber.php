<?php

namespace App\Support;

/**
 * Receipt numbers are the record ids with a prefix: P-000123 for a payment,
 * R-000017 for a refund. Ids are permanent (financial rows are never
 * deleted), so a number always points to the same record. Payment ids also
 * count unpaid and cancelled invoices, so payment receipt numbers have gaps.
 */
final class ReceiptNumber
{
    public static function payment(int $id): string
    {
        return 'P-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    public static function refund(int $id): string
    {
        return 'R-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }
}
