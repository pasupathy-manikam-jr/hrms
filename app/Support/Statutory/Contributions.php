<?php

namespace App\Support\Statutory;

use App\Models\Employee;
use App\Models\EmployeeBenefit;
use App\Models\EmployeeTaxClaim;
use App\Models\EmployeeTaxOpening;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * One employee's statutory deductions and employer contributions for a month: EPF, SOCSO (with Lindung 24 Jam),
 * EIS and PCB, plus zakat through salary (which reduces PCB) and any LHDN CP38 instruction. PCB uses what earlier
 * payslips this year already paid, the reliefs claimed so far (TaxReliefs) and the month's benefits in kind.
 * Amounts are in sen.
 */
class Contributions
{
    /** What a payslip was contributed and taxed on; summed over a month's runs when it has more than one. */
    private const BASES = ['normal', 'additional', 'epf_wages', 'epf_additional', 'epf_bonus', 'socso_wages'];

    /** What has already been taken in the month's earlier runs. */
    private const TAKEN = ['epf_employee', 'epf_employer', 'socso_employee', 'socso_employer', 'skbbk', 'eis_employee', 'eis_employer', 'pcb', 'zakat', 'cp38', 'bik', 'vola', 'benefits'];

    /**
     * The amounts for one payslip. Contributions are monthly: a second run in the same month (weekly pay, a one-off
     * bonus run) is worked out on the month so far, less what the month's earlier runs already took.
     *
     * In $wages, all in sen: `normal` and `additional` are this payslip's taxable remuneration by LHDN's two kinds;
     * `epf_wages` and `socso_wages` are what EPF and SOCSO / EIS apply to; `epf_additional` and `epf_bonus` are the
     * parts of epf_wages that are additional remuneration and a bonus. $available is the pay left for deductions:
     * zakat and CP38 are taken only as far as it goes, the rest in the month's later runs (`short` is what is left).
     *
     * Kept for Form EA and audit, not on the payslip: `bik` and `vola` are what benefits in kind and living
     * accommodation were worth, `benefits` what PCB taxed of them; `reliefs` (LP1) and `reliefs_to_date` (ΣLP + LP1).
     *
     * @param  array{normal: int, additional: int, epf_wages: int, epf_additional: int, epf_bonus: int, socso_wages: int}  $wages
     * @return array{wages: int, normal: int, additional: int, epf_wages: int, epf_additional: int, epf_bonus: int, socso_wages: int, epf_employee: int, epf_employer: int, socso_employee: int, socso_employer: int, skbbk: int, eis_employee: int, eis_employer: int, pcb: int, socso_category: int, pcb_category: int, zakat: int, cp38: int, short: int, bik: int, vola: int, benefits: int, reliefs: int, reliefs_to_date: int}
     */
    public static function for(Employee $employee, array $wages, CarbonInterface $month, ?PayrollRun $run = null, int $available = PHP_INT_MAX): array
    {
        $month = $month->copy()->startOfMonth();
        $citizenship = self::citizenship($employee);
        $foreigner = $citizenship === Epf::FOREIGNER;
        $age = $employee->date_of_birth ? (int) $employee->date_of_birth->diffInYears($month) : 0;

        ['year' => $earlier, 'month' => $before] = self::earlier($employee, $month, $run);
        $total = array_map(fn (string $base) => $wages[$base] + $before[$base], array_combine(self::BASES, self::BASES));

        $epf = Epf::contribution($total['epf_wages'], $citizenship, $age, $total['epf_wages'] - $total['epf_bonus']);
        $epfOnNormal = Epf::contribution($total['epf_wages'] - $total['epf_additional'], $citizenship, $age)['employee'];
        // Foreign workers cannot opt out of Lindung 24 Jam.
        $socso = Socso::contribution($total['socso_wages'], $age >= 60, $foreigner || ! $employee->lindung24_opt_out, $month);
        // EIS covers Malaysian citizens and permanent residents from 18 to 59; an unknown age counts as covered.
        $eis = ! $foreigner && $age < 60 && ($age >= 18 || ! $employee->date_of_birth) ? Socso::eis($total['socso_wages']) : 0;

        $category = self::taxCategory($employee);
        $left = fn (int $amount, string $key) => max(0, $amount - $before[$key]);
        $available -= $left($epf['employee'], 'epf_employee') + $left($socso['employee'], 'socso_employee')
            + $left($socso['skbbk'], 'skbbk') + $left($eis, 'eis_employee');

        // Benefits in kind are part of the month's normal pay for PCB only (Y1).
        $benefits = $employee->benefits->where('year', $month->year);
        $worth = fn (string $kind) => (int) $benefits->where('kind', $kind)->sum(fn (EmployeeBenefit $benefit) => $benefit->in($month->month)['worth']);
        $taxedBenefits = $left((int) $benefits->sum(fn (EmployeeBenefit $benefit) => $benefit->in($month->month)['taxed']), 'benefits');

        // Claims up to this month; those from a previous employer (Form TP3) have no month and always count.
        $claims = $employee->taxClaims->filter(fn (EmployeeTaxClaim $claim) => $claim->year === $month->year && (int) $claim->month <= $month->month);
        $claimsBefore = $claims->filter(fn (EmployeeTaxClaim $claim) => $claim->month !== $month->month);
        $reliefs = fn ($claims) => $employee->tax_resident ? TaxReliefs::total($claims, $category === 2, $earlier['epf'] + $epf['employee']) : 0;
        $ownZakat = fn ($claims) => (int) $claims->where('item', TaxReliefs::ZAKAT)->sum(fn (EmployeeTaxClaim $claim) => Money::toCents($claim->amount));

        // Zakat and CP38 are monthly amounts.
        $zakatDue = $left(Money::toCents($employee->zakat_monthly), 'zakat');
        $zakat = max(0, min($zakatDue, $available));
        $pcb = $left(Pcb::monthly(
            $month->year, $month->month, $category, (int) $employee->tax_children, (bool) $employee->tax_resident,
            $earlier['wages'], $earlier['epf'], $earlier['pcb'], $total['normal'] + $before['benefits'] + $taxedBenefits, $epfOnNormal,
            otherReliefs: $reliefs($claims),
            zakatToDate: $earlier['zakat'] + $ownZakat($claimsBefore),
            zakat: $before['zakat'] + $zakat + $ownZakat($claims) - $ownZakat($claimsBefore),
            additional: $total['additional'], additionalEpf: $epf['employee'] - $epfOnNormal,
            disabled: (bool) $employee->disabled,
            // A further deduction, on top of the spouse relief (section E 14(i)f), so only with it.
            spouseDisabled: $category === 2 && $employee->spouse_disabled,
        ), 'pcb');
        $cp38Due = $left($employee->cp38_until && $employee->cp38_until->gte($month) ? Money::toCents($employee->cp38_monthly) : 0, 'cp38');
        $cp38 = max(0, min($cp38Due, $available - $zakat - $pcb));

        return [
            'wages' => $wages['normal'] + $wages['additional'],
            ...$wages,
            'epf_employee' => $left($epf['employee'], 'epf_employee'),
            // Can be negative: later pay that takes the month over RM5,000 lowers the employer's rate for all of it.
            'epf_employer' => $epf['employer'] - $before['epf_employer'],
            'socso_employee' => $left($socso['employee'], 'socso_employee'),
            'socso_employer' => $left($socso['employer'], 'socso_employer'),
            'skbbk' => $left($socso['skbbk'], 'skbbk'),
            'eis_employee' => $left($eis, 'eis_employee'),
            'eis_employer' => $left($eis, 'eis_employer'),
            'pcb' => $pcb,
            'socso_category' => $socso['category'],
            'pcb_category' => $category,
            'zakat' => $zakat,
            'cp38' => $cp38,
            'short' => $zakatDue - $zakat + $cp38Due - $cp38,
            'bik' => $left($worth('bik'), 'bik'),
            'vola' => $left($worth('vola'), 'vola'),
            'benefits' => $taxedBenefits,
            'reliefs' => $reliefs($claims) - $reliefs($claimsBefore),
            'reliefs_to_date' => $reliefs($claims),
        ];
    }

