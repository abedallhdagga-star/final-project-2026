<?php

namespace Tests\Unit;

use App\Support\Money;
use App\Support\Percent;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Discount percentages are stored as whole basis points and amounts as
 * whole cents, parsed from text without a float.
 */
class PercentTest extends TestCase
{
    /** @return array<string, array{0: string, 1: int}> */
    public static function percentages(): array
    {
        return [
            'whole' => ['10', 1000],
            'one decimal' => ['12.5', 1250],
            'two decimals' => ['12.50', 1250],
            'smallest' => ['0.01', 1],
            'largest' => ['99.99', 9999],
            'leading zero' => ['07.05', 705],
            'spaces' => [' 15 ', 1500],
            'float trap' => ['0.29', 29], // (int) (0.29 * 100) would be 28
        ];
    }

    #[DataProvider('percentages')]
    public function test_percentages_become_basis_points(string $text, int $basisPoints): void
    {
        $this->assertSame($basisPoints, Percent::toBasisPoints($text));
    }

    public function test_basis_points_are_shown_without_trailing_zeros(): void
    {
        $this->assertSame(['10', '12.5', '0.01', '99.99', '0', '1.05'], array_map(
            fn (int $bp) => Percent::format($bp), [1000, 1250, 1, 9999, 0, 105]
        ));
    }

    /** @return array<string, array{0: string}> */
    public static function invalid(): array
    {
        return ['three decimals' => ['12.345'], 'sign' => ['+5'], 'negative' => ['-5'], 'no integer part' => ['.5'],
            'exponent' => ['1e2'], 'comma' => ['12,5'], 'empty' => [''], 'text' => ['abc']];
    }

    #[DataProvider('invalid')]
    public function test_invalid_text_is_refused(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);
        Percent::toBasisPoints($text);
    }

    public function test_amounts_are_parsed_to_cents_without_a_float(): void
    {
        $this->assertSame([4500, 50, 1200, 1, 9999999999, 29, -1250],
            array_map(fn (string $a) => Money::parseCents($a), ['45.00', '0.5', '12', '0.01', '99999999.99', '0.29', '-12.50']));

        $this->expectException(InvalidArgumentException::class);
        Money::parseCents('1.234');
    }
}
