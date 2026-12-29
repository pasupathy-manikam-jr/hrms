<?php

namespace Tests\Feature\Payroll;

use App\Models\Employee;
use App\Models\EmployeeBenefit;
use App\Models\EmployeeSalary;
use App\Models\EmployeeTaxClaim;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Setting;
use App\Support\Statutory\Cp8dFile;
use App\Support\Statutory\EaForm;
use App\Support\Statutory\TaxReliefs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Form TP1 / TP3 reliefs, disability reliefs and benefits in kind in the monthly tax, by LHDN's MTD specification
 * for 2027.
 */
class TaxReliefTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-15');
    }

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
            'pay_period_end' => $end ?? now()->parse($start)->endOfMonth()->toDateString(), 'pay_date' => $start,
        ]);
    }

    private function pay(PayrollRun $run, Employee $employee, bool $complete = false): Payslip
    {
        $run->process();
        $complete && $run->forceFill(['status' => 'completed'])->save();

        return $run->payslips()->where('employee_id', $employee->id)->firstOrFail();
    }

    /**
     * @return TestResponse<Response>
     */
    private function claim(Employee $employee, string $item, string $amount, ?int $month = 1, int $year = 2027): TestResponse
    {
        return $this->post(route('hr.tax-claims.store'), ['employee_id' => $employee->id, 'year' => $year, 'month' => $month, 'item' => $item, 'amount' => $amount]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function benefit(Employee $employee, array $data = []): TestResponse
    {
        return $this->post(route('hr.employee-benefits.store'), [
            'employee_id' => $employee->id, 'year' => 2027, 'kind' => 'bik', 'description' => 'Car', 'start_month' => 1, 'end_month' => 12, 'basis' => 'monthly', 'amount' => '1000', ...$data,
        ]);
    }

    /**
     * Exhibit 5, January to April 2027: RM5,500 a month, 3 children, RM300 claimed in March and in April, and an
     * RM8,250 bonus in April. Everything goes in through the screens and out through payroll runs.
     */
    public function test_lhdn_exhibit_5_with_tp1_claims_through_payroll_runs(): void
    {
        $employee = $this->employee('5500.00', ['marital_status' => 'married', 'spouse_working' => true, 'tax_children' => 3]);
        $this->actingAs($this->userWithRole('hr'));
        $tax = [];

        foreach (['2027-01-01', '2027-02-01', '2027-03-01', '2027-04-01'] as $index => $start) {
            $run = $this->makeRun($start);

            if ($index >= 2) {
                $this->claim($employee, 'lifestyle_reading', '100.00', $index + 1)->assertSessionHasNoErrors();
                $this->claim($employee, 'parents_medical', '200.00', $index + 1)->assertSessionHasNoErrors();
            }

            if ($index === 3) {
                $this->post(route('hr.payroll-runs.entries.store', $run), ['employee_id' => $employee->id, 'kind' => 'bonus', 'amount' => '8250.00'])->assertSessionHasNoErrors();
            }

            $this->post(route('hr.payroll-runs.process', $run))->assertSessionHas('inertia.flash_data.toast.type', 'success');
            $this->post(route('hr.payroll-runs.complete', $run))->assertSessionHas('inertia.flash_data.toast.type', 'success');
            $tax[] = $run->payslips()->firstOrFail()->statutory['pcb'];
        }

        $this->assertSame([9500, 9500, 9320, 66870], $tax);

        // ΣLP and LP1 are kept for audit, and are not lines of the payslip.
        $april = Payslip::query()->latest('id')->firstOrFail();
        $this->assertSame([30000, 60000], [$april->statutory['reliefs'], $april->statutory['reliefs_to_date']]);
        $this->assertStringNotContainsStringIgnoringCase('relief', (string) json_encode([$april->earnings, $april->deductions]));
    }

    /**
     * The groups and items of Form TP1 (1/2027), Exhibit 1.
     */
    public function test_yearly_limits_of_items_and_groups(): void
    {
        $employee = $this->employee('5000.00');
        $this->actingAs($this->userWithRole('hr'));

        // Vaccination has its own RM1,000 inside the RM10,000 for health.
        $this->claim($employee, 'health_vaccination', '600.00')->assertSessionHasNoErrors();
        $this->claim($employee, 'health_vaccination', '400.01', 2)->assertSessionHasErrors(['amount' => "Only RM400.00 is left of this relief's yearly limit in 2027."]);
        $this->claim($employee, 'health_vaccination', '400.00', 2)->assertSessionHasNoErrors();
        $this->claim($employee, 'health_vaccination', '0.01', 3)->assertSessionHasErrors('amount');
        $this->claim($employee, 'health_disease', '9000.01', 3)->assertSessionHasErrors('amount');
        $this->claim($employee, 'health_disease', '9000.00', 3)->assertSessionHasNoErrors();
        $this->claim($employee, 'breastfeeding', '1.00', 3)->assertSessionHasErrors('amount');

        // Another year and another employee have their own.
        $this->claim($employee, 'health_vaccination', '1000.00', 1, 2028)->assertSessionHasNoErrors();
        $this->claim($this->employee('5000.00'), 'health_vaccination', '1000.00')->assertSessionHasNoErrors();

        // One first home, in one price band.
        $this->claim($employee, 'home_loan_above', '5000.01')->assertSessionHasErrors('amount');
        $this->claim($employee, 'home_loan_above', '4000.00')->assertSessionHasNoErrors();
        $this->claim($employee, 'home_loan', '100.00')->assertSessionHasErrors('amount');

        // Zakat paid directly has no limit.
        $this->claim($employee, 'zakat', '20000.00')->assertSessionHasNoErrors();

        // Whatever is stored, PCB never counts more than the limits.
        EmployeeTaxClaim::query()->where('employee_id', $employee->id)->where('year', 2028)->update(['year' => 2027]);
        $this->assertSame((10000 + 4000) * 100, TaxReliefs::total($employee->taxClaims()->where('year', 2027)->get(), false, 0));
    }

    /**
     * The document's amounts for every group and item with its own limit, in 2026 (section C) and 2027.
     *
     * @return array<string, array{int, array<string, int|null>, list<string>}>
     */
    public static function limits(): array
    {
        $both = [
            'parents_medical' => 8000, 'parents_checkup' => 1000, 'equipment' => 6000, 'study' => 7000, 'health_disease' => 10000, 'health_vaccination' => 1000,
            'health_dental' => 1000, 'health_checkup' => 1000, 'health_learning' => 10000, 'lifestyle_reading' => 2500, 'sports_gym' => 1000, 'childcare' => 3000,
            'sspn' => 8000, 'alimony' => 4000, 'epf_voluntary' => 4000, 'life_insurance' => 3000, 'prs' => 3000, 'medical_insurance' => 4000, 'socso' => 350,
            'green' => 2500, 'home_loan' => 7000, 'home_loan_above' => 5000, 'tourism' => 1000, 'zakat' => null,
        ];

        return [
            '2026' => [2026, [...$both, 'study_upskilling' => 2000, 'breastfeeding_2026' => 1000, 'lifestyle_courses' => 2500], ['study_tvet', 'study_skills', 'breastfeeding', 'health_postnatal', 'lifestyle_pets', 'sports_footwear', 'socso_outside_work']],
            '2027' => [2027, [...$both, 'study_tvet' => 3000, 'study_skills' => 2000, 'breastfeeding' => 1000, 'health_postnatal' => 3000, 'lifestyle_pets' => 2500, 'sports_footwear' => 300, 'socso_outside_work' => 150], ['study_upskilling', 'breastfeeding_2026', 'lifestyle_courses']],
        ];
    }

    /**
     * @param  array<string, int|null>  $limits
     * @param  list<string>  $absent
     */
    #[DataProvider('limits')]
    public function test_the_items_of_each_year(int $year, array $limits, array $absent): void
    {
        $items = array_column(TaxReliefs::items($year), 'limit', 'key');

        foreach ($limits as $key => $limit) {
            $this->assertSame($limit, $items[$key], $key);
        }
        $this->assertSame([], array_intersect($absent, array_keys($items)));

        // An item of the other year is refused, and 2026 breastfeeding equipment is outside the health limit.
        $employee = $this->employee('5000.00');
        $this->actingAs($this->userWithRole('hr'));
        $this->claim($employee, $absent[0], '10.00', 12, $year)->assertSessionHasErrors('item');
        $this->claim($employee, 'health_disease', '10000.00', 12, $year)->assertSessionHasNoErrors();
        $breastfeeding = $this->claim($employee, $year === 2026 ? 'breastfeeding_2026' : 'breastfeeding', '1000.00', 12, $year);
        $year === 2026 ? $breastfeeding->assertSessionHasNoErrors() : $breastfeeding->assertSessionHasErrors('amount');
    }

    /**
     * Someone who moved here in October with RM2,000 of lifestyle claims on Form TP3 is taxed like someone who
     * claimed it here, and has RM500 left.
     */
    public function test_reliefs_claimed_with_a_previous_employer_count(): void
    {
        $moved = $this->employee('20000.00');
        $claimedHere = $this->employee('20000.00');
        $none = $this->employee('20000.00');
        $this->actingAs($this->userWithRole('hr'));

        $this->claim($moved, 'lifestyle_computer', '2000.00', null)->assertSessionHasNoErrors();
        $this->claim($moved, 'lifestyle_reading', '500.01', 10)->assertSessionHasErrors('amount');
        $this->claim($moved, 'zakat', '100.00', null)->assertSessionHasErrors('item');
        $this->claim($claimedHere, 'lifestyle_computer', '2000.00', 10)->assertSessionHasNoErrors();

        $run = $this->makeRun('2027-10-01');
        $this->assertSame($this->pay($run, $claimedHere)->statutory['pcb'], $this->pay($run, $moved)->statutory['pcb']);
        $this->assertLessThan($this->pay($run, $none)->statutory['pcb'], $this->pay($run, $moved)->statutory['pcb']);
        $this->assertSame([0, 200000], [$this->pay($run, $moved)->statutory['reliefs'], $this->pay($run, $moved)->statutory['reliefs_to_date']]);
    }

    /**
     * Section E 13(v) and (vi): no voluntary EPF on top of RM4,000 from salary; RM7,000 for someone without any.
     */
    public function test_voluntary_epf_shares_its_limit_with_epf_from_salary(): void
    {
        $claims = collect([
            new EmployeeTaxClaim(['item' => 'epf_voluntary', 'amount' => '4000.00']),
            new EmployeeTaxClaim(['item' => 'life_insurance', 'amount' => '3000.00']),
        ]);

        $this->assertSame(300000, TaxReliefs::total($claims, false, 440000));
        $this->assertSame(700000, TaxReliefs::total($claims, false, 0));

        // E 13(iv): RM200 counts in full in January.
        $employee = $this->employee('4500.00');
        $this->actingAs($this->userWithRole('hr'));
        $this->claim($employee, 'epf_voluntary', '200.00');
        $this->assertSame(20000, $this->pay($this->makeRun('2027-01-01'), $employee)->statutory['reliefs']);
    }

    public function test_alimony_is_not_claimed_with_the_spouse_relief(): void
    {
        $employee = $this->employee('8000.00', ['marital_status' => 'married', 'spouse_working' => true]);
        $this->actingAs($this->userWithRole('hr'));
        $this->claim($employee, 'alimony', '4000.00')->assertSessionHasNoErrors();
        $run = $this->makeRun('2027-01-01');
        $this->assertSame(400000, $this->pay($run, $employee)->statutory['reliefs']);

        $employee->update(['spouse_working' => false]);
        $this->assertSame(0, $this->pay($run, $employee)->statutory['reliefs']);
        $this->claim($employee, 'alimony', '1.00', 2)->assertSessionHasErrors('item');
    }

    /**
     * RM10,000 a month in January 2027, EPF RM4,000 for the year: P is 116,000 less the reliefs, so RM104,000 for a
     * single person (24% above 100,000), RM97,000 with DU (18%).
     */
    public function test_disability_reliefs(): void
    {
        $run = $this->makeRun('2027-01-01');
        $tax = fn (array $attributes) => $this->pay($run, $this->employee('10000.00', $attributes))->statutory['pcb'];

        // (4,000 × 24% + 9,100) / 12 = 838.33; (27,000 × 18% + 3,700) / 12 = 713.33.
        $this->assertSame([83835, 71335], [$tax([]), $tax(['disabled' => true])]);

        // SU comes with the spouse relief: (30,000 × 18% + 3,700) / 12 and (24,000 × 18% + 3,700) / 12.
        $married = ['marital_status' => 'married', 'spouse_working' => false];
        $this->assertSame([75835, 66835], [$tax($married), $tax([...$married, 'spouse_disabled' => true])]);
        $this->assertSame(83835, $tax(['marital_status' => 'married', 'spouse_working' => true, 'spouse_disabled' => true]));
        $this->assertSame(83835, $tax(['spouse_disabled' => true]));
    }

    public function test_disability_is_set_on_the_employee_form(): void
    {
        $employee = $this->employee('5000.00');
        $this->actingAs($this->userWithRole('hr'));

        $this->put(route('hr.employees.update', $employee), ['disabled' => 'maybe', 'spouse_disabled' => 'maybe'])->assertSessionHasErrors(['disabled', 'spouse_disabled']);
        $employee->refresh()->load('user');
        $this->put(route('hr.employees.update', $employee), [
            ...$employee->only('employee_id', 'branch_id', 'department_id', 'designation_id', 'employment_type', 'employee_status'),
            'date_of_joining' => '2020-01-01', 'name' => $employee->user->name, 'email' => $employee->user->email, 'disabled' => '1', 'spouse_disabled' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertSame([true, true], [$employee->fresh()->disabled, $employee->fresh()->spouse_disabled]);
    }

    /**
     * Section E 11 and 12: a benefit is taxed like normal pay, and is in neither the pay nor the contributions.
     */
    public function test_benefits_in_kind_are_taxed_but_not_paid(): void
    {
        $withCar = $this->employee('6000.00');
        $plain = $this->employee('6000.00');
        // The same tax as RM1,500 of allowance that is outside EPF.
        $overtime = $this->employee('6000.00');
        $this->actingAs($this->userWithRole('hr'));
        $this->benefit($withCar)->assertSessionHasNoErrors();
        $this->benefit($withCar, ['kind' => 'vola', 'description' => 'Flat', 'amount' => '500'])->assertSessionHasNoErrors();

        foreach (['2027-01-01', '2027-02-01'] as $start) {
            $run = $this->makeRun($start);
            $run->entries()->create(['employee_id' => $overtime->id, 'kind' => 'overtime', 'amount' => '1500.00']);
            $car = $this->pay($run, $withCar, complete: true);
            [$none, $extra] = [$run->payslips()->where('employee_id', $plain->id)->firstOrFail(), $run->payslips()->where('employee_id', $overtime->id)->firstOrFail()];

            $this->assertSame($extra->statutory['pcb'], $car->statutory['pcb']);
            $this->assertGreaterThan($none->statutory['pcb'], $car->statutory['pcb']);
            $this->assertSame(['6000.00', $none->earnings], [$car->gross_pay, $car->earnings]);
            foreach (['epf_employee', 'epf_employer', 'socso_employee', 'eis_employee', 'wages'] as $key) {
                $this->assertSame($none->statutory[$key], $car->statutory[$key], $key);
            }
            // Net pay is lower by the tax alone.
            $this->assertSame($car->statutory['pcb'] - $none->statutory['pcb'], (int) round(((float) $none->net_pay - (float) $car->net_pay) * 100));
        }

        $figures = EaForm::figures($withCar, 2027);
        $this->assertSame([1200000, 200000, 100000], [$figures['gross'], $figures['bik'], $figures['vola']]);

        // It stops when removed, and does not carry over to the next year.
        EmployeeBenefit::query()->where('kind', 'bik')->firstOrFail()->update(['end_month' => 2]);
        $march = $this->pay($this->makeRun('2027-03-01'), $withCar)->statutory;
        $this->assertSame([0, 50000], [$march['bik'], $march['vola']]);
        $this->assertSame(0, $this->pay($this->makeRun('2028-01-01'), $withCar)->statutory['benefits']);
    }

    /**
     * Section E 12: RM25,000 from April over 9 months is RM2,777.77, taxed as RM2,777.00.
     */
    public function test_a_yearly_benefit_is_spread_as_in_the_specification(): void
    {
        $benefit = new EmployeeBenefit(['start_month' => 4, 'end_month' => 12, 'basis' => 'total', 'amount' => '25000.00']);

        $this->assertSame(['worth' => 277777, 'taxed' => 277700], $benefit->in(4));
        $this->assertSame(['worth' => 0, 'taxed' => 0], $benefit->in(3));
        $this->assertSame(2500000, array_sum(array_map(fn (int $month) => $benefit->in($month)['worth'], range(1, 12))));
    }

    /**
     * A month's benefit, reliefs and zakat count once, however many runs pay it.
     */
    public function test_weekly_runs_count_the_months_benefit_and_claims_once(): void
    {
        $employee = $this->employee('8000.00');
        $this->actingAs($this->userWithRole('hr'));
        $this->benefit($employee);
        $this->claim($employee, 'sspn', '6000.00');
        $this->claim($employee, 'zakat', '50.00');
        $monthly = $this->makeRun('2027-01-01');
        $expected = $this->pay($monthly, $employee)->statutory;
        $monthly->delete();

        $payslips = collect([['2027-01-01', '2027-01-15'], ['2027-01-16', '2027-01-31']])
            ->map(fn ($period) => $this->pay($this->makeRun($period[0], $period[1], 'biweekly'), $employee)->statutory);

        foreach (['pcb', 'benefits', 'bik'] as $key) {
            $this->assertSame($expected[$key], $payslips->sum($key), $key);
        }
    }

    /**
     * Section E 15(b): zakat on Form TP1 is this month's zakat for PCB, and is not on the payslip or Form EA.
     */
    public function test_zakat_claimed_on_form_tp1_comes_off_the_tax_only(): void
    {
        $employee = $this->employee('6000.00');
        $salaryZakat = $this->employee('6000.00', ['zakat_monthly' => '50.00']);
        $plain = $this->employee('6000.00');
        $this->actingAs($this->userWithRole('hr'));
        $this->claim($employee, 'zakat', '50.00');
        $this->claim($employee, 'zakat', '50.00', 2);

        foreach (['2027-01-01', '2027-02-01'] as $start) {
            $run = $this->makeRun($start);
            $payslip = $this->pay($run, $employee, complete: true);
            $this->assertSame($run->payslips()->where('employee_id', $salaryZakat->id)->firstOrFail()->statutory['pcb'], $payslip->statutory['pcb']);
            $this->assertSame($run->payslips()->where('employee_id', $plain->id)->firstOrFail()->statutory['pcb'] - 5000, $payslip->statutory['pcb']);
            $this->assertSame([0, 0], [$payslip->statutory['zakat'], $payslip->statutory['reliefs']]);
        }

        $this->assertSame([0, 10000], [EaForm::figures($employee, 2027)['zakat'], EaForm::figures($employee, 2027)['tp1_zakat']]);
    }

    public function test_reliefs_do_not_lower_a_non_residents_flat_tax_but_benefits_count(): void
    {
        $employee = $this->employee('6000.00', ['tax_resident' => false, 'disabled' => true]);
        $this->actingAs($this->userWithRole('hr'));
        $this->claim($employee, 'sspn', '6000.00');
        $this->benefit($employee);

        $statutory = $this->pay($this->makeRun('2027-01-01'), $employee)->statutory;
        $this->assertSame([210000, 0], [$statutory['pcb'], $statutory['reliefs_to_date']]);
    }

    public function test_a_paid_month_takes_no_new_claims_and_later_months_make_up_for_a_removed_one(): void
    {
        $employee = $this->employee('8000.00');
        $plain = $this->employee('8000.00');
        $this->actingAs($this->userWithRole('hr'));
        $this->claim($employee, 'sspn', '6000.00');
        $january = $this->makeRun('2027-01-01');

        // Changing a claim makes the processed run out of date.
        $this->post(route('hr.payroll-runs.process', $january));
        $this->claim($employee, 'sspn', '1000.00');
        $this->post(route('hr.payroll-runs.complete', $january))->assertSessionHas('inertia.flash_data.toast.type', 'error');
        $this->post(route('hr.payroll-runs.process', $january));
        $this->post(route('hr.payroll-runs.complete', $january))->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $this->claim($employee, 'prs', '100.00')->assertSessionHasErrors('month');
        $this->benefit($employee)->assertSessionHasErrors('start_month');
        $this->claim($employee, 'prs', '100.00', 2)->assertSessionHasNoErrors();

        foreach ($employee->taxClaims as $claim) {
            $this->delete(route('hr.tax-claims.destroy', $claim))->assertSessionHas('inertia.flash_data.toast.type', 'success');
        }
        for ($month = 2; $month <= 12; $month++) {
            $this->makeRun(sprintf('2027-%02d-01', $month))->process();
        }
        $year = fn (Employee $e) => Payslip::query()->where('employee_id', $e->id)->get()->sum(fn (Payslip $p) => $p->statutory['pcb']);
        // Each month is rounded up to 5 sen.
        $this->assertEqualsWithDelta($year($plain), $year($employee), 60);
    }

    public function test_only_those_who_edit_every_salary_change_claims_and_benefits(): void
    {
        $this->withoutVite();
        $user = $this->userWithRole('employee');
        $own = $this->employee('5000.00', ['user_id' => $user->id]);
        $other = $this->employee('5000.00');
        foreach ([$own, $other] as $employee) {
            $employee->taxClaims()->create(['year' => 2027, 'month' => 1, 'item' => 'sspn', 'amount' => '100.00']);
            $employee->benefits()->create(['year' => 2027, 'kind' => 'bik', 'description' => 'Car', 'start_month' => 1, 'end_month' => 12, 'basis' => 'monthly', 'amount' => '100.00']);
        }

        // Employees see their own, and change nothing.
        $this->actingAs($user);
        $this->get(route('hr.tax-claims.index'))->assertInertia(fn ($page) => $page->has('claims.data', 1)->where('claims.data.0.employee.employee_id', $own->employee_id)->has('employees', 0));
        $this->get(route('hr.employee-benefits.index'))->assertInertia(fn ($page) => $page->has('benefits.data', 1)->has('employees', 0));
        $this->assertStringNotContainsString($other->employee_id, $this->get(route('hr.tax-claims.export'))->streamedContent());
        $this->claim($own, 'sspn', '1.00')->assertForbidden();
        $this->benefit($own)->assertForbidden();
        $this->delete(route('hr.tax-claims.destroy', $own->taxClaims()->firstOrFail()))->assertForbidden();
        $this->delete(route('hr.employee-benefits.destroy', $own->benefits()->firstOrFail()))->assertForbidden();

        // Editing alone, without every employee's salary, is not enough.
        $user->givePermissionTo('edit-employee-salaries');
        $this->claim($other, 'sspn', '1.00')->assertForbidden();
        $this->delete(route('hr.employee-benefits.destroy', $other->benefits()->firstOrFail()))->assertForbidden();

        $this->actingAs($this->userWithRole('hr'));
        $this->get(route('hr.tax-claims.index', ['employee_id' => $other->id, 'year' => 2027, 'month' => 1]))
            ->assertInertia(fn ($page) => $page->component('hr/tax-claims/index')->has('claims.data', 1)->where('claims.data.0.form', 'C8')->has('items.2027')->has('employees', 2));
        $this->get(route('hr.employee-benefits.index', ['search' => 'Car']))->assertInertia(fn ($page) => $page->component('hr/employee-benefits/index')->has('benefits.data', 2)->where('benefits.data.0.taxed', '100.00'));
        $this->assertStringContainsString($other->employee_id, $this->get(route('hr.tax-claims.export', ['year' => 2027]))->streamedContent());
        $this->delete(route('hr.employee-benefits.destroy', $other->benefits()->firstOrFail()))->assertSessionHas('inertia.flash_data.toast.type', 'success');
        $this->assertSame(0, $other->benefits()->count());

        $this->post(route('logout'));
        $this->get(route('hr.tax-claims.index'))->assertRedirect(route('login'));
    }

    public function test_form_ea_and_cp8d_carry_benefits_and_claims(): void
    {
        Setting::put(['employerTaxNumber' => 'E 2900030000']);
        $employee = $this->employee('6000.00', ['id_number' => '900501-14-5678', 'tax_payer_id' => 'IG12345678090']);
        $this->actingAs($this->userWithRole('hr'));
        $this->benefit($employee);
        $this->benefit($employee, ['kind' => 'vola', 'amount' => '500']);
        $this->claim($employee, 'sspn', '2000.00');
        $this->claim($employee, 'sspn', '1000.00', null);
        $this->claim($employee, 'zakat', '20.50');
        $this->pay($this->makeRun('2027-01-01'), $employee, complete: true);

        $fields = explode('|', rtrim(Cp8dFile::contents(2027)));
        // Gross, benefits in kind, accommodation, ESOS, exempt, TP1 reliefs (not TP3's), TP1 zakat.
        $this->assertSame(['6000', '1000', '500', '', '', '2000', '20.50'], array_slice($fields, 9, 7));
        $this->assertCount(22, $fields);

        $html = view('payroll.ea-form', ['employee' => $employee->fresh(['user', 'designation']), 'year' => 2027, 'figures' => EaForm::figures($employee->fresh(), 2027), 'employer' => Setting::values()])->render();
        foreach (['1,000.00', '500.00', '7,500.00', '2,000.00'] as $amount) {
            $this->assertStringContainsString('<td class="amt">'.$amount.'</td>', $html);
        }
    }
}