    /**
     * The employee's lines on the payslip, in the order they appear.
     *
     * @param  array{epf_employee: int, socso_employee: int, skbbk: int, eis_employee: int, pcb: int, zakat?: int, cp38?: int}  $statutory
     * @return array<string, int>
     */
    public static function deductionLines(array $statutory): array
    {
        return array_filter([
            'EPF (KWSP)' => $statutory['epf_employee'],
            'SOCSO (PERKESO)' => $statutory['socso_employee'],
            'SOCSO Lindung 24 Jam' => $statutory['skbbk'],
            'EIS (SIP)' => $statutory['eis_employee'],
            'PCB (Monthly Tax Deduction)' => $statutory['pcb'],
            'CP38 (LHDN Instruction)' => $statutory['cp38'] ?? 0,
            'Zakat' => $statutory['zakat'] ?? 0,
        ]);
    }

    /**
     * Stored citizenship, else assumed from the ID: MyKad holders are citizens, passport holders foreigners.
     */
    public static function citizenship(Employee $employee): string
    {
        return $employee->citizenship ?? ($employee->id_type === 'passport' ? Epf::FOREIGNER : Epf::CITIZEN);
    }

    /**
     * LHDN category: 1 single, 2 married with a non-working spouse, 3 married with a working spouse, divorced or widowed, or
     * single and claiming child relief (LHDN names a single person with an adopted child).
     */
    public static function taxCategory(Employee $employee): int
    {
        return match ($employee->marital_status) {
            'married' => $employee->spouse_working ? 3 : 2,
            'divorced', 'widowed' => 3,
            default => $employee->tax_children > 0 ? 3 : 1,
        };
    }

