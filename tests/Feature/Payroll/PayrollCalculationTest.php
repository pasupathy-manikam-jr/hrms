<?php

namespace Tests\Feature\Payroll;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\EmployeeTaxOpening;
use App\Models\LeaveApplication;
use App\Models\LeaveType;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Resignation;
use App\Models\SalaryComponent;
use App\Models\Setting;
use App\Models\Termination;
use App\Support\Statutory\EaForm;
use App\Support\Statutory\PerkesoFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Who gets paid and how much: part months, leavers, weekly pay, unpaid leave, overtime, bonus and opening balances.
 */
class PayrollCalculationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function employee(string $basic, array $attributes = []): Employee
    {
        $employee = Employee::factory()->create(['date_of_birth' => '1990-05-01', 'id_type' => 'mykad', 'marital_status' => 'single', 'date_of_joining' => '2020-01-01', ...$attributes]);
        EmployeeSalary::factory()->create(['employee_id' => $employee->id, 'basic_salary' => $basic]);

        return $employee;
    }

    private function makeRun(string $start, ?string $end = null, string $frequency = 'monthly'): PayrollRun
    {
        return PayrollRun::factory()->create([
            'payroll_frequency' => $frequency, 'pay_period_start' => $start,
            'pay_period_end' => $end ?? now()->parse($start)->endOfMonth()->toDateString(),
        ]);
    }

    private function pay(PayrollRun $run, Employee $employee): ?Payslip
    {
        $run->process();

        return $run->payslips()->where('employee_id', $employee->id)->first();
    }

    public function test_january_2027_wages_use_the_2027_tax_table(): void
    {
        $employee = $this->employee('5000.00');

        $this->assertSame(11000, $this->pay($this->makeRun('2026-01-01'), $employee)->statutory['pcb']);
        $this->assertSame(9500, $this->pay($this->makeRun('2027-01-01'), $employee)->statutory['pcb']);
    }

    public function test_probationers_are_paid_and_inactive_employees_are_not(): void
    {
        $probation = $this->employee('3000.00', ['employee_status' => 'probation']);
        $inactive = $this->employee('3000.00', ['employee_status' => 'inactive']);
        $run = $this->makeRun('2026-07-01');

        $this->assertSame('3000.00', $this->pay($run, $probation)->gross_pay);
        $this->assertNull($this->pay($run, $inactive));
    }

    /**
     * s18A Employment Act 1955: monthly wages ÷ days of the month × days employed.
     */
    public function test_joiners_and_leavers_are_paid_for_their_calendar_days(): void
    {
        $joiner = $this->employee('3100.00', ['date_of_joining' => '2026-07-16']);
        $terminated = $this->employee('3100.00', ['employee_status' => 'terminated']);
        $resigned = $this->employee('3100.00');
        $pending = $this->employee('3100.00');
        $gone = $this->employee('3100.00', ['employee_status' => 'terminated']);
        $undated = $this->employee('3100.00', ['employee_status' => 'terminated']);
        $stillActive = $this->employee('3100.00');
        Termination::factory()->create(['employee_id' => $stillActive->id, 'termination_date' => '2026-06-30', 'status' => 'completed']);
        Termination::factory()->create(['employee_id' => $terminated->id, 'termination_date' => '2026-07-10', 'status' => 'completed']);
        Resignation::factory()->create(['employee_id' => $resigned->id, 'last_working_day' => '2026-07-20', 'status' => 'approved']);
        Resignation::factory()->create(['employee_id' => $pending->id, 'last_working_day' => '2026-07-20', 'status' => 'pending']);
        Termination::factory()->create(['employee_id' => $gone->id, 'termination_date' => '2026-06-30', 'status' => 'completed']);

        $run = $this->makeRun('2026-07-01');
        $this->assertSame('1600.00', $this->pay($run, $joiner)->basic_salary);
        $this->assertSame('1000.00', $this->pay($run, $terminated)->basic_salary);
        $this->assertSame('2000.00', $this->pay($run, $resigned)->basic_salary);
        $this->assertSame('3100.00', $this->pay($run, $pending)->basic_salary);
        $this->assertNull($this->pay($run, $gone));
        $this->assertNull($this->pay($run, $undated));
        $this->assertNull($this->pay($run, $stillActive));
        $this->assertSame([$undated->id, $stillActive->id], array_column($run->notices(), 'employee_id'));
        $this->assertStringContainsString('Left on 30/06/2026 but still marked active', $run->notices()[1]['reason']);

        // Late pay still reaches someone who has left.
        $run = $this->makeRun('2026-08-01');
        $run->entries()->create(['employee_id' => $gone->id, 'kind' => 'commission', 'amount' => '500.00']);
        $this->assertSame(['0.00', '500.00'], [$this->pay($run, $gone)->basic_salary, $this->pay($run, $gone)->gross_pay]);
    }

    /**
     * Weekly runs share one month's salary, and the month's deductions equal those of a single monthly run.
     */
    public function test_a_months_weekly_runs_add_up_to_one_month(): void
    {
        $employee = $this->employee('5000.00');
        $expected = $this->pay($this->makeRun('2026-09-01'), $employee)->statutory;
        PayrollRun::query()->delete();

        $payslips = collect([['2026-09-01', '2026-09-07'], ['2026-09-08', '2026-09-14'], ['2026-09-15', '2026-09-21'], ['2026-09-22', '2026-09-30']])
            ->map(fn ($week) => $this->pay($this->makeRun($week[0], $week[1], 'weekly'), $employee));

        $this->assertSame(500000, (int) $payslips->sum(fn (Payslip $p) => (int) round((float) $p->gross_pay * 100)));
        foreach (['epf_employee', 'epf_employer', 'socso_employee', 'socso_employer', 'skbbk', 'eis_employee', 'pcb'] as $key) {
            $this->assertSame($expected[$key], $payslips->sum(fn (Payslip $p) => $p->statutory[$key]), $key);
        }
    }

    public function test_unpaid_leave_is_taken_off_at_the_calendar_day_rate(): void
    {
        $employee = $this->employee('3100.00');
        $unpaid = LeaveType::factory()->create(['is_paid' => false]);
        $paid = LeaveType::factory()->create(['is_paid' => true]);
        foreach ([[$unpaid, '2026-07-06', '2026-07-07', 'approved'], [$unpaid, '2026-07-13', '2026-07-14', 'pending'], [$paid, '2026-07-20', '2026-07-21', 'approved']] as [$type, $start, $end, $status]) {
            LeaveApplication::factory()->create(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'start_date' => $start, 'end_date' => $end, 'total_days' => 2, 'status' => $status]);
        }

        $payslip = $this->pay($this->makeRun('2026-07-01'), $employee);

        $this->assertSame(['3100.00', '2900.00', 290000], [$payslip->basic_salary, $payslip->gross_pay, $payslip->statutory['wages']]);
        $this->assertContains(['name' => 'Unpaid leave (2 days)', 'amount' => '-200.00'], $payslip->earnings);
    }

    /**
     * RM2,600 a month: ordinary rate RM100 a day, RM12.50 an hour. Wed 1 July 2 hours over (RM37.50); Sun 5 July
     * 4 hours of rest-day work (half a day, RM50); Mon 6 July absent (RM2,600 ÷ 31).
     */
    public function test_attendance_becomes_overtime_and_absence_entries(): void
    {
        $employee = $this->employee('2600.00');
        $manager = $this->employee('9000.00');
        foreach ([$employee, $manager] as $person) {
            AttendanceRecord::factory()->create(['employee_id' => $person->id, 'date' => '2026-07-01', 'status' => 'present', 'total_hours' => 10, 'overtime_hours' => 2]);
        }
        AttendanceRecord::factory()->create(['employee_id' => $employee->id, 'date' => '2026-07-05', 'status' => 'present', 'total_hours' => 4, 'overtime_hours' => 0]);
        AttendanceRecord::factory()->create(['employee_id' => $employee->id, 'date' => '2026-07-06', 'status' => 'absent', 'total_hours' => 0, 'overtime_hours' => 0]);
        $run = $this->makeRun('2026-07-01');
        $this->actingAs($this->userWithRole());

        foreach ([1, 2] as $time) {
            $this->post(route('hr.payroll-runs.entries.attendance', $run))
                ->assertSessionHas('inertia.flash_data.toast.message', fn ($message) => str_contains($message, $manager->user->name));
        }

        $this->assertSame([['absence', '83.87'], ['overtime', '37.50'], ['overtime', '50.00']], $run->entries()->orderBy('kind')->orderBy('id')->get()->map(fn ($e) => [$e->kind, $e->amount])->all());

        $payslip = $this->pay($run, $employee);
        $this->assertSame('2603.63', $payslip->gross_pay);
        // Overtime counts for SOCSO and PCB, not for EPF.
        $this->assertSame([251613, 260363, 260363], [$payslip->statutory['epf_wages'], $payslip->statutory['socso_wages'], $payslip->statutory['wages']]);
    }

    public function test_a_bonus_is_taxed_once_and_kept_out_of_socso(): void
    {
        $employee = $this->employee('4000.00');
        $january = $this->pay($this->makeRun('2026-01-01'), $employee)->statutory;

        $run = $this->makeRun('2026-02-01');
        $run->entries()->create(['employee_id' => $employee->id, 'kind' => 'bonus', 'amount' => '4000.00']);
        $february = $this->pay($run, $employee)->statutory;

        $this->assertSame([$january['socso_employee'], $january['eis_employee']], [$february['socso_employee'], $february['eis_employee']]);
        $this->assertSame([88000, 104000], [$february['epf_employee'], $february['epf_employer']]);
        // March goes back to the normal tax.
        $march = $this->pay($this->makeRun('2026-03-01'), $employee)->statutory;
        $this->assertLessThanOrEqual(5, abs($march['pcb'] - $january['pcb']));

        // The same bonus in its own one-off run takes the same deductions in total.
        $run->entries()->delete();
        $salary = $this->pay($run, $employee)->statutory;
        $bonusRun = $this->makeRun('2026-02-01', frequency: 'one_off');
        $bonusRun->entries()->create(['employee_id' => $employee->id, 'kind' => 'bonus', 'amount' => '4000.00']);
        $bonus = $this->pay($bonusRun, $employee);
        $this->assertSame('0.00', $bonus->basic_salary);
        foreach (['epf_employee', 'epf_employer', 'socso_employee', 'eis_employee', 'pcb'] as $key) {
            $this->assertSame($february[$key], $salary[$key] + $bonus->statutory[$key], $key);
        }

        PayrollRun::query()->update(['status' => 'completed', 'pay_date' => '2026-03-31']);
        $figures = EaForm::figures($employee, 2026);
        $this->assertSame([1200000, 400000, 0, 1600000], [$figures['salary'], $figures['bonus'], $figures['allowances'], $figures['gross']]);
    }

    /**
     * Someone who joined payroll in October with nine months elsewhere pays what they would have paid all year.
     */
    public function test_opening_balances_count_towards_the_years_tax(): void
    {
        $allYear = $this->employee('8000.00');
        $moved = $this->employee('8000.00', ['date_of_joining' => '2026-10-01']);
        for ($month = 1; $month <= 9; $month++) {
            $this->makeRun(sprintf('2026-%02d-01', $month))->process();
        }
        $statutory = Payslip::query()->where('employee_id', $allYear->id)->get()->pluck('statutory');
        $this->actingAs($this->userWithRole())->put(route('hr.employee-salaries.opening', EmployeeSalary::query()->where('employee_id', $moved->id)->firstOrFail()), [
            'year' => 2026, 'previous_employer' => true, 'gross' => '72000.00', 'zakat' => '0',
            'epf' => (string) ($statutory->sum('epf_employee') / 100), 'pcb' => (string) ($statutory->sum('pcb') / 100),
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, EmployeeTaxOpening::query()->count());

        $run = $this->makeRun('2026-10-01');
        $this->assertSame($this->pay($run, $allYear)->statutory['pcb'], $this->pay($run, $moved)->statutory['pcb']);
    }

    public function test_cancelled_runs_do_not_count_towards_the_years_tax(): void
    {
        $employee = $this->employee('8000.00');
        $january = $this->pay($this->makeRun('2026-01-01'), $employee)->statutory['pcb'];
        $cancelled = $this->makeRun('2026-01-01');
        $cancelled->process();
        $cancelled->forceFill(['status' => 'cancelled'])->save();

        $this->assertSame($january, $this->pay($this->makeRun('2026-02-01'), $employee)->statutory['pcb']);
    }

    public function test_a_period_cannot_be_paid_twice_and_negative_pay_cannot_be_completed(): void
    {
        $employee = $this->employee('3000.00');
        $first = $this->makeRun('2026-07-01');
        $second = $this->makeRun('2026-07-15', '2026-08-14');
        $this->actingAs($this->userWithRole());

        $this->post(route('hr.payroll-runs.process', $first))->assertSessionHas('inertia.flash_data.toast.type', 'success');
        $this->post(route('hr.payroll-runs.process', $second))->assertSessionHas('inertia.flash_data.toast.type', 'error');
        $this->assertSame(0, $second->payslips()->count());

        $this->post(route('hr.payroll-runs.entries.store', $first), ['employee_id' => $employee->id, 'kind' => 'deduction', 'amount' => '5000'])->assertSessionHasNoErrors();
        $this->post(route('hr.payroll-runs.process', $first));
        $this->post(route('hr.payroll-runs.complete', $first))->assertSessionHas('inertia.flash_data.toast.type', 'error');
        $this->assertSame('draft', $first->fresh()->status);

        $this->delete(route('hr.payroll-runs.entries.destroy', [$first, $first->entries()->firstOrFail()]));
        $this->post(route('hr.payroll-runs.process', $first));
        $this->post(route('hr.payroll-runs.complete', $first));
        $this->assertSame('completed', $first->fresh()->status);
        $this->post(route('hr.payroll-runs.entries.store', $first), ['employee_id' => $employee->id, 'kind' => 'bonus', 'amount' => '1'])
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');
        $this->assertSame(0, $first->entries()->count());
    }

    /**
     * A travel allowance outside EPF and SOCSO but taxed, and a component outside all three.
     */
    public function test_component_flags_are_separate(): void
    {
        $employee = $this->employee('3000.00');
        $salary = EmployeeSalary::query()->where('employee_id', $employee->id)->firstOrFail();
        $salary->components()->attach([
            SalaryComponent::factory()->create(['default_amount' => '200.00', 'is_taxable' => true])->id,
            SalaryComponent::factory()->create(['default_amount' => '100.00'])->id,
        ]);

        $statutory = $this->pay($this->makeRun('2026-07-01'), $employee)->statutory;
        $this->assertSame([320000, 300000, 300000], [$statutory['wages'], $statutory['epf_wages'], $statutory['socso_wages']]);
    }

    /**
     * A bonus run completed before the month's monthly run: deductions still add up to one month's.
     */
    public function test_a_bonus_run_paid_before_the_monthly_run_counts(): void
    {
        $employee = $this->employee('6000.00', ['zakat_monthly' => '100.00', 'cp38_monthly' => '200.00', 'cp38_until' => '2026-12-31']);
        $run = $this->makeRun('2026-12-01');
        $run->entries()->create(['employee_id' => $employee->id, 'kind' => 'bonus', 'amount' => '12000.00']);
        $expected = $this->pay($run, $employee)->statutory;
        $run->delete();

        $bonusRun = $this->makeRun('2026-12-10', '2026-12-10', 'one_off');
        $bonusRun->entries()->create(['employee_id' => $employee->id, 'kind' => 'bonus', 'amount' => '12000.00']);
        $bonus = $this->pay($bonusRun, $employee)->statutory;
        $bonusRun->forceFill(['status' => 'completed'])->save();
        $salary = $this->pay($this->makeRun('2026-12-01'), $employee)->statutory;

        foreach (['epf_employee', 'epf_employer', 'socso_employee', 'socso_employer', 'skbbk', 'eis_employee', 'pcb', 'zakat', 'cp38'] as $key) {
            $this->assertSame($expected[$key], $bonus[$key] + $salary[$key], $key);
        }
    }

    public function test_a_whole_month_away_without_pay_is_paid_nothing(): void
    {
        $onLeave = $this->employee('3100.00');
        $absent = $this->employee('3100.00');
        LeaveApplication::factory()->create(['employee_id' => $onLeave->id, 'leave_type_id' => LeaveType::factory()->create(['is_paid' => false])->id, 'start_date' => '2026-07-01', 'end_date' => '2026-07-31', 'total_days' => 23, 'status' => 'approved']);
        for ($day = now()->parse('2026-07-01'); $day->month === 7; $day = $day->addDay()) {
            if ($day->isWeekday()) {
                AttendanceRecord::factory()->create(['employee_id' => $absent->id, 'date' => $day->toDateString(), 'status' => 'absent', 'total_hours' => 0, 'overtime_hours' => 0]);
            }
        }
        $run = $this->makeRun('2026-07-01');
        $this->actingAs($this->userWithRole())->post(route('hr.payroll-runs.entries.attendance', $run));

        $this->assertSame('0.00', $this->pay($run, $onLeave)->gross_pay);
        $this->assertSame('0.00', $this->pay($run, $absent)->gross_pay);
    }

    /**
     * Dismissed on the 10th while serving notice to the 31st; absent marks after the last day take nothing off.
     */
    public function test_the_earlier_last_day_counts_and_later_absences_do_not(): void
    {
        $employee = $this->employee('3100.00', ['employee_status' => 'terminated']);
        Resignation::factory()->create(['employee_id' => $employee->id, 'last_working_day' => '2026-07-31', 'status' => 'approved']);
        Termination::factory()->create(['employee_id' => $employee->id, 'termination_date' => '2026-07-10', 'status' => 'completed']);
        AttendanceRecord::factory()->create(['employee_id' => $employee->id, 'date' => '2026-07-13', 'status' => 'absent', 'total_hours' => 0, 'overtime_hours' => 0]);
        $run = $this->makeRun('2026-07-01');
        $this->actingAs($this->userWithRole())->post(route('hr.payroll-runs.entries.attendance', $run));

        $this->assertSame('1000.00', $this->pay($run, $employee)->gross_pay);
    }

    public function test_a_run_changed_after_processing_must_be_processed_again(): void
    {
        $employee = $this->employee('3000.00');
        $run = $this->makeRun('2026-07-01');
        $this->actingAs($this->userWithRole());
        $complete = fn () => $this->post(route('hr.payroll-runs.complete', $run))->getSession()->get('inertia.flash_data.toast.type');

        $this->post(route('hr.payroll-runs.process', $run));
        $run->entries()->create(['employee_id' => $employee->id, 'kind' => 'bonus', 'amount' => '1000.00']);
        $this->assertSame('error', $complete());

        // New dates drop the old month's payslips.
        $this->post(route('hr.payroll-runs.process', $run));
        $this->put(route('hr.payroll-runs.update', $run), ['title' => 'August', 'payroll_frequency' => 'monthly', 'pay_period_start' => '2026-08-01', 'pay_period_end' => '2026-08-31', 'pay_date' => '2026-08-31']);
        $this->assertSame([0, 0], [$run->payslips()->count(), $run->fresh()->employee_count]);

        $this->post(route('hr.payroll-runs.process', $run));
        $this->assertSame('success', $complete());

        // Half a month cannot be a monthly run.
        $half = $this->makeRun('2026-09-01', '2026-09-15');
        $this->post(route('hr.payroll-runs.process', $half));
        $this->assertSame(0, $half->payslips()->count());
    }

    public function test_zakat_and_cp38_stop_at_the_pay_available(): void
    {
        $employee = $this->employee('3000.00', ['zakat_monthly' => '50.00', 'cp38_monthly' => '500.00', 'cp38_until' => '2026-12-31']);
        $run = $this->makeRun('2026-07-01', frequency: 'one_off');
        $run->entries()->create(['employee_id' => $employee->id, 'kind' => 'bonus', 'amount' => '200.00']);

        // RM200 less RM22 EPF leaves RM178: RM50 zakat, RM128 of the CP38 and RM372 for the month's next run.
        $payslip = $this->pay($run, $employee);
        $this->assertSame(['0.00', 5000, 12800, 37200], [$payslip->net_pay, $payslip->statutory['zakat'], $payslip->statutory['cp38'], $payslip->statutory['short']]);
        $this->assertStringContainsString('RM372.00', $run->notices()[0]['reason']);
    }

    public function test_the_perkeso_file_adds_up_the_months_runs(): void
    {
        Setting::put(['employerSocsoCode' => 'E1300001111G']);
        $employee = $this->employee('5000.00', ['id_number' => '900501-14-5678']);
        $this->pay($this->makeRun('2026-09-01', '2026-09-15', 'biweekly'), $employee);
        PayrollRun::query()->update(['status' => 'completed']);
        $second = $this->makeRun('2026-09-16', '2026-09-30', 'biweekly');
        $this->pay($second, $employee);

        $lines = explode("\r\n", rtrim(PerkesoFile::contents($second)));
        $this->assertCount(1, $lines);
        // RM5,000: SOCSO 86.65 / 24.75, EIS 9.90 each, Lindung 24 Jam 37.15.
        $this->assertStringContainsString('092026        500000  8665  2475  0990  0990  3715', $lines[0]);
    }

    /**
     * LHDN counts overtime and commission paid every month as normal pay, and irregular commission as additional pay.
     */
    public function test_overtime_and_monthly_commission_are_taxed_as_normal_pay(): void
    {
        $tax = function (string $kind): int {
            $employee = $this->employee('6000.00');
            $run = $this->makeRun('2026-01-01');
            $run->entries()->create(['employee_id' => $employee->id, 'kind' => $kind, 'amount' => '1000.00']);

            return $this->pay($run, $employee)->statutory['pcb'];
        };

        $this->assertSame(32420, $tax('overtime'));
        $this->assertSame($this->pay($this->makeRun('2026-01-01'), $this->employee('7000.00'))->statutory['pcb'], $tax('commission_monthly'));
        $this->assertNotSame($tax('commission_monthly'), $tax('commission'));
    }

    public function test_a_single_employee_with_children_gets_the_child_relief(): void
    {
        $this->assertSame(45085, $this->pay($this->makeRun('2026-01-01'), $this->employee('8000.00', ['tax_children' => 2]))->statutory['pcb']);
    }

    public function test_a_week_without_a_paid_day_pays_exactly_nothing(): void
    {
        $employee = $this->employee('5900.00');
        $type = LeaveType::factory()->create(['is_paid' => false]);
        LeaveApplication::factory()->create(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'start_date' => '2027-04-23', 'end_date' => '2027-04-29', 'status' => 'approved']);

        $this->assertSame('0.00', $this->pay($this->makeRun('2027-04-23', '2027-04-29', 'weekly'), $employee)->gross_pay);
    }

    /**
     * RM4,960 is paid at 13%; a later RM100 allowance takes the month over RM5,000, so the month's employer EPF is RM612.
     */
    public function test_later_pay_over_rm5000_lowers_the_months_employer_epf(): void
    {
        $employee = $this->employee('4960.00');
        $monthly = $this->makeRun('2026-01-01');
        $first = $this->pay($monthly, $employee)->statutory['epf_employer'];
        $monthly->forceFill(['status' => 'completed'])->save();
        $extra = $this->makeRun('2026-01-31', '2026-01-31', 'one_off');
        $extra->entries()->create(['employee_id' => $employee->id, 'kind' => 'allowance', 'amount' => '100.00']);

        $this->assertSame(64500, $first);
        $this->assertSame(61200, $first + $this->pay($extra, $employee)->statutory['epf_employer']);
    }
}
