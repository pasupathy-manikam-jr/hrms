<?php

namespace App\Support\Statutory;

/**
 * PCB / Monthly Tax Deduction (MTD) by LHDN's yearly "Specification for MTD Calculations Using Computerised
 * Calculation", formula 1 (normal remuneration). The reliefs and Table 1 are kept per year in RULES:
 *
 *   MTD = [ (P − M) × R + B − (Z + X) ] / (n + 1)        Net MTD = MTD − zakat paid this month
 *   P   = Σ(Y − K) + (Y1 − K1) + (Y2 − K2) × n − (D + S + DU + SU + Q × C + ΣLP + LP1)
 *
 * Calculations keep two decimals (further digits are dropped); the result is rounded up to the next 5 sen and is
 * not deducted when below RM10. Non-residents pay a flat 30%. Amounts in and out are in sen.
 *
 * Additional remuneration (bonus, arrears, commission and allowances not paid monthly) is taxed on
 * top: the year's tax with it, less the year's tax without it, all in the month it is paid.
 */
class Pcb
{
    /** Category 1: single. Category 2: married, spouse not working. Category 3: married with working spouse, divorced or widowed. */
    public const CATEGORIES = [1, 2, 3];

    private const SPOUSE_RELIEF = 4000;

    public const CHILD_RELIEF = 2000;

    /** DU and SU, the disability reliefs: section E 14(i) e and f of the 2027 specification, unchanged from 2026. */
    private const DISABLED_RELIEF = 7000;

    private const DISABLED_SPOUSE_RELIEF = 6000;

    /** Yearly EPF contributions that qualify for relief (the "total qualifying amount per year"). */
    private const EPF_RELIEF_LIMIT = 4000;

    /**
     * The rules from each year of assessment on; a year without its own entry uses the latest one before it.
     * `table` is Table 1: lower bound of P, M, R (%), B for categories 1 & 3, B for category 2.
     *
     * 2027: LHDN's specification for 2027 (updated 1 January 2027), Table 1, with individual relief RM12,000.
     */
    private const RULES = [
        2026 => [
            'individual_relief' => 9000,
            'table' => [
                [2000001, 2000000, 30, 528400, 528400],
                [600001, 600000, 28, 136400, 136400],
                [400001, 400000, 26, 84400, 84400],
                [100001, 100000, 25, 9400, 9400],
                [70001, 70000, 19, 3700, 3700],
                [50001, 50000, 11, 1500, 1500],
                [35001, 35000, 6, 600, 600],
                [20001, 20000, 3, -250, -650],
                [5001, 5000, 1, -400, -800],
            ],
        ],
        2027 => [
            'individual_relief' => 12000,
            'table' => [
                [1000001, 1000000, 30, 247600, 247600],
                [600001, 600000, 28, 135600, 135600],
                [400001, 400000, 26, 83600, 83600],
                [150001, 150000, 25, 21100, 21100],
                [100001, 100000, 24, 9100, 9100],
                [70001, 70000, 18, 3700, 3700],
                [50001, 50000, 11, 1500, 1500],
                [35001, 35000, 6, 600, 600],
                [20001, 20000, 3, -250, -650],
                [5001, 5000, 1, -400, -800],
            ],
        ],
    ];

