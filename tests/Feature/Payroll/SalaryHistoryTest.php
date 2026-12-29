<?php

namespace Tests\Feature\Payroll;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\LeaveApplication;
use App\Models\LeaveType;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryComponent;
use App\Models\Termination;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Salaries with a start date: which one each run pays, rises inside a period, and what a backdated one leaves owing.
 */
class SalaryHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-10 09:00:00');
        $this->actingAs($this->userWithRole('hr'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function salary(string $basic, array $attributes = []): EmployeeSalary
    {
        $employee = Employee::factory()->create(['date_of_birth' => '1990-05-01', 'id_type' => 'mykad', 'marital_status' => 'single', 'date_of_joining' => '2020-01-01', ...$attributes]);

        return EmployeeSalary::factory()->create(['employee_id' => $employee->id, 'basic_salary' => $basic])->refresh();
    }

    /**
     * @param  list<int>  $components
     */
    private function rise(EmployeeSalary $salary, string $from, string $basic, array $components = []): EmployeeSalary
    {
        $this->post(route('hr.employee-salaries.change', $salary), ['effective_from' => $from, 'basic_salary' => $basic, 'component_ids' => $components])
            ->assertSessionHasNoErrors();

        return EmployeeSalary::query()->where('employee_id', $salary->employee_id)->whereDate('effective_from', $from)->firstOrFail();
    }

    private function makeRun(string $start, ?string $end = null, string $frequency = 'monthly'): PayrollRun
    {
        $date = now()->parse($start);

        return PayrollRun::factory()->create([
            'title' => $date->format('F Y'), 'payroll_frequency' => $frequency, 'pay_period_start' => $start,
            'pay_period_end' => $end ?? $date->endOfMonth()->toDateString(), 'pay_date' => $start,
        ]);
    }

    private function pay(PayrollRun $run, EmployeeSalary $salary): Payslip
    {
        $run->process();

        return $run->payslips()->where('employee_id', $salary->employee_id)->firstOrFail();
    }

    private function complete(PayrollRun $run): void
    {
        $run->process();
        $this->post(route('hr.payroll-runs.complete', $run))->assertSessionHas('inertia.flash_data.toast.type', 'success');
        $this->travel(1)->minutes();
    }

    private function toast(): string
    {
        return session('inertia.flash_data.toast.message');
    }

    /**
     * @return list<string>
     */
    private function reasons(PayrollRun $run): array
    {
        return array_column($run->notices(), 'reason');
    }

    public function test_a_rise_on_the_first_of_a_month_pays_the_new_salary_from_that_month(): void
    {
        $salary = $this->salary('3000.00');
        $this->rise($salary, '2026-07-01', '3500.00');

        $this->assertSame('3000.00', $this->pay($this->makeRun('2026-06-01'), $salary)->basic_salary);
        $this->assertSame('3500.00', $this->pay($this->makeRun('2026-07-01'), $salary)->basic_salary);
        $this->assertSame('3500.00', $this->pay($this->makeRun('2026-08-01'), $salary)->basic_salary);
        $this->assertSame('3000.00', $salary->fresh()?->basic_salary);
    }

    /**
     * RM3,000 for 14 of July's 31 days and RM3,500 for 17: RM1,354.84 + RM1,919.35 (3,274.1935...).
     */
    public function test_a_rise_in_the_middle_of_a_month_pays_each_part_by_calendar_days(): void
    {
        $housing = SalaryComponent::factory()->percentage('10.00')->create();
        $phone = SalaryComponent::factory()->create(['default_amount' => '310.00']);
        $loan = SalaryComponent::factory()->deduction()->create(['default_amount' => '100.00']);
        $salary = $this->salary('3000.00');
        $salary->components()->sync([$housing->id, $loan->id]);
        $this->rise($salary, '2026-07-15', '3500.00', [$housing->id, $phone->id, $loan->id]);
        $run = $this->makeRun('2026-07-01');

        $payslip = $this->pay($run, $salary);
        $this->assertSame('3274.19', $payslip->basic_salary);
        // The components follow the salary they belong to; one on both is paid in full.
        $this->assertSame([[$housing->name, '327.42'], [$phone->name, '170.00']], array_map(array_values(...), $payslip->earnings));
        $this->assertContains(['name' => $loan->name, 'amount' => '100.00'], $payslip->deductions);

        $this->get(route('hr.employee-salaries.payroll', $salary))->assertInertia(fn ($page) => $page->where('basicParts', [
            ['from' => '2026-07-01', 'to' => '2026-07-14', 'days' => 14, 'monthly' => 300000, 'amount' => 135484],
            ['from' => '2026-07-15', 'to' => '2026-07-31', 'days' => 17, 'monthly' => 350000, 'amount' => 191935],
        ]));
    }

    /**
     * Whatever day the salary "changes" to the same amount, the parts add up to the whole month.
     */
    public function test_parts_of_a_month_add_up_exactly(): void
    {
        $salary = $this->salary('3333.33');
        $change = $this->rise($salary, '2026-07-02', '3333.33');

        foreach (range(2, 31) as $day) {
            $change->update(['effective_from' => sprintf('2026-07-%02d', $day)]);
            $run = $this->makeRun('2026-07-01');
            $parts = $run->basicParts($salary->fresh() ?? $salary);

            $this->assertCount(2, $parts);
            $this->assertSame([333333, '3333.33'], [array_sum(array_column($parts, 'amount')), $this->pay($run, $salary)->basic_salary]);
        }
    }

    public function test_reprocessing_an_old_month_uses_the_salary_of_that_month(): void
    {
        $salary = $this->salary('3000.00');
        $run = $this->makeRun('2026-05-01');
        $before = $this->pay($run, $salary);
        $this->rise($salary, '2026-06-01', '4000.00');

        $this->assertFalse($run->isOutOfDate());
        $this->assertSame([$before->basic_salary, $before->net_pay], [$this->pay($run, $salary)->basic_salary, $this->pay($run, $salary)->net_pay]);
        $this->assertSame('4000.00', $this->pay($this->makeRun('2026-06-01'), $salary)->basic_salary);
    }

    public function test_a_processed_run_notices_a_salary_change_in_its_period(): void
    {
        $salary = $this->salary('3000.00');
        $run = $this->makeRun('2026-06-01');
        $run->process();
        $change = $this->rise($salary, '2026-07-01', '3500.00');
        $this->assertFalse($run->isOutOfDate());

        $this->put(route('hr.employee-salaries.update', $change), ['employee_id' => $salary->employee_id, 'effective_from' => '2026-06-20', 'basic_salary' => '3500.00'])->assertSessionHasNoErrors();
        $this->assertTrue($run->isOutOfDate());
        $this->post(route('hr.payroll-runs.complete', $run))->assertSessionHas('inertia.flash_data.toast.type', 'error');
        $this->assertSame('draft', $run->fresh()?->status);
    }

    /**
     * April and May were completed at RM3,000; RM3,500 from 16 April is entered in June. April owes 15 of 30 days of
     * the RM500, May all of it.
     */
    public function test_a_backdated_rise_shows_the_arrears_and_pays_nothing_by_itself(): void
    {
        $salary = $this->salary('3000.00');
        $other = $this->salary('5000.00');
        $this->complete($this->makeRun('2026-04-01'));
        $this->complete($this->makeRun('2026-05-01'));

        $this->rise($salary, '2026-04-16', '3500.00');
        $this->assertStringContainsString('RM750.00 of arrears is owed: April 2026 RM250.00, May 2026 RM500.00.', $this->toast());

        $june = $this->makeRun('2026-06-01');
        $this->assertSame('3500.00', $this->pay($june, $salary)->gross_pay);
        $this->assertCount(1, $june->notices());
        $this->assertSame($salary->employee_id, $june->notices()[0]['employee_id']);
        $this->assertStringContainsString('RM750.00 of arrears is owed', $this->reasons($june)[0]);

        // What HR adds counts against it.
        $this->travel(1)->minutes();
        $june->entries()->create(['employee_id' => $salary->employee_id, 'kind' => 'arrears', 'amount' => '250.00']);
        $this->assertStringContainsString('RM500.00 of arrears is owed', $this->reasons($june)[0]);
        $this->assertStringContainsString('RM250.00 of arrears already added is taken off.', $this->reasons($june)[0]);
        $june->entries()->create(['employee_id' => $salary->employee_id, 'kind' => 'arrears', 'amount' => '500.00']);
        $this->assertSame([], $this->reasons($june));
        $this->assertSame('4250.00', $this->pay($june, $salary)->gross_pay);
        $this->assertSame('5000.00', $this->pay($june, $other)->gross_pay);
    }

    /**
     * A salary entered before the run was completed, or a pay cut entered after it.
     */
    public function test_arrears_only_count_changes_that_came_too_late(): void
    {
        $salary = $this->salary('3000.00');
        $this->rise($salary, '2026-05-01', '3500.00');
        $this->travel(1)->minutes();
        $this->complete($this->makeRun('2026-05-01'));
        $june = $this->makeRun('2026-06-01');
        $june->process();
        $this->assertSame([], $june->notices());

        // Correcting the salary that May paid.
        $this->rise($salary, '2026-05-01', '3400.00');
        $this->assertSame(2, EmployeeSalary::query()->where('employee_id', $salary->employee_id)->count());
        $this->assertStringContainsString('RM100.00 too much was paid: May 2026 -RM100.00.', $this->toast());
    }

    /**
     * Two hours of overtime on Friday 15 May: RM2,600 ÷ 26 ÷ 8 × 1.5 × 2 = RM37.50, at RM3,120 RM45.00.
     */
    public function test_arrears_include_overtime_taken_from_attendance(): void
    {
        $salary = $this->salary('2600.00');
        AttendanceRecord::factory()->create(['employee_id' => $salary->employee_id, 'date' => '2026-05-15', 'status' => 'present', 'total_hours' => 10, 'overtime_hours' => 2]);
        $run = $this->makeRun('2026-05-01');
        $this->post(route('hr.payroll-runs.entries.attendance', $run));
        $this->complete($run);

        $this->rise($salary, '2026-05-01', '3120.00');
        $this->assertStringContainsString('RM527.50 of arrears is owed', $this->toast());

        // Attendance that has changed since cannot be compared line by line.
        AttendanceRecord::query()->update(['overtime_hours' => 3]);
        $june = $this->makeRun('2026-06-01');
        $june->process();
        $this->assertStringContainsString('RM520.00 of arrears is owed', $this->reasons($june)[0]);
        $this->assertStringContainsString('Overtime or absence from attendance is not included', $this->reasons($june)[0]);
    }

    public function test_a_future_rise_waits_for_its_start_date(): void
    {
        $user = $this->userWithRole('employee');
        $salary = $this->salary('3000.00', ['user_id' => $user->id]);
        $this->rise($salary, '2026-08-01', '3500.00');
        $this->assertStringContainsString('01/08/2026', $this->toast());

        $list = fn () => $this->get(route('hr.employee-salaries.index'));
        $list()->assertInertia(fn ($page) => $page->has('employeeSalaries.data', 1)->where('statusCounts.all', 1)
            ->where('employeeSalaries.data.0.basic_salary', '3000.00')
            ->where('employeeSalaries.data.0.history', fn ($history) => $history->pluck('basic_salary')->all() === ['3500.00', '3000.00']));
        $this->assertSame('3000.00', $this->pay($this->makeRun('2026-06-01'), $salary)->basic_salary);

        // The employee does not see it yet.
        $hr = auth()->user();
        $this->actingAs($user);
        $list()->assertInertia(fn ($page) => $page->has('employeeSalaries.data.0.history', 1));

        $this->travelTo('2026-08-01 08:00:00');
        $this->actingAs($hr);
        $list()->assertInertia(fn ($page) => $page->has('employeeSalaries.data', 1)->where('employeeSalaries.data.0.basic_salary', '3500.00'));
        $this->assertSame('3500.00', $this->pay($this->makeRun('2026-08-01'), $salary)->basic_salary);
    }

    /**
     * Joined on the 6th, rise on the 16th, left on the 25th: 10 days at RM3,100 and 10 at RM3,410, over 31 days.
     */
    public function test_a_joiner_and_leaver_in_the_month_of_a_rise(): void
    {
        $joiner = $this->salary('3100.00', ['date_of_joining' => '2026-07-06']);
        $leaver = $this->salary('3100.00', ['employee_status' => 'terminated']);
        $both = $this->salary('3100.00', ['date_of_joining' => '2026-07-06', 'employee_status' => 'terminated']);
        $goneBefore = $this->salary('3100.00', ['employee_status' => 'terminated']);
        $joinedAfter = $this->salary('3100.00', ['date_of_joining' => '2026-07-20']);
        foreach ([[$leaver, '2026-07-25'], [$both, '2026-07-25'], [$goneBefore, '2026-07-10']] as [$salary, $lastDay]) {
            Termination::factory()->create(['employee_id' => $salary->employee_id, 'termination_date' => $lastDay, 'status' => 'completed']);
        }
        $allowance = SalaryComponent::factory()->create(['default_amount' => '310.00']);
        $loan = SalaryComponent::factory()->deduction()->create(['default_amount' => '100.00']);
        foreach ([$joiner, $leaver, $both, $goneBefore, $joinedAfter] as $salary) {
            $this->rise($salary, '2026-07-16', '3410.00', [$allowance->id, $loan->id]);
        }
        $run = $this->makeRun('2026-07-01');

        // 10 × 100 + 16 × 110; 15 × 100 + 10 × 110; 10 × 100 + 10 × 110; 10 × 100; 12 × 110.
        $this->assertSame(['2760.00', '2600.00', '2100.00', '1000.00', '1320.00'], array_map(fn ($salary) => $this->pay($run, $salary)->basic_salary, [$joiner, $leaver, $both, $goneBefore, $joinedAfter]));
        // The rise's allowance for its own days; nothing of it for someone who had already left.
        $this->assertSame('100.00', $this->pay($run, $both)->total_earnings);
        $this->assertSame([], $this->pay($run, $goneBefore)->earnings);
        $this->assertNotContains($loan->name, array_column($this->pay($run, $goneBefore)->deductions, 'name'));
        $this->assertContains(['name' => $loan->name, 'amount' => '100.00'], $this->pay($run, $joinedAfter)->deductions);
    }

    /**
     * RM5,000 to 16 September and RM5,333.33 from the 17th, in the middle of a week. By the 21st that is
     * (16 × 5,000 + 5 × 5,333.33) ÷ 30 = RM3,555.56, less the RM2,333.33 of the first two weeks.
     */
    public function test_weekly_runs_across_a_rise_add_up_to_the_month(): void
    {
        $salary = $this->salary('5000.00');
        $this->rise($salary, '2026-09-17', '5333.33');
        $month = $this->pay($this->makeRun('2026-09-01'), $salary)->basic_salary;
        PayrollRun::query()->delete();

        $weeks = array_map(fn (array $week) => $this->pay($this->makeRun($week[0], $week[1], 'weekly'), $salary)->basic_salary,
            [['2026-09-01', '2026-09-07'], ['2026-09-08', '2026-09-14'], ['2026-09-15', '2026-09-21'], ['2026-09-22', '2026-09-30']]);

        $this->assertSame('5155.55', $month);
        $this->assertSame(['1166.67', '1166.66', '1222.23', '1599.99'], $weeks);
        $this->assertSame(515555, (int) round(array_sum(array_map(floatval(...), $weeks)) * 100));
    }

    /**
     * RM2,600 (RM12.50 an hour) to 14 July, RM3,120 (RM15.00) from the 15th, two hours over on each side. Absent on
     * the 16th: RM3,120 ÷ 31.
     */
    public function test_overtime_uses_the_rate_in_force_on_the_day(): void
    {
        $salary = $this->salary('2600.00');
        foreach (['2026-07-14', '2026-07-15'] as $date) {
            AttendanceRecord::factory()->create(['employee_id' => $salary->employee_id, 'date' => $date, 'status' => 'present', 'total_hours' => 10, 'overtime_hours' => 2]);
        }
        AttendanceRecord::factory()->create(['employee_id' => $salary->employee_id, 'date' => '2026-07-16', 'status' => 'absent', 'total_hours' => 0, 'overtime_hours' => 0]);
        $run = $this->makeRun('2026-07-01');
        $this->post(route('hr.payroll-runs.entries.attendance', $run));
        $entries = fn () => $run->entries()->orderBy('id')->get()->map(fn ($entry) => [$entry->kind, $entry->quantity, $entry->amount])->all();
        $this->assertSame([['absence', '1.00', '83.87'], ['overtime', '4.00', '75.00']], $entries());
        $run->process();
        $this->travel(1)->minutes();

        // The lines were taken at the old rate: say so until they are taken again.
        $this->rise($salary, '2026-07-15', '3120.00');
        $run->process();
        $this->assertStringContainsString('get it from attendance again', $this->reasons($run)[0]);
        $this->post(route('hr.payroll-runs.entries.attendance', $run));
        $this->assertSame([['absence', '1.00', '100.65'], ['overtime', '4.00', '82.50']], $entries());
        $this->assertSame([], $this->reasons($run));

        // Above RM4,000 the contract decides, from the day it applies.
        $this->rise($salary, '2026-07-15', '4100.00');
        $this->post(route('hr.payroll-runs.entries.attendance', $run))
            ->assertSessionHas('inertia.flash_data.toast.message', fn ($message) => str_contains($message, 'RM4,000'));
        $this->assertSame(['overtime', '2.00', '37.50'], $entries()[1]);
    }

    /**
     * Unpaid from 14 to 15 July, a day on each side of the rise; and a whole month away pays nothing.
     */
    public function test_unpaid_leave_is_taken_off_at_the_salary_of_the_day(): void
    {
        $salary = $this->salary('3100.00');
        $away = $this->salary('3333.33');
        $type = LeaveType::factory()->create(['is_paid' => false]);
        foreach ([[$salary, '2026-07-14', '2026-07-15'], [$away, '2026-07-01', '2026-07-31']] as [$person, $start, $end]) {
            LeaveApplication::factory()->create(['employee_id' => $person->employee_id, 'leave_type_id' => $type->id, 'start_date' => $start, 'end_date' => $end, 'status' => 'approved']);
            $this->rise($person, '2026-07-15', '3410.00');
        }
        $run = $this->makeRun('2026-07-01');

        $this->assertContains(['name' => 'Unpaid leave (2 days)', 'amount' => '-210.00'], $this->pay($run, $salary)->earnings);
        $this->assertSame('0.00', $this->pay($run, $away)->gross_pay);
    }

    public function test_a_salary_a_completed_run_paid_stays_on_record(): void
    {
        $allowance = SalaryComponent::factory()->create();
        $first = $this->salary('3000.00');
        $edit = fn (EmployeeSalary $salary, array $data) => $this->put(route('hr.employee-salaries.update', $salary), ['employee_id' => $salary->employee_id, 'basic_salary' => $salary->basic_salary, ...$data]);
        $edit($first, ['basic_salary' => '3100.00'])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        $this->complete($this->makeRun('2026-05-01'));

        $first->refresh();
        $edit($first, ['basic_salary' => '4000.00'])->assertSessionHasErrors('basic_salary');
        $edit($first, ['component_ids' => [$allowance->id]])->assertSessionHasErrors('basic_salary');
        $edit($first, ['basic_salary' => '3100', 'notes' => 'Checked', 'is_active' => true])->assertSessionHasNoErrors();
        $this->assertSame(['3100.00', 'Checked'], [$first->fresh()?->basic_salary, $first->fresh()?->notes]);

        // A change no run has paid can be corrected or taken back; the first salary cannot.
        $change = $this->rise($first, '2026-06-01', '3500.00');
        $second = $this->rise($first, '2026-07-01', '3600.00');
        $edit($second, ['effective_from' => '2026-06-01'])->assertSessionHasErrors('effective_from');
        $edit($second, ['effective_from' => '2026-07-10'])->assertSessionHasNoErrors();
        $this->delete(route('hr.employee-salaries.destroy-change', $second));
        $this->assertModelMissing($second);
        $this->delete(route('hr.employee-salaries.destroy-change', $first))->assertSessionHas('inertia.flash_data.toast.type', 'error');
        $this->travel(1)->minutes();
        $this->complete($this->makeRun('2026-06-01'));
        $this->delete(route('hr.employee-salaries.destroy-change', $change))->assertSessionHas('inertia.flash_data.toast.type', 'error');
        $this->assertModelExists($change);
    }

    public function test_status_and_deleting_apply_to_the_whole_history(): void
    {
        $salary = $this->salary('3000.00');
        $change = $this->rise($salary, '2026-06-01', '3500.00');

        $this->put(route('hr.employee-salaries.toggle-status', $change));
        $this->assertSame(0, EmployeeSalary::query()->where('is_active', true)->count());
        $this->put(route('hr.employee-salaries.update', $change), ['employee_id' => $salary->employee_id, 'effective_from' => '2026-06-01', 'basic_salary' => '3500.00', 'is_active' => true])->assertSessionHasNoErrors();
        $this->assertSame(2, EmployeeSalary::query()->where('is_active', true)->count());
        $this->post(route('hr.employee-salaries.store'), ['employee_id' => $salary->employee_id, 'basic_salary' => '1'])->assertSessionHasErrors('employee_id');

        $this->delete(route('hr.employee-salaries.destroy', $change));
        $this->assertSame(0, EmployeeSalary::query()->count());
    }

    public function test_employees_cannot_change_salaries(): void
    {
        $user = $this->userWithRole('employee');
        $salary = $this->salary('3000.00', ['user_id' => $user->id]);
        $change = $this->rise($salary, '2026-06-01', '3500.00');

        $this->actingAs($user);
        $this->post(route('hr.employee-salaries.change', $salary), ['effective_from' => '2026-06-05', 'basic_salary' => '9000'])->assertForbidden();
        $this->delete(route('hr.employee-salaries.destroy-change', $change))->assertForbidden();
        $this->assertSame(2, EmployeeSalary::query()->count());
    }

    /**
     * The full-month salary counts, not the part of a month someone was paid; nothing is blocked.
     */
    public function test_a_basic_salary_under_the_minimum_wage_is_a_warning(): void
    {
        $low = $this->salary('1699.99');
        $this->salary('1700.00', ['date_of_joining' => '2026-06-20']);
        $raised = $this->salary('1500.00');
        $this->rise($raised, '2026-06-01', '1800.00');
        $run = $this->makeRun('2026-06-01');
        $run->process();

        $this->assertSame([$low->employee_id], array_column($run->notices(), 'employee_id'));
        $this->assertStringContainsString('Basic salary of RM1,699.99 a month is under the minimum wage of RM1,700.00.', $this->reasons($run)[0]);
        $this->complete($run);
    }

    /**
     * Down keeps the salary in force today, up again leaves it without a start date, and components stay attached.
     */
    public function test_the_migration_runs_down_and_up(): void
    {
        $salary = $this->salary('3000.00');
        $single = $this->salary('2000.00');
        $component = SalaryComponent::factory()->create();
        $single->components()->attach($component);
        $this->rise($salary, '2026-05-01', '3500.00', [$component->id]);
        $this->rise($salary, '2026-08-01', '4000.00');
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_29_120000_add_history_to_employee_salaries.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('employee_salaries', 'effective_from'));
        $this->assertEqualsCanonicalizing([3500, 2000], DB::table('employee_salaries')->pluck('basic_salary')->map(fn ($basic) => (int) $basic)->all());
        $this->assertSame(2, DB::table('employee_salary_component')->count());

        $migration->up();
        $this->assertSame(2, EmployeeSalary::query()->whereNull('effective_from')->count());
        $this->assertSame('3500.00', $this->pay($this->makeRun('2026-06-01'), $salary)->basic_salary);
    }
}
