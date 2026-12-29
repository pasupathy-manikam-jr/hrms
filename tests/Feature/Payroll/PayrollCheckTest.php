<?php

namespace Tests\Feature\Payroll;

use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\PayrollRun;
use App\Models\Payslip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollCheckTest extends TestCase
{
    use RefreshDatabase;

    private function employee(string $basic, ?string $maritalStatus = 'single'): Employee
    {
        $employee = Employee::factory()->create(['date_of_birth' => '1990-05-01', 'id_type' => 'mykad', 'marital_status' => $maritalStatus, 'date_of_joining' => '2020-01-01']);
        EmployeeSalary::factory()->create(['employee_id' => $employee->id, 'basic_salary' => $basic]);

        return $employee;
    }

    private function makeRun(string $start, string $end): PayrollRun
    {
        return PayrollRun::factory()->create(['payroll_frequency' => 'monthly', 'pay_period_start' => $start, 'pay_period_end' => $end]);
    }

    public function test_it_compares_january_with_the_last_payslip_and_saves_nothing(): void
    {
        $this->employee('5000.00');
        $weekly = $this->employee('1200.00', null);
        $december = $this->makeRun('2026-12-01', '2026-12-31');
        $december->process();
        $december->forceFill(['status' => 'completed'])->save();

        // RM5,000: no PCB in December, the only month paid in 2026, and RM95.00 in January.
        $this->artisan('payroll:check', ['month' => '2027-01'])
            ->expectsOutputToContain('-95.00')
            ->expectsOutputToContain('Basic salary looks too low for a month: enter the monthly amount, not a daily or weekly wage. '.$weekly->user->name)
            ->expectsOutputToContain('No marital status recorded')
            ->expectsOutputToContain('Nothing was saved.')
            ->assertSuccessful();

        $this->assertSame(1, PayrollRun::count());
        $this->assertSame(2, Payslip::count());
    }

    public function test_it_stops_when_the_month_already_has_a_run_or_is_not_a_month(): void
    {
        $this->employee('5000.00');
        $this->makeRun('2027-01-01', '2027-01-31')->process();

        $this->artisan('payroll:check', ['month' => '2027-01'])->expectsOutputToContain('already a payroll run')->assertFailed();
        $this->artisan('payroll:check', ['month' => '2027-13'])->assertFailed();
        $this->assertSame(1, PayrollRun::count());
    }
}
