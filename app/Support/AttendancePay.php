<?php

namespace App\Support;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\Holiday;
use App\Models\LeaveApplication;
use App\Models\PayrollEntry;
use App\Models\PayrollRun;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns a run's attendance into payroll entries HR can check and change before processing: overtime, work on rest
 * days and public holidays, and days recorded absent.
 *
 * Employment Act 1955: ordinary rate = monthly wages ÷ 26 (s60I), hourly = that ÷ normal hours. Beyond normal hours
 * 1.5× on a working day (s60A), 2× on a rest day (s60) and 3× on a public holiday (s60D). Rest-day work within
 * normal hours pays half a day up to half the hours, else a day; holiday work within normal hours pays two days.
 * Only days within the employment count. Someone absent on every working day is taken off for the whole period,
 * days off included; otherwise only the absent days themselves are.
 * Each day is worked out on the salary in force on it, so a rise in the middle of the period changes the rate from then.
 * With two weekly days off the last one is the rest day (s59); the other counts as a working day's overtime.
 */
class AttendancePay
{
    /** The Act's overtime rules cover monthly wages up to this (sen); above it the contract decides. */
    public const OVERTIME_WAGE_LIMIT = 400000;

    /** Employment (Limitation of Overtime Work) Regulations 1980: hours a month. */
    public const OVERTIME_HOURS_LIMIT = 104;

    /**
     * Replace the run's attendance entries.
     *
     * `incomplete` names people with half days, or with attendance on some working days and nothing on others.
     *
     * @return array{entries: int, over_wage_limit: list<string>, over_hours: list<string>, incomplete: list<string>}
     */
    public static function import(PayrollRun $run): array
    {
        $result = ['entries' => 0, 'over_wage_limit' => [], 'over_hours' => [], 'incomplete' => []];
        $period = [$run->pay_period_start->toDateString(), $run->pay_period_end->toDateString()];

        DB::transaction(function () use ($run, $period, &$result) {
            $run->entries()->where('from_attendance', true)->delete();

            $records = AttendanceRecord::query()
                ->whereDate('date', '>=', $period[0])->whereDate('date', '<=', $period[1])
                ->orderBy('date')->get()->groupBy('employee_id');
            $onLeave = LeaveApplication::query()->where('status', 'approved')
                ->whereDate('start_date', '<=', $period[1])->whereDate('end_date', '>=', $period[0])
                ->get(['employee_id', 'start_date', 'end_date'])->groupBy('employee_id');

            $salaries = EmployeeSalary::query()->where('is_active', true)->whereIn('employee_id', $records->keys())
                ->with(['components', 'employee.shift', 'employee.user:id,name', 'employee.terminations', 'employee.resignations'])->orderBy('employee_id')->get();

            foreach ($run->inForce($salaries) as $salary) {
                $work = self::lines($run, $salary, $records[$salary->employee_id], $onLeave->get($salary->employee_id) ?? collect());

                foreach (['over_wage_limit', 'over_hours', 'incomplete'] as $warning) {
                    if ($work[$warning]) {
                        $result[$warning][] = $salary->employee->user->name;
                    }
                }

                foreach ($work['lines'] as $line) {
                    PayrollEntry::create([...$line, 'payroll_run_id' => $run->id, 'employee_id' => $salary->employee_id, 'from_attendance' => true]);
                    $result['entries']++;
                }
            }
        });

        return $result;
    }

    /**
     * What the run's attendance lines for someone would add to their pay (sen) at the salary now on record; 0 when
     * they have none. Null when today's attendance no longer gives the same lines, so it cannot be told.
     */
    public static function difference(PayrollRun $run, EmployeeSalary $salary): ?int
    {
        $entries = $run->entries->where('employee_id', $salary->employee_id)->where('from_attendance', true)->sortBy('id')->values();

        if ($entries->isEmpty()) {
            return 0;
        }

        $period = [$run->pay_period_start->toDateString(), $run->pay_period_end->toDateString()];
        $lines = self::lines(
            $run, $salary,
            AttendanceRecord::query()->where('employee_id', $salary->employee_id)
                ->whereDate('date', '>=', $period[0])->whereDate('date', '<=', $period[1])->orderBy('date')->get()->toBase(),
            LeaveApplication::query()->where('employee_id', $salary->employee_id)->where('status', 'approved')
                ->whereDate('start_date', '<=', $period[1])->whereDate('end_date', '>=', $period[0])->get(),
        )['lines'];
        $difference = 0;

        foreach ($entries as $index => $entry) {
            $line = $lines[$index] ?? null;

            if (count($lines) !== $entries->count() || ! $line || $line['kind'] !== $entry->kind || $line['quantity'] !== (float) $entry->quantity) {
                return null;
            }

            $difference += PayrollEntry::KINDS[$entry->kind]['sign'] * (Money::toCents($line['amount']) - Money::toCents($entry->amount));
        }

        return $difference;
    }

