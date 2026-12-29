<?php

namespace Tests\Feature\Landing;

use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Support\Money;
use App\Support\Statutory\SamplePayslip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_home_page_is_the_sales_page_only_when_a_sales_contact_is_set(): void
    {
        config(['app.sales' => ['whatsapp' => null, 'email' => null]]);
        $this->get(route('home'))->assertInertia(fn ($page) => $page->component('welcome'));

        config(['app.sales' => ['whatsapp' => '+60 12-345 6789', 'email' => null]]);
        $this->get(route('home'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('sales')
            ->where('whatsapp', '60123456789')
            ->where('email', '')
            ->where('payslip.pcb', 52840)
            ->where('payslip.net', 784030));
    }

    public function test_the_sample_payslip_is_what_a_real_run_pays(): void
    {
        $employee = Employee::factory()->create([
            'date_of_birth' => '1991-06-15', 'id_type' => 'mykad', 'citizenship' => 'citizen', 'date_of_joining' => '2020-01-01',
            'marital_status' => 'married', 'spouse_working' => false, 'tax_children' => 3, 'tax_resident' => true,
        ]);
        EmployeeSalary::factory()->create(['employee_id' => $employee->id, 'basic_salary' => '5500.00']);
        $run = PayrollRun::factory()->create(['payroll_frequency' => 'monthly', 'pay_period_start' => '2027-01-01', 'pay_period_end' => '2027-01-31']);
        $run->entries()->create(['employee_id' => $employee->id, 'kind' => 'bonus', 'amount' => '8250.00']);
        $run->process();
        $payslip = Payslip::query()->sole();

        $sample = $this->getJson(route('sample-payslip', ['salary' => 5500, 'bonus' => 8250, 'family' => 'married', 'children' => 3]))->assertOk()->json();

        $this->assertSame(Money::toCents($payslip->net_pay), $sample['net']);
        $this->assertSame($payslip->statutory['pcb'], $sample['pcb']);
        $this->assertGreaterThan(0, $sample['pcb']);
        $this->assertSame(1, Employee::query()->count());
    }

    public function test_it_refuses_figures_out_of_range(): void
    {
        $this->getJson(route('sample-payslip', ['salary' => -1, 'bonus' => 'x', 'family' => 'other', 'children' => 99]))
            ->assertJsonValidationErrors(['salary', 'bonus', 'family', 'children']);
        $this->assertSame(0, SamplePayslip::january2027(0, 0, 'single', 0)['net']);
    }
}
