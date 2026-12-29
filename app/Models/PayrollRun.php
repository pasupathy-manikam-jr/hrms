<?php

namespace App\Models;

use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Database\Factories\PayrollRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * @property int $id
 * @property string $title
 * @property string $payroll_frequency
 * @property Carbon $pay_period_start
 * @property Carbon $pay_period_end
 * @property Carbon $pay_date
 * @property string $total_gross_pay
 * @property string $total_deductions
 * @property string $total_net_pay
 * @property int $employee_count
 * @property string $status
 */
#[Fillable(['title', 'payroll_frequency', 'pay_period_start', 'pay_period_end', 'pay_date', 'notes'])]
class PayrollRun extends Model
{
    /** @use HasFactory<PayrollRunFactory> */
    use HasFactory;

    /** @var Collection<int, LeaveApplication>|null */
    private ?Collection $unpaidLeave = null;

    public const STATUSES = ['draft', 'processing', 'completed', 'cancelled'];

    /** A one-off run pays only its entries (a bonus, a final settlement), no basic salary. */
    public const FREQUENCIES = ['weekly', 'biweekly', 'monthly', 'one_off'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pay_period_start' => 'date:Y-m-d',
            'pay_period_end' => 'date:Y-m-d',
            'pay_date' => 'date:Y-m-d',
            'total_gross_pay' => 'decimal:2',
            'total_deductions' => 'decimal:2',
            'total_net_pay' => 'decimal:2',
            'employee_count' => 'integer',
        ];
    }

    /**
     * Completed (and cancelled) runs can no longer be processed, edited or deleted.
     */
    public function isLocked(): bool
    {
        return in_array($this->status, ['completed', 'cancelled'], true);
    }

    /**
     * (Re)generate one payslip per employee with an active salary who worked in the period: on probation too, and
     * leavers up to their last day. Idempotent: the run's previous payslips are replaced, never duplicated.
     */
    public function process(): void
    {
        throw_if($this->isLocked(), LogicException::class, 'A locked payroll run cannot be processed.');

        DB::transaction(function () {
            $this->payslips()->delete();
            $this->load('entries');

            $salaries = $this->salaries();
            $totals = ['gross_pay' => 0, 'total_deductions' => 0, 'net_pay' => 0];

            foreach ($salaries as $salary) {
                $pay = $salary->calculate($this->pay_period_start, $this);

                $this->payslips()->create([
                    ...$pay,
                    'employee_id' => $salary->employee_id,
                    'payslip_number' => sprintf('PS-%s-%05d-%04d', $this->pay_period_start->format('Ym'), $this->id, $salary->employee_id),
                ]);

                foreach ($totals as $key => $sum) {
                    $totals[$key] = $sum + Money::toCents($pay[$key]);
                }
            }

            $this->forceFill([
                'total_gross_pay' => Money::format($totals['gross_pay']),
                'total_deductions' => Money::format($totals['total_deductions']),
                'total_net_pay' => Money::format($totals['net_pay']),
                'employee_count' => $salaries->count(),
            ])->save();
        });
    }

    /**
     * The active salaries this run pays.
     *
     * @return Collection<int, EmployeeSalary>
     */
    private function salaries(): Collection
    {
        return EmployeeSalary::query()
            ->where('is_active', true)
            ->whereHas('employee', fn ($q) => $q->whereIn('employee_status', ['active', 'probation', 'terminated'])
                ->where(fn ($q) => $q->whereNull('date_of_joining')->orWhereDate('date_of_joining', '<=', $this->pay_period_end->toDateString())))
            ->when($this->payroll_frequency === 'one_off', fn ($q) => $q->whereIn('employee_id', $this->entries()->select('employee_id')))
            ->with(['components', 'employee.terminations', 'employee.resignations', 'employee.taxOpenings', 'employee.taxClaims', 'employee.benefits'])
            ->orderBy('employee_id')
            ->get()
            ->filter(function (EmployeeSalary $salary) {
                $lastDay = $salary->employee->lastDay();

                // Entries still pay someone who has already left (a late commission, a final settlement).
                return $this->entries->contains('employee_id', $salary->employee_id)
                    || ($lastDay ? $lastDay->gte($this->pay_period_start) : $salary->employee->employee_status !== 'terminated');
            })
            ->values();
    }

    /**
     * What this period pays someone out of a monthly amount (sen). `employed`: for the days they were employed;
     * `period`: for the whole period (deductions such as a loan are not cut when someone joins late); `unpaid`: what
     * their approved unpaid leave takes off.
     *
     * A monthly run is one month's pay over the days of its own period; a weekly run is worth its days out of the
     * calendar month they fall in, rounded so that a month's weeks add up to exactly the month's pay.
     *
     * @return array{employed: Closure(int): int, period: Closure(int): int, unpaid: Closure(int): int, unpaid_days: int}
     */
    public function shareFor(Employee $employee): array
    {
        if ($this->payroll_frequency === 'one_off') {
            $none = fn (int $monthly): int => 0;

            return ['employed' => $none, 'period' => $none, 'unpaid' => $none, 'unpaid_days' => 0];
        }

        $start = CarbonImmutable::parse($this->pay_period_start)->startOfDay();
        $end = CarbonImmutable::parse($this->pay_period_end)->startOfDay();
        $from = $employee->date_of_joining?->gt($start) ? CarbonImmutable::parse($employee->date_of_joining) : $start;
        $lastDay = $employee->lastDay();
        $to = $lastDay?->lt($end) ? $lastDay : $end;

        $monthly = $this->payroll_frequency === 'monthly';
        $days = (int) $start->diffInDays($end) + 1;
        // Every calendar day of the leave counts, as every calendar day of work is paid (s18A).
        $unpaidDays = [];
        foreach ($this->unpaidLeave()->where('employee_id', $employee->id) as $leave) {
            for ($day = $leave->start_date->gt($from) ? CarbonImmutable::parse($leave->start_date) : $from; $day->lte($leave->end_date) && $day->lte($to); $day = $day->addDay()) {
                $unpaidDays[$day->toDateString()] = $day;
            }
        }

        $between = fn (CarbonImmutable $from, CarbonImmutable $to) => function (int $amount) use ($from, $to, $monthly, $days): int {
            if ($from->gt($to)) {
                return 0;
            }

            if ($monthly) {
                return (int) round($amount * ((int) $from->diffInDays($to) + 1) / $days);
            }

            $sum = 0;
            for ($first = $from; $first->lte($to); $first = $first->addMonthNoOverflow()->startOfMonth()) {
                $last = $first->isSameMonth($to) ? $to->day : $first->daysInMonth;
                $sum += (int) round($amount * $last / $first->daysInMonth) - (int) round($amount * ($first->day - 1) / $first->daysInMonth);
            }

            return $sum;
        };

        return [
            'employed' => $between($from, $to),
            'period' => $between($start, $end),
            // The days left to pay are rounded once in a monthly run, and none left pays nothing in any run.
            'unpaid' => function (int $amount) use ($between, $from, $to, $monthly, $days, $unpaidDays): int {
                $paidDays = (int) $from->diffInDays($to) + 1 - count($unpaidDays);

                return $unpaidDays !== [] && ($monthly || $paidDays === 0)
                    ? $between($from, $to)($amount) - (int) round($amount * $paidDays / $days)
                    : $this->payForDays($amount, $unpaidDays);
            },
            'unpaid_days' => count($unpaidDays),
        ];
    }

    /**
     * What these days are worth out of a monthly amount (sen): over this period's days in a monthly run, over each
     * day's own month in a weekly one.
     *
     * @param  array<CarbonInterface>  $days
     */
    public function payForDays(int $monthly, array $days): int
    {
        $period = (int) $this->pay_period_start->diffInDays($this->pay_period_end) + 1;
        $byLength = array_count_values(array_map(fn (CarbonInterface $day) => $this->payroll_frequency === 'monthly' ? $period : $day->daysInMonth, $days));

        return array_sum(array_map(fn (int $length, int $count) => (int) round($monthly * $count / $length), array_keys($byLength), $byLength));
    }

    /**
     * Whether processing the run again would change it: an entry, salary, leave or employee detail, or another run
     * of the month, has changed since.
     */
    public function isOutOfDate(): bool
    {
        $this->load('entries');
        $payslips = $this->payslips()->get()->keyBy('employee_id');
        $salaries = $this->salaries();

        return $payslips->count() !== $salaries->count() || $salaries->contains(function (EmployeeSalary $salary) use ($payslips) {
            $payslip = $payslips->get($salary->employee_id);
            $pay = $salary->calculate($this->pay_period_start, $this);

            return ! $payslip || collect($pay)->contains(fn ($value, $key) => $payslip->getAttribute($key) != $value);
        });
    }

    /**
     * Remove the payslips, so the run has to be processed again before it can be completed.
     */
    public function clearPayslips(): void
    {
        $this->payslips()->delete();
        $this->forceFill(['total_gross_pay' => 0, 'total_deductions' => 0, 'total_net_pay' => 0, 'employee_count' => 0])->save();
    }

    /**
     * Approved leave of unpaid types touching the period, loaded once per run.
     *
     * @return Collection<int, LeaveApplication>
     */
    private function unpaidLeave(): Collection
    {
        return $this->unpaidLeave ??= LeaveApplication::query()
            ->where('status', 'approved')
            ->whereHas('leaveType', fn ($q) => $q->where('is_paid', false))
            ->whereDate('start_date', '<=', $this->pay_period_end->toDateString())
            ->whereDate('end_date', '>=', $this->pay_period_start->toDateString())
            ->get();
    }

    /**
     * Another run already paying this period's basic salary; processing both would pay it twice.
     */
    public function overlappingRun(): ?self
    {
        return $this->payroll_frequency === 'one_off' ? null : static::query()
            ->whereKeyNot($this->id)
            ->where('payroll_frequency', '!=', 'one_off')
            ->where('status', '!=', 'cancelled')
            ->whereHas('payslips')
            ->whereDate('pay_period_start', '<=', $this->pay_period_end->toDateString())
            ->whereDate('pay_period_end', '>=', $this->pay_period_start->toDateString())
            ->first();
    }

    /**
     * People this run leaves out or cannot pay properly, with the reason, for HR to fix before completing it.
     *
     * @return list<array{employee_id: int, name: string, reason: string}>
     */
    public function notices(): array
    {
        $notices = [];

        if ($this->payroll_frequency !== 'one_off') {
            Employee::query()
                ->whereIn('employee_status', ['active', 'probation', 'terminated'])
                ->where(fn ($q) => $q->whereNull('date_of_joining')->orWhereDate('date_of_joining', '<=', $this->pay_period_end->toDateString()))
                ->whereNotIn('id', $this->payslips()->select('employee_id'))
                ->with(['user:id,name', 'terminations', 'resignations'])
                ->addSelect(['has_salary' => EmployeeSalary::query()->selectRaw('count(*)')->whereColumn('employee_id', 'employees.id')->where('is_active', true)])
                ->orderBy('id')
                ->get()
                ->each(function (Employee $employee) use (&$notices) {
                    $lastDay = $employee->lastDay();
                    $reason = match (true) {
                        $lastDay && $lastDay->lt($this->pay_period_start) => $employee->employee_status === 'terminated' ? null : 'Left on :date but still marked :status: correct the leaving record or the status.',
                        ! $lastDay && $employee->employee_status === 'terminated' => 'Terminated without a last day: add the termination or resignation.',
                        ! $employee->getAttribute('has_salary') => 'No active salary.',
                        default => 'Not in this run yet: process it again.',
                    };

                    if ($reason !== null) {
                        $notices[] = ['employee_id' => $employee->id, 'name' => $employee->user->name, 'reason' => __($reason, ['date' => $lastDay?->format('d/m/Y'), 'status' => $employee->employee_status])];
                    }
                });
        }

        // Extra pay for someone this run cannot pay (inactive, or their salary was switched off).
        $this->entries()->whereNotIn('employee_id', [...$this->payslips()->pluck('employee_id'), ...array_column($notices, 'employee_id')])
            ->with('employee.user:id,name')->get()->unique('employee_id')
            ->each(function (PayrollEntry $entry) use (&$notices) {
                $notices[] = ['employee_id' => $entry->employee_id, 'name' => $entry->employee->user->name, 'reason' => __('Has extra pay or a deduction in this run but no payslip: check their status and salary, then process it again.')];
            });

        $this->entries()->where('kind', 'absence')->where('from_attendance', true)->with('employee.user:id,name')->get()
            ->filter(fn (PayrollEntry $entry) => LeaveApplication::query()->where('employee_id', $entry->employee_id)->where('status', 'approved')
                ->where('updated_at', '>', $entry->created_at)
                ->whereDate('start_date', '<=', $this->pay_period_end->toDateString())->whereDate('end_date', '>=', $this->pay_period_start->toDateString())
                ->exists())
            ->each(function (PayrollEntry $entry) use (&$notices) {
                $notices[] = ['employee_id' => $entry->employee_id, 'name' => $entry->employee->user->name, 'reason' => __('Leave was approved after the absence was taken from attendance: get it from attendance again.')];
            });

        // Someone who left in this period and has since come back with a new joining date.
        $left = fn ($q, string $column) => $q->whereDate($column, '>=', $this->pay_period_start->toDateString())->whereColumn($column, '<', 'employees.date_of_joining');
        Employee::query()->whereDate('date_of_joining', '>', $this->pay_period_end->toDateString())
            ->where(fn ($q) => $q
                ->whereHas('terminations', fn ($q) => $left($q->whereIn('status', ['in progress', 'completed']), 'termination_date'))
                ->orWhereHas('resignations', fn ($q) => $left($q->whereIn('status', ['approved', 'completed']), 'last_working_day')))
            ->with('user:id,name')->get()
            ->each(function (Employee $employee) use (&$notices) {
                $notices[] = ['employee_id' => $employee->id, 'name' => $employee->user->name, 'reason' => __('Left and rejoined later, so this run leaves them out: pay the earlier days in a one-off run.')];
            });

        $this->payslips()->with('employee.user:id,name')->get()
            ->filter(fn (Payslip $payslip) => ($payslip->statutory['short'] ?? 0) > 0)
            ->each(function (Payslip $payslip) use (&$notices) {
                $notices[] = ['employee_id' => $payslip->employee_id, 'name' => $payslip->employee->user->name, 'reason' => __('The pay does not cover RM:amount of zakat or CP38.', ['amount' => Money::format($payslip->statutory['short'])])];
            });

        $this->payslips()->where('net_pay', '<', 0)->with('employee.user:id,name')->get()
            ->each(function (Payslip $payslip) use (&$notices) {
                $notices[] = ['employee_id' => $payslip->employee_id, 'name' => $payslip->employee->user->name, 'reason' => __('Deductions are more than the pay.')];
            });

        return $notices;
    }

    /**
     * Net pay per month (by pay period start) of the year's completed runs, for the dashboard's Payroll Trend.
     *
     * @return list<array{month: string, netPay: float}>
     */
    public static function monthlyNetPay(int $year): array
    {
        $cents = array_fill(1, 12, 0);

        static::query()
            ->where('status', 'completed')
            ->whereBetween('pay_period_start', ["{$year}-01-01", "{$year}-12-31"])
            ->get(['pay_period_start', 'total_net_pay'])
            ->each(function (self $run) use (&$cents) {
                $cents[$run->pay_period_start->month] += Money::toCents($run->total_net_pay);
            });

        return array_map(fn (int $month) => [
            'month' => Carbon::create($year, $month, 1)->format('M'),
            'netPay' => round($cents[$month] / 100, 2),
        ], range(1, 12));
    }

    /**
     * @return HasMany<PayrollEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(PayrollEntry::class);
    }

    /**
     * @return HasMany<Payslip, $this>
     */
    public function payslips(): HasMany
    {
        return $this->hasMany(Payslip::class);
    }
}