    /**
     * MTD for the current month.
     *
     * @param  int  $year  year of assessment, which decides the reliefs and tax table
     * @param  int  $month  1-12
     * @param  int  $grossToDate  Y: gross remuneration paid earlier this year (sen)
     * @param  int  $epfToDate  K: employee EPF paid earlier this year (sen)
     * @param  int  $pcbToDate  X: MTD paid earlier this year (sen)
     * @param  int  $gross  Y1: this month's gross remuneration (sen)
     * @param  int  $epf  K1: this month's employee EPF (sen)
     * @param  int  $children  C: child relief units
     * @param  int  $otherReliefs  ΣLP + LP1: other allowable deductions claimed this year, e.g. on Form TP1 (sen)
     * @param  int  $zakatToDate  Z: zakat paid through salary earlier this year (sen)
     * @param  int  $zakat  zakat paid through salary this month (sen); it comes off this month's MTD
     * @param  int  $additional  Yt: this month's additional remuneration (sen)
     * @param  int  $additionalEpf  Kt: employee EPF on it (sen)
     * @param  bool  $disabled  DU: the employee is a disabled person
     * @param  bool  $spouseDisabled  SU: so is their husband or wife
     */
    public static function monthly(
        int $year, int $month, int $category, int $children, bool $resident,
        int $grossToDate, int $epfToDate, int $pcbToDate, int $gross, int $epf, int $otherReliefs = 0,
        int $zakatToDate = 0, int $zakat = 0, int $additional = 0, int $additionalEpf = 0,
        bool $disabled = false, bool $spouseDisabled = false,
    ): int {
        if (! $resident) {
            return (int) ceil(self::deductible(($gross + $additional) * 0.30 / 100) / 5) * 5;
        }

        $rules = self::rules($year);
        $n = 12 - $month;
        $limit = self::EPF_RELIEF_LIMIT;
        $k = min($epfToDate / 100, $limit);
        $k1 = min($epf / 100, $limit - $k);
        $kt = min($additionalEpf / 100, $limit - $k - $k1);
        $future = fn (float $epfSoFar) => $n > 0 ? min($k1, self::truncate(($limit - $epfSoFar) / $n)) : 0;
        $y1 = $gross / 100;

        $reliefs = $rules['individual_relief']
            + ($category === 2 ? self::SPOUSE_RELIEF : 0)
            + ($disabled ? self::DISABLED_RELIEF : 0)
            + ($spouseDisabled ? self::DISABLED_SPOUSE_RELIEF : 0)
            + self::CHILD_RELIEF * $children
            + $otherReliefs / 100;

        $yearTax = fn (float $k2, float $extra) => self::tax(
            self::truncate(($grossToDate / 100 - $k) + ($y1 - $k1) + self::truncate(($y1 - $k2) * $n) + $extra - $reliefs),
            $category, $rules['table'],
        );

        $paid = ($zakatToDate + $pcbToDate) / 100;
        $normal = ($yearTax($future($k + $k1), 0) - $paid) / ($n + 1);
        $mtd = self::deductible($normal);

        if ($additional > 0) {
            // The year's tax without the additional remuneration: paid so far plus the normal MTD for the months left.
            $without = $paid + $mtd / 100 * ($n + 1);
            $mtd += self::deductible($yearTax($future($k + $k1 + $kt), $additional / 100 - $kt) - $without);
        }

        // Rounded up to 5 sen once, after zakat.
        return max(0, (int) ceil(($mtd - $zakat) / 5) * 5);
    }

    /**
     * @return array{individual_relief: int, table: list<array{int, int, int, int, int}>}
     */
    private static function rules(int $year): array
    {
        $years = array_filter(array_keys(self::RULES), fn (int $from) => $from <= $year);

        return self::RULES[$years === [] ? min(array_keys(self::RULES)) : max($years)];
    }

    /**
     * (P − M) × R + B for the chargeable income's band; nil up to RM5,000.
     *
     * @param  list<array{int, int, int, int, int}>  $table
     */
    private static function tax(float $chargeable, int $category, array $table): float
    {
        foreach ($table as [$from, $m, $rate, $b, $bSpouse]) {
            if ($chargeable >= $from) {
                return self::truncate(($chargeable - $m) * $rate / 100) + ($category === 2 ? $bSpouse : $b);
            }
        }

        return 0;
    }

    /**
     * In sen, without rounding up; nothing is deducted below RM10.
     */
    private static function deductible(float $amount): int
    {
        $sen = (int) floor(round($amount * 100, 6));

        return $sen < 1000 ? 0 : $sen;
    }

    private static function truncate(float $value): float
    {
        return floor(round($value * 100, 6)) / 100;
    }
}
