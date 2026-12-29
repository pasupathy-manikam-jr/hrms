<?php

namespace App\Models;

use App\Support\AttendancePay;
use App\Support\Money;
use App\Support\SalaryArrears;
use App\Support\Statutory\MinimumWage;
use Carbon\CarbonImmutable;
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
     * The active salaries this run pays, one per employee.
     *
     * @return Collection<int, EmployeeSalary>
     */
    private function salaries(): Collection
    {
        $salaries = EmployeeSalary::query()
            ->where('is_active', true)
            ->whereHas('employee', fn ($q) => $q->whereIn('employee_status', ['active', 'probation', 'terminated'])
                ->where(fn ($q) => $q->whereNull('date_of_joining')->orWhereDate('date_of_joining', '<=', $this->pay_period_end->toDateString())))
            ->when($this->payroll_frequency === 'one_off', fn ($q) => $q->whereIn('employee_id', $this->entries()->select('employee_id')))
            ->with(['components', 'employee.terminations', 'employee.resignations', 'employee.taxOpenings', 'employee.taxClaims', 'employee.benefits'])
            ->orderBy('employee_id')
            ->get();

        return $this->inForce($salaries)
            ->filter(function (EmployeeSalary $salary) {
                $lastDay = $salary->employee->lastDay();

                // Entries still pay someone who has already left (a late commission, a final settlement).
                return $this->entries->contains('employee_id', $salary->employee_id)
                    || ($lastDay ? $lastDay->gte($this->pay_period_start) : $salary->employee->employee_status !== 'terminated');
            })
            ->values();
    }

    /**
     * One salary per employee: the one in force when the period, or their employment, ends.
     *
     * @param  Collection<int, EmployeeSalary>  $salaries  with all of each employee's salaries
     * @return Collection<int, EmployeeSalary>
     */
    public function inForce(Collection $salaries): Collection
    {
        return new Collection($salaries->groupBy('employee_id')->map(function (Collection $history) {
            $history->each(fn (EmployeeSalary $salary) => $salary->setRelation('history', $history)->setRelation('employee', $history[0]->employee));

            return array_last($this->salaryPeriods($history[0]))['salary'];
        })->values()->all());
    }

    /**
     * The employee's salaries up to the end of the period, each with its first and last day. Only their employment
     * counts: a salary replaced before they joined or starting after they left is left out, and the first and last
     * ones have no limit, so there is always a salary for a day.
     *
     * @return non-empty-list<array{salary: EmployeeSalary, from: CarbonImmutable|null, to: CarbonImmutable|null}>
     */
    public function salaryPeriods(EmployeeSalary $salary): array
    {
        $lastDay = $salary->employee->lastDay();
        $end = $lastDay?->lt($this->pay_period_end) ? $lastDay : $this->pay_period_end;
        $joined = $salary->employee->date_of_joining;
        $timeline = $salary->timeline();
        $periods = [];

        foreach ($timeline as $index => $entry) {
            $from = $entry->effective_from;

            if ($index > 0 && $from?->gt($end)) {
                break;
            }

            if ($periods === [] || ($joined && $from?->lte($joined))) {
                $periods = [['salary' => $entry, 'from' => null, 'to' => null]];
            } else {
                $from = CarbonImmutable::parse($from)->startOfDay();
                $before = array_pop($periods);
                array_push($periods, [...$before, 'to' => $from->subDay()], ['salary' => $entry, 'from' => $from, 'to' => null]);
            }
        }

        return $periods ?: [['salary' => $salary, 'from' => null, 'to' => null]];
    }

    /**
     * The sum over these days of the monthly amount in force on each, given its amount in each salary period.
     *
     * @param  list<array{salary: EmployeeSalary, from: CarbonImmutable|null, to: CarbonImmutable|null}>  $periods
     * @param  array<int, int>  $monthly
     */
    public static function sumOfDays(array $periods, array $monthly, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $sum = 0;

        foreach ($periods as $index => $period) {
            $first = $period['from']?->gt($from) ? $period['from'] : $from;
            $last = $period['to']?->lt($to) ? $period['to'] : $to;
            $sum += $first->lte($last) ? $monthly[$index] * ((int) $first->diffInDays($last) + 1) : 0;
        }

        return $sum;
    }

    /**
     * What this period pays someone out of a monthly amount (sen), given as its amount in each of their salary
     * periods. `employed`: for the days they were employed; `period`: for the whole period (deductions such as a loan
     * are not cut when someone joins late); `unpaid`: what their approved unpaid leave takes off. `parts` splits what
     * `employed` pays by salary period; the parts add up to it exactly.
     *
     * A monthly run is one month's pay over the days of its own period; a weekly run is worth its days out of the
     * calendar month they fall in, rounded so that a month's weeks add up to exactly the month's pay.
     *
     * @param  list<array{salary: EmployeeSalary, from: CarbonImmutable|null, to: CarbonImmutable|null}>  $periods
     * @return array{employed: Closure(array<int, int>): int, period: Closure(array<int, int>): int, unpaid: Closure(array<int, int>): int, unpaid_days: int, parts: Closure(array<int, int>): list<array{from: string, to: string, days: int, monthly: int, amount: int}>}
     */
    public function shareFor(Employee $employee, array $periods): array
    {
        if ($this->payroll_frequency === 'one_off') {
            $none = fn (array $monthly): int => 0;

            return ['employed' => $none, 'period' => $none, 'unpaid' => $none, 'unpaid_days' => 0, 'parts' => fn (array $monthly): array => []];
        }

        $start = CarbonImmutable::parse($this->pay_period_start)->startOfDay();
        $end = CarbonImmutable::parse($this->pay_period_end)->startOfDay();
        $from = $employee->date_of_joining?->gt($start) ? CarbonImmutable::parse($employee->date_of_joining) : $start;
        $lastDay = $employee->lastDay();
        $to = $lastDay?->lt($end) ? $lastDay : $end;

        $isMonthly = $this->payroll_frequency === 'monthly';
        $days = (int) $start->diffInDays($end) + 1;
        // Every calendar day of the leave counts, as every calendar day of work is paid (s18A).
        $unpaidDays = [];
        foreach ($this->unpaidLeave()->where('employee_id', $employee->id) as $leave) {
            for ($day = $leave->start_date->gt($from) ? CarbonImmutable::parse($leave->start_date) : $from; $day->lte($leave->end_date) && $day->lte($to); $day = $day->addDay()) {
                $unpaidDays[$day->toDateString()] = $day;
            }
        }

        $between = function (array $monthly, CarbonImmutable $from, CarbonImmutable $to) use ($periods, $isMonthly, $days): int {
            if ($from->gt($to)) {
                return 0;
            }

            if ($isMonthly) {
                return (int) round(self::sumOfDays($periods, $monthly, $from, $to) / $days);
            }

            $sum = 0;
            for ($first = $from; $first->lte($to); $first = $first->addMonthNoOverflow()->startOfMonth()) {
                $last = $first->isSameMonth($to) ? $to : $first->endOfMonth()->startOfDay();
                $soFar = fn (CarbonImmutable $day) => $day->isSameMonth($first)
                    ? (int) round(self::sumOfDays($periods, $monthly, $first->startOfMonth(), $day) / $first->daysInMonth)
                    : 0;
                $sum += $soFar($last) - $soFar($first->subDay());
            }

            return $sum;
        };
        $on = fn (array $monthly) => fn (CarbonImmutable $day): int => self::sumOfDays($periods, $monthly, $day, $day);

        return [
            'employed' => fn (array $monthly): int => $between($monthly, $from, $to),
            'period' => fn (array $monthly): int => $between($monthly, $start, $end),
            // The days left to pay are rounded once in a monthly run, and none left pays nothing in any run.
            'unpaid' => function (array $monthly) use ($between, $on, $periods, $from, $to, $isMonthly, $days, $unpaidDays): int {
                $paidDays = (int) $from->diffInDays($to) + 1 - count($unpaidDays);

                return $unpaidDays !== [] && ($isMonthly || $paidDays === 0)
                    ? $between($monthly, $from, $to) - (int) round((self::sumOfDays($periods, $monthly, $from, $to) - array_sum(array_map($on($monthly), $unpaidDays))) / $days)
                    : $this->payForDays($on($monthly), $unpaidDays);
            },
            'unpaid_days' => count($unpaidDays),
            'parts' => function (array $monthly) use ($between, $periods, $from, $to): array {
                $parts = [];
                foreach ($periods as $index => $period) {
                    $first = $period['from']?->gt($from) ? $period['from'] : $from;
                    $last = $period['to']?->lt($to) ? $period['to'] : $to;

                    if ($first->lte($last)) {
                        $parts[] = [
                            'from' => $first->toDateString(), 'to' => $last->toDateString(), 'days' => (int) $first->diffInDays($last) + 1,
                            'monthly' => $monthly[$index], 'amount' => $between($monthly, $from, $last) - $between($monthly, $from, $first->subDay()),
                        ];
                    }
                }

                return $parts;
            },
        ];
    }

    /**
     * How this run splits someone's basic salary between the salaries in force in it, in sen.
     *
     * @return list<array{from: string, to: string, days: int, monthly: int, amount: int}>
     */
    public function basicParts(EmployeeSalary $salary): array
    {
        $periods = $this->salaryPeriods($salary);

        return $this->shareFor($salary->employee, $periods)['parts'](array_map(fn (array $period) => Money::toCents($period['salary']->basic_salary), $periods));
    }

    /**
     * What these days are worth (sen) out of the monthly amount in force on each: over this period's days in a
     * monthly run, over each day's own month in a weekly one.
     *
     * @param  Closure(CarbonImmutable): int  $monthlyOn
     * @param  array<CarbonImmutable>  $days
     */
    public function payForDays(Closure $monthlyOn, array $days): int
    {
        $period = (int) $this->pay_period_start->diffInDays($this->pay_period_end) + 1;
        $byLength = [];

        foreach ($days as $day) {
            $length = $this->payroll_frequency === 'monthly' ? $period : $day->daysInMonth;
            $byLength[$length] = ($byLength[$length] ?? 0) + $monthlyOn($day);
        }

        return array_sum(array_map(fn (int $sum, int $length) => (int) round($sum / $length), $byLength, array_keys($byLength)));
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

        foreach ($this->salaryNotices() as $notice) {
            $notices[] = $notice;
        }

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
     * Pay changed after attendance was taken, arrears owed for completed runs, and basic salaries under the minimum
     * wage.
     *
     * @return list<array{employee_id: int, name: string, reason: string}>
     */
    private function salaryNotices(): array
    {
        $notices = [];
        $this->load('entries');
        $salaries = $this->salaries()->load('employee.user:id,name');
        $add = function (EmployeeSalary $salary, string $reason) use (&$notices) {
            $notices[] = ['employee_id' => $salary->employee_id, 'name' => $salary->employee->user->name, 'reason' => $reason];
        };

        foreach ($salaries as $salary) {
            $taken = $this->entries->where('employee_id', $salary->employee_id)->where('from_attendance', true)->min('created_at');

            if ($taken && $salary->history->contains(fn (EmployeeSalary $change) => $change->pay_changed_at && $change->pay_changed_at->gte($taken)) && AttendancePay::difference($this, $salary) !== 0) {
                $add($salary, __('The salary changed after overtime or absence was taken from attendance: get it from attendance again.'));
            }

            $low = array_filter($this->basicParts($salary), fn (array $part) => $part['monthly'] < MinimumWage::on(CarbonImmutable::parse($part['from'])));

            if ($low !== []) {
                $part = array_last($low);
                $add($salary, __('Basic salary of RM:basic a month is under the minimum wage of RM:minimum. Check it, unless they work part time or the minimum wage does not cover them.', [
                    'basic' => number_format($part['monthly'] / 100, 2), 'minimum' => number_format(MinimumWage::on(CarbonImmutable::parse($part['from'])) / 100, 2),
                ]));
            }
        }

        foreach (SalaryArrears::owed() as $owed) {
            $notices[] = ['employee_id' => $owed['employee_id'], 'name' => $owed['name'], 'reason' => SalaryArrears::message($owed)];
        }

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