    /**
     * One person's lines for the run, with what HR should know about them.
     *
     * @param  Collection<int, AttendanceRecord>  $records
     * @param  iterable<LeaveApplication>  $leaves
     * @return array{lines: list<array{kind: string, description: string, quantity: float, amount: string}>, over_wage_limit: bool, over_hours: bool, incomplete: bool}
     */
    private static function lines(PayrollRun $run, EmployeeSalary $salary, Collection $records, iterable $leaves): array
    {
        $periods = $run->salaryPeriods($salary);
        // The monthly wages the rates come from, in each salary period.
        $monthly = array_map(function (array $period): int {
            $basic = Money::toCents($period['salary']->basic_salary);

            return $basic + $period['salary']->components
                ->filter(fn ($component) => $component->status === 'active' && $component->type === 'earning' && $component->subject_to_epf)
                ->sum(fn ($component) => $component->amountFor($basic));
        }, $periods);
        $periodOf = fn (CarbonImmutable $day): int => (int) array_find_key($periods, fn (array $period) => ! $period['to'] || $day->lte($period['to']));

        $work = self::tally($salary->employee, $records, $leaves, $run, $periodOf);
        $result = ['lines' => [], 'over_wage_limit' => false, 'over_hours' => false, 'incomplete' => $work['incomplete']];
        $add = function (string $kind, string $description, float $quantity, float $amount) use (&$result) {
            if (round($amount) > 0) {
                $result['lines'][] = ['kind' => $kind, 'description' => $description, 'quantity' => round($quantity, 2), 'amount' => Money::format((int) round($amount))];
            }
        };

        if ($work['absent'] !== []) {
            $days = count($work['absent']);
            $add('absence', __('Absent (:days days)', ['days' => $days]), $days, $run->payForDays(fn (CarbonImmutable $day): int => $monthly[$periodOf($day)], $work['absent']));
        }

        $hours = ['overtime' => 0.0, 'rest' => 0.0, 'holiday' => 0.0];
        $pay = $hours;

        foreach ($work['worked'] as $period => $worked) {
            if ($worked['overtime'] + $worked['rest_hours'] + $worked['holiday_hours'] <= 0) {
                continue;
            }

            if ($monthly[$period] > self::OVERTIME_WAGE_LIMIT) {
                $result['over_wage_limit'] = true;

                continue;
            }

            $daily = $monthly[$period] / 26;
            $hourly = $daily / $work['normal_hours'];
            $hours['overtime'] += $worked['overtime'];
            $hours['rest'] += $worked['rest_hours'];
            $hours['holiday'] += $worked['holiday_hours'];
            $pay['overtime'] += $hourly * 1.5 * $worked['overtime'];
            $pay['rest'] += $daily * $worked['rest_days'] + $hourly * 2 * $worked['rest_overtime'];
            $pay['holiday'] += $daily * 2 * $worked['holiday_days'] + $hourly * 3 * $worked['holiday_overtime'];
        }

        $result['over_hours'] = $hours['overtime'] > self::OVERTIME_HOURS_LIMIT;
        $add('overtime', __('Overtime 1.5× (:hours hours)', ['hours' => $hours['overtime']]), $hours['overtime'], $pay['overtime']);
        $add('overtime', __('Rest day work (:hours hours)', ['hours' => $hours['rest']]), $hours['rest'], $pay['rest']);
        $add('overtime', __('Public holiday work (:hours hours)', ['hours' => $hours['holiday']]), $hours['holiday'], $pay['holiday']);

        return $result;
    }

