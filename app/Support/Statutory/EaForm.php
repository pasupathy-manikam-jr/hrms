<?php

namespace App\Support\Statutory;

use App\Models\Employee;
use App\Models\EmployeeTaxClaim;
use App\Models\EmployeeTaxOpening;
use App\Models\PayrollEntry;
use App\Models\Payslip;
use App\Support\Money;

/**
 * The figures for an employee's Form EA (C.P.8A, statement of remuneration from employment) for one year, from the
 * payslips of completed payroll runs paid that year (income is taxed in the year it is received, s25(1) ITA 1967).
 * Amounts are in sen.
 *
 * B1(a) is the basic salary with overtime, arrears, leave pay and absence; B1(b) is bonus and commission; B1(c) the
 * rest. Months paid before payroll moved here (an opening balance of this employer) count in B1(a).
 *
 * B3 and B4 are benefits in kind and living accommodation, which are in no pay figure; D4 is the reliefs claimed on
 * Form TP1 with this employer. LHDN wants zakat claimed on Form TP1 kept off Form EA (MTD specification 2027, E.15b).
 *
 * ponytail: B2, B5 and B6 are always zero; add each with the payroll input that would carry it.
 */
class EaForm
{
    /**
     * @return array{payslips: int, salary: int, bonus: int, allowances: int, gross: int, bik: int, vola: int, tp1: int, tp1_zakat: int, pcb: int, cp38: int, zakat: int, epf: int, socso: int, exempt: int}|null null when no payslip was paid that year
     */
    public static function figures(Employee $employee, int $year): ?array
    {
        $payslips = Payslip::query()
            ->where('employee_id', $employee->id)
            ->whereHas('payrollRun', fn ($run) => $run->where('status', 'completed')->whereYear('pay_date', $year))
            ->get(['payroll_run_id', 'basic_salary', 'gross_pay', 'statutory']);
        $openings = $employee->taxOpenings()->where('year', $year)->where('previous_employer', false)->get();

        if ($payslips->isEmpty() && $openings->isEmpty()) {
            return null;
        }

        $sum = fn (callable $amount) => (int) $payslips->sum($amount);
        $opening = fn (string $column) => (int) $openings->sum(fn (EmployeeTaxOpening $opening) => Money::toCents($opening->getAttribute($column)));
        $entries = PayrollEntry::query()->where('employee_id', $employee->id)->whereIn('payroll_run_id', $payslips->pluck('payroll_run_id'))->get()->groupBy('kind');
        $paid = fn (string ...$kinds) => (int) collect($kinds)->sum(fn ($kind) => ($entries[$kind] ?? collect())
            ->sum(fn (PayrollEntry $entry) => Money::toCents($entry->amount) * PayrollEntry::KINDS[$kind]['sign']));

        $salary = $sum(fn (Payslip $payslip) => Money::toCents($payslip->basic_salary) - ($payslip->statutory['unpaid_basic'] ?? 0))
            + $paid('overtime', 'arrears', 'leave_pay', 'absence') + $opening('gross');
        $bonus = $paid('bonus', 'commission', 'commission_monthly');
        $gross = $sum(fn (Payslip $payslip) => Money::toCents($payslip->gross_pay)) + $opening('gross') - $paid('reimbursement');
        // Taxable remuneration; payslips from before statutory calculation count in full.
        $taxable = $sum(fn (Payslip $payslip) => $payslip->statutory['wages'] ?? Money::toCents($payslip->gross_pay)) + $opening('gross');
        $statutory = fn (string ...$keys) => $sum(fn (Payslip $payslip) => array_sum(array_map(fn ($key) => $payslip->statutory[$key] ?? 0, $keys)));

        // Not those claimed with a previous employer (Form TP3).
        $claims = $employee->taxClaims()->where('year', $year)->whereNotNull('month')->get();
        $epf = $statutory('epf_employee') + $opening('epf');

        return [
            'payslips' => $payslips->count(),
            'salary' => $salary,
            'bonus' => $bonus,
            'allowances' => $taxable - $salary - $bonus,
            'gross' => $taxable,
            'bik' => $statutory('bik'),
            'vola' => $statutory('vola'),
            'tp1' => $employee->tax_resident ? TaxReliefs::total($claims, Contributions::taxCategory($employee) === 2, $epf) : 0,
            'tp1_zakat' => (int) $claims->where('item', TaxReliefs::ZAKAT)->sum(fn (EmployeeTaxClaim $claim) => Money::toCents($claim->amount)),
            'pcb' => $statutory('pcb') + $opening('pcb'),
            'cp38' => $statutory('cp38'),
            'zakat' => $statutory('zakat') + $opening('zakat'),
            'epf' => $epf,
            // SOCSO relief covers SOCSO (with Lindung 24 Jam) and EIS contributions.
            'socso' => $statutory('socso_employee', 'skbbk', 'eis_employee'),
            'exempt' => $gross - $taxable,
        ];
    }
}
