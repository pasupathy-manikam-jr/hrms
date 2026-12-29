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

            EmployeeSalary::query()->where('is_active', true)->whereIn('employee_id', $records->keys())
                ->with(['components', 'employee.shift', 'employee.user:id,name', 'employee.terminations', 'employee.resignations'])->orderBy('employee_id')
                ->each(function (EmployeeSalary $salary) use ($run, $records, $onLeave, &$result) {
                    $employee = $salary->employee;
                    $basic = Money::toCents($salary->basic_salary);
                    $monthly = $basic + $salary->components
                        ->filter(fn ($component) => $component->status === 'active' && $component->type === 'earning' && $component->subject_to_epf)
                        ->sum(fn ($component) => $component->amountFor($basic));
                    $work = self::tally($employee, $records[$salary->employee_id], $onLeave->get($salary->employee_id) ?? collect(), $run);
                    $hourly = $monthly / 26 / $work['normal_hours'];

                    if ($work['absent'] !== []) {
                        $days = count($work['absent']);
                        self::add($run, $employee, 'absence', __('Absent (:days days)', ['days' => $days]), $days, $run->payForDays($monthly, $work['absent']), $result);
                    }

                    if ($work['incomplete']) {
                        $result['incomplete'][] = $employee->user->name;
                    }

                    $overtime = [
                        [__('Overtime 1.5× (:hours hours)', ['hours' => $work['overtime']]), $work['overtime'], $hourly * 1.5 * $work['overtime']],
                        [__('Rest day work (:hours hours)', ['hours' => $work['rest_hours']]), $work['rest_hours'], $monthly / 26 * $work['rest_days'] + $hourly * 2 * $work['rest_overtime']],
                        [__('Public holiday work (:hours hours)', ['hours' => $work['holiday_hours']]), $work['holiday_hours'], $monthly / 26 * 2 * $work['holiday_days'] + $hourly * 3 * $work['holiday_overtime']],
                    ];

                    if (array_sum(array_column($overtime, 1)) <= 0) {
                        return;
                    }

                    if ($monthly > self::OVERTIME_WAGE_LIMIT) {
                        $result['over_wage_limit'][] = $employee->user->name;

                        return;
                    }

                    if ($work['overtime'] > self::OVERTIME_HOURS_LIMIT) {
                        $result['over_hours'][] = $employee->user->name;
                    }

                    foreach ($overtime as [$description, $hours, $amount]) {
                        self::add($run, $employee, 'overtime', $description, $hours, $amount, $result);
                    }
                });
        });

        return $result;
    }

    /**
     * @param  Collection<int, AttendanceRecord>  $records
     * @param  iterable<LeaveApplication>  $leaves
     * @return array{normal_hours: float, absent: list<CarbonImmutable>, incomplete: bool, overtime: float, rest_hours: float, rest_days: float, rest_overtime: float, holiday_hours: float, holiday_days: int, holiday_overtime: float}
     */
    private static function tally(Employee $employee, Collection $records, iterable $leaves, PayrollRun $run): array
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

        $tally = ['normal_hours' => $normal, 'absent' => [], 'incomplete' => false, 'overtime' => 0.0, 'rest_hours' => 0.0, 'rest_days' => 0.0, 'rest_overtime' => 0.0, 'holiday_hours' => 0.0, 'holiday_days' => 0, 'holiday_overtime' => 0.0];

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
            $weekday = $record->date->dayOfWeek;
            $holiday = isset($holidays[$record->date->toDateString()]);

            if ($holiday) {
                $tally['holiday_hours'] += $record->total_hours;
                $tally['holiday_days']++;
                $tally['holiday_overtime'] += max(0, $record->total_hours - $normal);
            } elseif ($weekday === $restDay) {
                $tally['rest_hours'] += $record->total_hours;
                $tally['rest_days'] += $record->total_hours <= $normal / 2 ? 0.5 : 1;
                $tally['rest_overtime'] += max(0, $record->total_hours - $normal);
            } else {
                $tally['overtime'] += in_array($weekday, $workingDays, true) ? $record->overtime_hours : $record->total_hours;
            }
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

    /**
     * @param  array{entries: int, over_wage_limit: list<string>, over_hours: list<string>, incomplete: list<string>}  $result
     */
    private static function add(PayrollRun $run, Employee $employee, string $kind, string $description, float $quantity, float $amount, array &$result): void
    {
        if (round($amount) <= 0) {
            return;
        }

        PayrollEntry::create([
            'payroll_run_id' => $run->id,
            'employee_id' => $employee->id,
            'kind' => $kind,
            'description' => $description,
            'quantity' => round($quantity, 2),
            'amount' => Money::format((int) round($amount)),
            'from_attendance' => true,
        ]);
        $result['entries']++;
    }
}
