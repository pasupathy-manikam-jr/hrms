<?php

namespace Tests\Unit;

use App\Support\Statutory\Epf;
use App\Support\Statutory\Pcb;
use App\Support\Statutory\Socso;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checked against the published figures: LHDN's worked examples in the 2026 MTD specification (Exhibit 5),
 * the EPF Third Schedule and PERKESO's Act 4 / Act 800 contribution tables. Amounts are in sen.
 */
class StatutoryContributionsTest extends TestCase
{
    /**
     * LHDN Exhibit 5: married, wife working (category 3), 3 children, RM5,500 a month with RM605 EPF.
     */
    public function test_pcb_matches_lhdn_worked_examples()
    {
        // January: nothing paid before.
        $this->assertSame(11000, Pcb::monthly(2026, 1, 3, 3, true, 0, 0, 0, 550000, 60500));
        // February: January's RM110 already deducted.
        $this->assertSame(11000, Pcb::monthly(2026, 2, 3, 3, true, 550000, 60500, 11000, 550000, 60500));
        // March: RM300 of TP1 deductions claimed.
        $this->assertSame(10820, Pcb::monthly(2026, 3, 3, 3, true, 1100000, 121000, 22000, 550000, 60500, 30000));
        // April normal remuneration (before the bonus): RM600 of TP1 deductions so far.
        $this->assertSame(10620, Pcb::monthly(2026, 4, 3, 3, true, 1650000, 181500, 32820, 550000, 60500, 60000));
    }

    public function test_pcb_rules_for_non_residents_low_pay_and_categories()
    {
        // Non-resident: flat 30% (LHDN's example: RM3,000 → RM900).
        $this->assertSame(90000, Pcb::monthly(2026, 5, 1, 0, false, 0, 0, 0, 300000, 0));
        // Below RM10 a month nothing is deducted.
        $this->assertSame(0, Pcb::monthly(2026, 1, 1, 0, true, 0, 0, 0, 250000, 27500));
        // A non-working spouse (category 2) lowers the deduction against category 3; child relief counts
        // whenever it is entered (LHDN's category 3 names a single person with an adopted child).
        $married = Pcb::monthly(2026, 1, 2, 0, true, 0, 0, 0, 800000, 88000);
        $single = Pcb::monthly(2026, 1, 1, 0, true, 0, 0, 0, 800000, 88000);
        $this->assertLessThan($single, $married);
        $this->assertSame(Pcb::monthly(2026, 1, 3, 2, true, 0, 0, 0, 800000, 88000), Pcb::monthly(2026, 1, 1, 2, true, 0, 0, 0, 800000, 88000));
        $this->assertSame(0, $married % 5, 'rounded to 5 sen');
    }

    /**
     * Single resident, January, 11% EPF: the tables change with the year of the wages.
     */
    public function test_pcb_uses_the_table_of_the_wage_year()
    {
        $january = fn (int $year, int $wages) => Pcb::monthly($year, 1, 1, 0, true, 0, 0, 0, $wages, intdiv($wages * 11, 100));

        foreach ([
            // wages (sen) => [2026, 2027]
            300000 => [0, 0],
            500000 => [11000, 9500],
            800000 => [51420, 45835],
            1000000 => [92920, 83835],
            1500000 => [217920, 205000],
        ] as $wages => [$in2026, $in2027]) {
            $this->assertSame($in2026, $january(2026, $wages), "2026, {$wages}");
            $this->assertSame($in2027, $january(2027, $wages), "2027, {$wages}");
        }

        // Years without their own table: the latest one before them, else the earliest.
        $this->assertSame(45835, $january(2028, 800000));
        $this->assertSame(51420, $january(2025, 800000));
    }

    /**
     * Each band must start where the one below it ends, otherwise a figure in the table is mistyped.
     */
    /**
     * LHDN's MTD specification 2026, Exhibit 5 continued: RM5,500 a month, wife working, 3 children, with a bonus of
     * RM8,250 in April: RM106.20 on the salary and RM727.50 on the bonus. The example also claims RM600 of other
     * reliefs (TP1), taken off the earlier pay here because payroll has no TP1 input.
     */
    public function test_pcb_on_a_bonus_follows_lhdn_example(): void
    {
        $april = fn (int $bonus, int $epf) => Pcb::monthly(2026, 4, 3, 3, true, 1650000 - 60000, 181500, 32820, 550000, 60500, additional: $bonus, additionalEpf: $epf);

        $this->assertSame(10620, $april(0, 0));
        $this->assertSame(10620 + 72750, $april(825000, 90800));
        // Non-residents pay 30% of everything.
        $this->assertSame(300000, Pcb::monthly(2026, 4, 1, 0, false, 0, 0, 0, 500000, 0, additional: 500000));
    }

    public function test_epf_on_a_bonus_and_by_age(): void
    {
        // RM4,000 with a RM4,000 bonus: the employer stays at 13%.
        $this->assertSame(['employee' => 88000, 'employer' => 104000], Epf::contribution(800000, Epf::CITIZEN, 30, 400000));
        $this->assertSame(96000, Epf::contribution(800000, Epf::CITIZEN, 30)['employer']);
        $this->assertSame(['employee' => 0, 'employer' => 0], Epf::contribution(300000, Epf::CITIZEN, 75));
    }