    /**
     * `year`: pay (with taxed benefits), employee EPF, PCB and zakat of the earlier months of the year, with any opening balance.
     * `month`: the bases and deductions of this month's other runs that are completed or come before this one.
     *
     * @return array{year: array{wages: int, epf: int, pcb: int, zakat: int}, month: array<string, int>}
     */
    private static function earlier(Employee $employee, CarbonInterface $month, ?PayrollRun $run): array
    {
        $openings = $employee->taxOpenings->where('year', $month->year);
        $year = [
            'wages' => (int) $openings->sum(fn (EmployeeTaxOpening $opening) => Money::toCents($opening->gross)),
            'epf' => (int) $openings->sum(fn (EmployeeTaxOpening $opening) => Money::toCents($opening->epf)),
            'pcb' => (int) $openings->sum(fn (EmployeeTaxOpening $opening) => Money::toCents($opening->pcb)),
            'zakat' => (int) $openings->sum(fn (EmployeeTaxOpening $opening) => Money::toCents($opening->zakat)),
        ];
        $thisMonth = ['payslips' => 0, ...array_fill_keys([...self::BASES, ...self::TAKEN], 0)];

        $payslips = Payslip::query()
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
            ->where('payslips.employee_id', $employee->id)
            ->where('payroll_runs.status', '!=', 'cancelled')
            ->whereDate('payroll_runs.pay_period_start', '>=', $month->copy()->startOfYear()->toDateString())
            ->whereDate('payroll_runs.pay_period_start', '<=', $month->copy()->endOfMonth()->toDateString())
            ->get(['payslips.gross_pay', 'payslips.statutory', 'payroll_runs.id as run_id', 'payroll_runs.status as run_status', 'payroll_runs.pay_period_start as run_start']);

        foreach ($payslips as $payslip) {
            $statutory = $payslip->statutory ?? [];
            $start = substr((string) $payslip->getAttribute('run_start'), 0, 10);
            $wages = $statutory['wages'] ?? Money::toCents($payslip->gross_pay);

            if ($start < $month->toDateString()) {
                $year['wages'] += $wages + ($statutory['benefits'] ?? 0);
                $year['epf'] += $statutory['epf_employee'] ?? 0;
                $year['pcb'] += $statutory['pcb'] ?? 0;
                $year['zakat'] += $statutory['zakat'] ?? 0;
            } elseif ($run && (int) $payslip->getAttribute('run_id') !== $run->id && ($payslip->getAttribute('run_status') === 'completed'
                || [$start, (int) $payslip->getAttribute('run_id')] < [$run->pay_period_start->toDateString(), $run->id])) {
                $thisMonth['payslips']++;
                // Payslips from before the bases were kept separately contributed on all their taxable pay.
                $statutory += ['normal' => $wages, 'epf_wages' => $wages, 'socso_wages' => $wages];

                foreach ([...self::BASES, ...self::TAKEN] as $key) {
                    $thisMonth[$key] += $statutory[$key] ?? 0;
                }
            }
        }

        return ['year' => $year, 'month' => $thisMonth];
    }
}
