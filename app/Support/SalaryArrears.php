<?php

namespace App\Support;

use App\Models\EmployeeSalary;
use App\Models\PayrollEntry;
use App\Models\PayrollRun;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a salary change entered after a run was completed leaves owing for that run. Nothing is paid by itself: HR adds
 * it as "Salary arrears" in a later run, and what they add counts against what is owed.
 */
class SalaryArrears
{
    /**
     * The completed runs whose pay no longer matches the salaries on record, per employee. Amounts are in sen;
     * negative means too much was paid. `entered` is the salary arrears added to runs since the change;
     * `check_overtime`: overtime or absence from attendance that could not be worked out again.
     *
     * @return list<array{employee_id: int, name: string, amount: int, entered: int, runs: list<array{title: string, amount: int}>, check_overtime: bool}>
     */
    public static function owed(?int $employeeId = null): array
    {
        $changes = EmployeeSalary::query()->whereNotNull('effective_from')->whereNotNull('pay_changed_at')
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId));
        // Dated salaries entered since a run that covers them was completed.
        $late = fn ($q) => $q->from('employee_salaries as changes')
            ->whereColumn('changes.employee_id', 'payslips.employee_id')
            ->whereNotNull('changes.effective_from')
            ->whereColumn('changes.effective_from', '<=', 'payroll_runs.pay_period_end')
            ->whereColumn('changes.pay_changed_at', '>=', 'payroll_runs.updated_at');

        $payslips = DB::table('payslips')->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
            ->where('payroll_runs.status', 'completed')->where('payroll_runs.payroll_frequency', '!=', 'one_off')
            ->whereIn('payslips.employee_id', $changes->select('employee_id'))
            ->whereExists($late)
            ->orderBy('payroll_runs.pay_period_start')->orderBy('payroll_runs.id')
            ->get(['payslips.employee_id', 'payslips.payroll_run_id', 'payslips.gross_pay']);

        if ($payslips->isEmpty()) {
            return [];
        }

        $employees = $payslips->pluck('employee_id')->unique();
        $runs = PayrollRun::query()->whereKey($payslips->pluck('payroll_run_id')->unique())
            ->with(['entries' => fn ($q) => $q->whereIn('employee_id', $employees)])->get()->keyBy('id');
        $salaries = EmployeeSalary::query()->whereIn('employee_id', $employees)
            ->with(['components', 'employee.shift', 'employee.user:id,name', 'employee.terminations', 'employee.resignations'])->get()->groupBy('employee_id');
        $owed = [];

        foreach ($payslips->groupBy('employee_id') as $id => $paid) {
            /** @var Collection<int, EmployeeSalary> $history */
            $history = $salaries[$id];
            $lines = [];
            $checkOvertime = false;

            foreach ($paid as $payslip) {
                /** @var PayrollRun $run */
                $run = $runs[$payslip->payroll_run_id];
                $salary = $run->inForce($history)->firstOrFail();

                // Someone who left and came back: the old period is outside their new employment.
                if ($salary->employee->date_of_joining?->gt($run->pay_period_end)) {
                    continue;
                }

                $pay = $salary->fixedPay($run);
                $entries = $run->entries->where('employee_id', $id)->sum(fn (PayrollEntry $entry) => PayrollEntry::KINDS[$entry->kind]['sign'] * Money::toCents($entry->amount));
                $attendance = AttendancePay::difference($run, $salary);
                $amount = $pay['basic'] + $pay['sums']['earning'] + $entries + (int) $attendance - Money::toCents($payslip->gross_pay);

                if ($amount !== 0) {
                    $lines[] = ['title' => $run->title, 'amount' => $amount];
                    $checkOvertime = $checkOvertime || $attendance === null;
                }
            }

            $first = $history->filter(fn (EmployeeSalary $salary) => $salary->effective_from && $salary->pay_changed_at?->gte($runs->only($paid->pluck('payroll_run_id')->all())->min('updated_at')))->min('created_at');
            $amount = array_sum(array_column($lines, 'amount'));
            $entered = Money::toCents(PayrollEntry::query()->where('employee_id', $id)->where('kind', 'arrears')->where('created_at', '>=', $first)
                ->whereHas('payrollRun', fn ($q) => $q->where('status', '!=', 'cancelled'))->sum('amount'));

            if ($amount < 0 || $amount > $entered) {
                $owed[] = ['employee_id' => (int) $id, 'name' => $salaries[$id][0]->employee->user->name, 'amount' => $amount, 'entered' => $entered, 'runs' => $lines, 'check_overtime' => $checkOvertime];
            }
        }

        return $owed;
    }

    /**
     * @param  array{amount: int, entered: int, runs: list<array{title: string, amount: int}>, check_overtime: bool, ...}  $owed
     */
    public static function message(array $owed): string
    {
        $money = fn (int $amount) => number_format(abs($amount) / 100, 2);
        $runs = implode(', ', array_map(fn (array $run) => $run['title'].' '.($run['amount'] < 0 ? '-' : '').'RM'.$money($run['amount']), $owed['runs']));

        return implode(' ', array_filter([
            $owed['amount'] < 0
                ? __('A salary change came after these runs were completed, so RM:amount too much was paid: :runs.', ['amount' => $money($owed['amount']), 'runs' => $runs])
                : __('A salary change came after these runs were completed, so RM:amount of arrears is owed: :runs. Add it as Salary arrears in a draft run or a one-off run.', ['amount' => $money($owed['amount'] - $owed['entered']), 'runs' => $runs]),
            $owed['amount'] > 0 && $owed['entered'] > 0 ? __('RM:amount of arrears already added is taken off.', ['amount' => $money($owed['entered'])]) : null,
            $owed['check_overtime'] ? __('Overtime or absence from attendance is not included: check it.') : null,
        ]));
    }
}