    public function test_pcb_tables_are_continuous_between_bands()
    {
        $rules = (new \ReflectionClassConstant(Pcb::class, 'RULES'))->getValue();

        foreach ($rules as $year => ['table' => $table]) {
            foreach (array_slice($table, 0, -1) as $i => [$from, $m, , $b, $bSpouse]) {
                [, $lowerM, $lowerRate, $lowerB, $lowerBSpouse] = $table[$i + 1];
                // The RM400 rebate (RM800 with a non-working spouse) ends at RM35,000.
                [$rebate, $rebateSpouse] = $m === 35000 ? [400, 800] : [0, 0];

                $this->assertSame($m + 1, $from);
                $this->assertEquals($b, ($m - $lowerM) * $lowerRate / 100 + $lowerB + $rebate, "{$year}, RM{$m}");
                $this->assertEquals($bSpouse, ($m - $lowerM) * $lowerRate / 100 + $lowerBSpouse + $rebateSpouse, "{$year}, RM{$m}, category 2");
            }
        }
    }

    /**
     * @return array<string, array{int, string, int, int, int}>
     */
    public static function epfCases(): array
    {
        return [
            'below RM10' => [1000, Epf::CITIZEN, 30, 0, 0],
            'RM10.01-20 band' => [1500, Epf::CITIZEN, 30, 300, 300],
            'RM1,500 exactly' => [150000, Epf::CITIZEN, 30, 16500, 19500],
            'RM1,500.01-1,520 band' => [151000, Epf::CITIZEN, 30, 16800, 19800],
            'RM5,000.01-5,100 band (12%)' => [505000, Epf::CITIZEN, 30, 56100, 61200],
            'above RM20,000 on actual wages' => [2500050, Epf::CITIZEN, 30, 275100, 300100],
            'citizen aged 60+' => [300000, Epf::CITIZEN, 61, 0, 12000],
            'permanent resident aged 60+' => [300000, Epf::PERMANENT_RESIDENT, 61, 16500, 19500],
            'foreign worker 2% rounded up' => [175100, Epf::FOREIGNER, 30, 3600, 3600],
        ];
    }

    #[DataProvider('epfCases')]
    public function test_epf_follows_the_third_schedule(int $wages, string $citizenship, int $age, int $employee, int $employer)
    {
        $this->assertSame(['employee' => $employee, 'employer' => $employer], Epf::contribution($wages, $citizenship, $age));
    }

    public function test_socso_and_eis_follow_perkeso_tables()
    {
        $july = CarbonImmutable::parse('2026-07-01');

        // Lowest band (wages up to RM30) and the RM6,000 ceiling, First Category.
        $this->assertSame(['category' => 1, 'employer' => 40, 'employee' => 10, 'skbbk' => 20], Socso::contribution(2500, false, true, $july));
        $this->assertSame(['category' => 1, 'employer' => 10415, 'employee' => 2975, 'skbbk' => 4465], Socso::contribution(950000, false, true, $july));
        // RM5,500.01-5,600 band, Second Category.
        $this->assertSame(['category' => 2, 'employer' => 6940, 'employee' => 0, 'skbbk' => 4165], Socso::contribution(555000, true, true, $july));
        // No SKBBK before June 2026 wages, or for an employee who opted out.
        $this->assertSame(0, Socso::contribution(300000, false, true, CarbonImmutable::parse('2026-05-01'))['skbbk']);
        $this->assertSame(0, Socso::contribution(300000, false, false, $july)['skbbk']);

        $this->assertSame(5, Socso::eis(2500));
        $this->assertSame(90, Socso::eis(45000));
        $this->assertSame(110, Socso::eis(55000));
        $this->assertSame(970, Socso::eis(485000));
        $this->assertSame(1190, Socso::eis(1200000));
    }

    /**
     * Single, January 2026. The two parts are rounded together (10.66 + 15.08 → 25.75, not 10.70 + 15.10), and a
     * monthly tax under RM10 that is not deducted does not count as paid when the bonus is taxed.
     */
    public function test_pcb_on_a_bonus_is_rounded_once_and_ignores_tax_not_deducted(): void
    {
        $january = function (int $salary, int $bonus): int {
            $epf = Epf::contribution($salary, Epf::CITIZEN, 30)['employee'];

            return Pcb::monthly(2026, 1, 1, 0, true, 0, 0, 0, $salary, $epf, additional: $bonus, additionalEpf: Epf::contribution($salary + $bonus, Epf::CITIZEN, 30)['employee'] - $epf);
        };

        $this->assertSame(2575, $january(380000, 50000));
        $this->assertSame(8600, $january(360000, 100000));
    }

    public function test_employer_epf_in_a_bonus_month_uses_the_actual_wages(): void
    {
        // RM4,500 with a RM950 bonus: 13% of RM5,450 is RM708.50.
        $this->assertSame(['employee' => 60500, 'employer' => 70900], Epf::contribution(545000, Epf::CITIZEN, 30, 450000));
    }

    /**
     * The worked example in LHDN's "Specification for MTD Calculations Using Computerized Calculation for 2027"
     * (updated 1 January 2027), Exhibit 5: wife working, 3 children, RM5,500 a month, RM300 of TP1 deductions in
     * March and again in April, and an RM8,250 bonus in April.
     */
    public function test_pcb_matches_lhdns_2027_worked_example(): void
    {
        $this->assertSame(9500, Pcb::monthly(2027, 1, 3, 3, true, 0, 0, 0, 550000, 60500));
        $this->assertSame(9500, Pcb::monthly(2027, 2, 3, 3, true, 550000, 60500, 9500, 550000, 60500));
        $this->assertSame(9320, Pcb::monthly(2027, 3, 3, 3, true, 1100000, 121000, 19000, 550000, 60500, 30000));
        $this->assertSame(9120, Pcb::monthly(2027, 4, 3, 3, true, 1650000, 181500, 28320, 550000, 60500, 60000));
        $this->assertSame(66870, Pcb::monthly(2027, 4, 3, 3, true, 1650000, 181500, 28320, 550000, 60500, 60000, additional: 825000, additionalEpf: 90800));
    }
}
