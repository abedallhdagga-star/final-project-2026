<?php

namespace Tests\Unit;

use App\Exceptions\BusinessRuleException;
use App\Support\DiscountCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Discount amounts in whole cents, never through a float (phase 11-2).
 */
class DiscountCalculatorTest extends TestCase
{
    /**
     * @return array<string, array{0: int, 1: string, 2: ?int, 3: ?string, 4: int, 5: int}>
     */
    public static function amounts(): array
    {
        return [
            '10% of 45.00' => [4500, 'percent', 1000, null, 450, 4050],
            '15% of 33.33 = 4.9995, half up' => [3333, 'percent', 1500, null, 500, 2833],
            '12.5% of 0.04 = 0.005, half up' => [4, 'percent', 1250, null, 1, 3],
            '12.49% of 0.04 = 0.004996, down' => [4, 'percent', 1249, null, 0, 0],
            '33.33% of 100.00' => [10000, 'percent', 3333, null, 3333, 6667],
            '99.99% of 100.00' => [10000, 'percent', 9999, null, 9999, 1],
            '0.01% of 100.00' => [10000, 'percent', 1, null, 1, 9999],
            '0.01% of 50.00 = 0.005, half up' => [5000, 'percent', 1, null, 1, 4999],
            'fixed 5.00 of 45.00' => [4500, 'fixed', null, '5.00', 500, 4000],
            'fixed 0.01 of 0.02' => [2, 'fixed', null, '0.01', 1, 1],
            'fixed 44.99 of 45.00' => [4500, 'fixed', null, '44.99', 4499, 1],
            'largest price, 99.99%' => [9999999999, 'percent', 9999, null, 9998999999, 1000000],
        ];
    }

    #[DataProvider('amounts')]
    public function test_amounts_in_cents(int $list, string $type, ?int $bp, ?string $fixed, int $discount, int $net): void
    {
        if ($discount === 0) {
            $this->expectException(BusinessRuleException::class);
        }

        $result = DiscountCalculator::calculate($list, $type, $bp, $fixed);

        $this->assertSame(['list' => $list, 'discount' => $discount, 'net' => $net], $result);
        $this->assertSame($list, $result['discount'] + $result['net']);
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: ?int, 3: ?string, 4: string}>
     */
    public static function refusals(): array
    {
        return [
            'rounds to zero: 0.01% of 10.00' => [1000, 'percent', 1, null, 'أقل من قرش'],
            '99.99% of 0.01 rounds to the whole price' => [1, 'percent', 9999, null, 'يجب أن تكون أقل من سعر الباقة (0.01)'],
            'fixed equal to the price' => [4500, 'fixed', null, '45.00', 'يجب أن تكون أقل من سعر الباقة (45.00)'],
            'fixed above the price' => [4500, 'fixed', null, '50.00', 'يجب أن تكون أقل من سعر الباقة (45.00)'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_refusals(int $list, string $type, ?int $bp, ?string $fixed, string $message): void
    {
        $this->expectException(BusinessRuleException::class);
        $this->expectExceptionMessage($message);

        DiscountCalculator::calculate($list, $type, $bp, $fixed);
    }

    public function test_invalid_input_is_a_programming_error(): void
    {
        foreach ([
            [0, 'percent', 1000, null],
            [4500, 'percent', null, null],
            [4500, 'percent', 10000, null],
            [4500, 'percent', 0, null],
            [4500, 'other', 1000, null],
            [4500, 'fixed', null, '1.234'],
        ] as $args) {
            try {
                DiscountCalculator::calculate(...$args);
                $this->fail('Accepted: '.json_encode($args));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
