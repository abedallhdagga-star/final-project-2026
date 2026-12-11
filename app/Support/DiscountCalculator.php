<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use InvalidArgumentException;

/**
 * The amounts of a discounted invoice, in whole cents, without floats
 * (phase 11-2). A percentage is in basis points and rounds half up to
 * the cent: intdiv(list * bp + 5000, 10000), e.g. 15% of 33.33 = 4.9995
 * => 5.00. The largest intermediate value (9,999,999,999 cents * 9,999)
 * fits in a 64-bit int.
 *
 * Refused (BusinessRuleException): a discount that rounds to less than
 * one cent, and a discount that is not below the list price (the net
 * must stay above zero).
 */
final class DiscountCalculator
{
    /**
     * @return array{list: int, discount: int, net: int} cents
     */
    public static function calculate(int $listCents, string $type, ?int $percentBp, ?string $fixedAmount): array
    {
        if ($listCents <= 0) {
            throw new InvalidArgumentException('The list price must be above zero.');
        }

        $discount = match ($type) {
            'percent' => intdiv($listCents * self::basisPoints($percentBp) + 5000, 10000),
            'fixed' => Money::parseCents((string) $fixedAmount),
            default => throw new InvalidArgumentException("Unknown discount type {$type}."),
        };

        if ($discount <= 0) {
            throw new BusinessRuleException('قيمة هذا الخصم على سعر الباقة أقل من قرش واحد، فلا يمكن تطبيقه.');
        }

        if ($discount >= $listCents) {
            throw new BusinessRuleException('قيمة الخصم يجب أن تكون أقل من سعر الباقة ('.Money::format($listCents).').');
        }

        return ['list' => $listCents, 'discount' => $discount, 'net' => $listCents - $discount];
    }

    private static function basisPoints(?int $percentBp): int
    {
        if ($percentBp === null || $percentBp < 1 || $percentBp > 9999) {
            throw new InvalidArgumentException('A percent discount needs basis points between 1 and 9999.');
        }

        return $percentBp;
    }
}
