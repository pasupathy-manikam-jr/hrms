<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Works out a month's payroll without keeping it: each person's take-home beside their last completed payslip, and
 * what to correct first. Everything happens in a transaction that is always rolled back.
 */
class PayrollCheck extends Command
{
    protected $signature = 'payroll:check {month? : The month to work out, e.g. 2027-01 (default: this month)}';

    protected $description = 'Preview a month\'s payroll against the last completed payslips, without saving anything';

    /** Below this a full month's basic salary is under the minimum wage, or is a daily or weekly wage. */
    private const LOW_BASIC = 170000;

    public function handle(): int
    {
        $month = $this->argument('month') ?? now()->format('Y-m');

        if (! preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $month)) {
            $this->error('Give the month as YYYY-MM, e.g. 2027-01.');

            return self::INVALID;
        }

        $start = CarbonImmutable::parse($month.'-01');
        $run = new PayrollRun([
            'title' => 'Payroll check', 'payroll_frequency' => 'monthly', 'pay_period_start' => $start->toDateString(),
            'pay_period_end' => $start->endOfMonth()->toDateString(), 'pay_date' => $start->endOfMonth()->toDateString(), 'status' => 'draft',
        ]);

        DB::beginTransaction();

        try {
            $run->save();

            if ($other = $run->overlappingRun()) {
                $this->error("There is already a payroll run for this month: {$other->title}. Open it to see the figures.");

                return self::FAILURE;
            }

            $run->process();
            $this->report($run, $start);
        } finally {
            DB::rollBack();
        }

        $this->newLine();
        $this->info('Nothing was saved.');

        return self::SUCCESS;
    }

    private function report(PayrollRun $run, CarbonImmutable $start): void
    {
        $payslips = $run->payslips()->with('employee.user:id,name')->orderBy('employee_id')->get();
        $last = Payslip::query()
            ->whereHas('payrollRun', fn ($q) => $q->where('status', 'completed')->where('payroll_frequency', 'monthly')->whereDate('pay_period_start', '<', $start->toDateString()))
            ->with('payrollRun')->get()
            ->sortBy(fn (Payslip $payslip) => $payslip->payrollRun->pay_period_start->toDateString())
            ->keyBy('employee_id');

        $this->table(['Employee', 'Last payslip', 'Take-home then', 'Take-home now', 'Difference', 'PCB now'], $payslips->map(function (Payslip $payslip) use ($last) {
            $before = $last->get($payslip->employee_id);

            return [
                $payslip->employee->user->name,
                $before?->payrollRun->pay_period_start->format('m/Y') ?? '-',
                $before->net_pay ?? '-',
                $payslip->net_pay,
                $before ? Money::format(Money::toCents($payslip->net_pay) - Money::toCents($before->net_pay)) : '-',
                Money::format($payslip->statutory['pcb'] ?? 0),
            ];
        })->all());

        $this->line($payslips->count().' payslips, take-home '.Money::format($payslips->sum(fn (Payslip $payslip) => Money::toCents($payslip->net_pay))).' in total.');

        // Reason => the people it applies to.
        $problems = [];

        foreach ($run->notices() as $notice) {
            $problems[$notice['reason']][] = $notice['name'];
        }

        foreach ($payslips as $payslip) {
            $name = $payslip->employee->user->name;
            $missing = $this->missing($payslip->employee);

            if ($missing !== []) {
                $problems['No '.implode(', ', $missing).' recorded, so EPF, SOCSO, tax or the days paid may be wrong.'][] = $name;
            }
            if (Money::toCents($payslip->net_pay) < 0) {
                $problems['Deductions are more than the pay.'][] = $name;
            }
        }

        EmployeeSalary::query()->where('is_active', true)->whereIn('employee_id', $payslips->pluck('employee_id'))->with('employee.user:id,name')->get()
            ->filter(fn (EmployeeSalary $salary) => Money::toCents($salary->basic_salary) < self::LOW_BASIC)
            ->each(function (EmployeeSalary $salary) use (&$problems) {
                $problems['Basic salary looks too low for a month: enter the monthly amount, not a daily or weekly wage.'][] = "{$salary->employee->user->name} ({$salary->basic_salary})";
            });

        $weekly = PayrollRun::query()->whereIn('payroll_frequency', ['weekly', 'biweekly'])->whereDate('pay_period_start', '>=', $start->subMonths(6)->toDateString())->count();

        if ($weekly > 0) {
            $problems['Weekly and two-weekly runs now split a monthly salary across the weeks, so every salary must be the monthly amount.'][] = "{$weekly} such runs in the last six months";
        }

        $this->newLine();
        $this->line($problems === [] ? 'Nothing to correct.' : 'To correct or check first:');

        foreach ($problems as $reason => $people) {
            $this->line(" - {$reason} ".implode(', ', $people));
        }
    }

    /**
     * @return list<string>
     */
    private function missing(Employee $employee): array
    {
        return array_keys(array_filter([
            'date of birth' => $employee->date_of_birth === null,
            'marital status' => $employee->marital_status === null,
            'joining date' => $employee->date_of_joining === null,
        ]));
    }
}