    /**
     * @param  Collection<int, AttendanceRecord>  $records
     * @param  iterable<LeaveApplication>  $leaves
     * @param  Closure(CarbonImmutable): int  $periodOf  which salary period a day falls in
     * @return array{normal_hours: float, absent: list<CarbonImmutable>, incomplete: bool, worked: array<int, array{overtime: float, rest_hours: float, rest_days: float, rest_overtime: float, holiday_hours: float, holiday_days: int, holiday_overtime: float}>} `worked` by salary period
     */
    private static function tally(Employee $employee, Collection $records, iterable $leaves, PayrollRun $run, Closure $periodOf): array
    {
        /** @var list<int> $workingDays */
        $workingDays = Setting::get('workingDays');
        $restDay = self::restDay($workingDays);
        $holidays = Holiday::fullDayDates($employee->branch_id, CarbonImmutable::parse($run->pay_period_start), CarbonImmutable::parse($run->pay_period_end));
        $shift = $employee->shift;
        $normal = 8.0;

        if ($shift) {
            $minutes = CarbonImmutable::parse($shift->start_time)->diffInMinutes(CarbonImmutable::parse($shift->end_time), false);
            $normal = ($minutes < 0 ? $minutes + 1440 : $minutes) / 60 - ($shift->break_duration ?? 0) / 60;
            $normal = $normal > 0 ? min(8.0, $normal) : 8.0;
        }

        $tally = ['normal_hours' => $normal, 'absent' => [], 'incomplete' => false, 'worked' => []];
        $none = ['overtime' => 0.0, 'rest_hours' => 0.0, 'rest_days' => 0.0, 'rest_overtime' => 0.0, 'holiday_hours' => 0.0, 'holiday_days' => 0, 'holiday_overtime' => 0.0];

        $from = CarbonImmutable::parse($employee->date_of_joining?->gt($run->pay_period_start) ? $employee->date_of_joining : $run->pay_period_start)->startOfDay();
        $to = CarbonImmutable::parse($run->pay_period_end)->startOfDay();
        $to = $employee->lastDay()?->lt($to) ? $employee->lastDay() : $to;
        $isLeave = fn ($day) => collect($leaves)->contains(fn (LeaveApplication $leave) => $day->between($leave->start_date, $leave->end_date));
        $recorded = $records->keyBy(fn (AttendanceRecord $record) => $record->date->toDateString());
        $attended = false;
        $employed = [];

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $employed[] = $day;
            $record = $recorded->get($day->toDateString());
            $workingDay = in_array($day->dayOfWeek, $workingDays, true) && ! isset($holidays[$day->toDateString()]) && ! $isLeave($day);

            if ($workingDay && $record?->status === 'absent') {
                $tally['absent'][] = $day;

                continue;
            }

            $attended = $attended || $workingDay || $isLeave($day) || $record?->total_hours > 0;
            $tally['incomplete'] = $tally['incomplete'] || $record?->status === 'half_day' || ($workingDay && ! $record && $day->lte(today()));
        }

        if ($tally['absent'] !== [] && ! $attended) {
            $tally['absent'] = $employed;
        }

        foreach ($records->filter(fn (AttendanceRecord $record) => $record->status !== 'absent' && $record->total_hours > 0 && $record->date->between($from, $to)) as $record) {
            $period = $periodOf(CarbonImmutable::parse($record->date));
            $worked = $tally['worked'][$period] ?? $none;
            $weekday = $record->date->dayOfWeek;
            $holiday = isset($holidays[$record->date->toDateString()]);

            if ($holiday) {
                $worked['holiday_hours'] += $record->total_hours;
                $worked['holiday_days']++;
                $worked['holiday_overtime'] += max(0, $record->total_hours - $normal);
            } elseif ($weekday === $restDay) {
                $worked['rest_hours'] += $record->total_hours;
                $worked['rest_days'] += $record->total_hours <= $normal / 2 ? 0.5 : 1;
                $worked['rest_overtime'] += max(0, $record->total_hours - $normal);
            } else {
                $worked['overtime'] += in_array($weekday, $workingDays, true) ? $record->overtime_hours : $record->total_hours;
            }

            $tally['worked'][$period] = $worked;
        }

        return $tally;
    }

    /**
     * The last of the week's run of days off (Sunday for Saturday + Sunday, Saturday for Friday + Saturday).
     *
     * @param  list<int>  $workingDays  0 Sunday to 6 Saturday
     */
    private static function restDay(array $workingDays): ?int
    {
        foreach (range(0, 6) as $day) {
            if (! in_array($day, $workingDays, true) && in_array(($day + 1) % 7, $workingDays, true)) {
                return $day;
            }
        }

        return null;
    }
}
