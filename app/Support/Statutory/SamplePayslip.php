<?php

namespace App\Support\Statutory;

use App\Models\Employee;
use Carbon\CarbonImmutable;

/**
 * A payslip for someone who isn't in the system: the sales page works one out from the figures a visitor types,
 * with the same rules as a real payroll run. Nothing is saved.
 */
class SamplePayslip
{
    public const FAMILIES = ['single', 'married', 'married_working'];

    /**
     * A 35-year-old Malaysian's first payslip of 2027. Amounts are in sen.
     *
     * @return array{salary: int, bonus: int, epf: int, socso: int, eis: int, pcb: int, net: int, employer: int}
     */
    public static function january2027(int $salary, int $bonus, string $family, int $children): array
    {
        $employee = (new Employee)->forceFill([
            'citizenship' => Epf::CITIZEN,
            'date_of_birth' => '1991-06-15',
            'marital_status' => $family === 'single' ? 'single' : 'married',
            'spouse_working' => $family === 'married_working',
            'tax_children' => $family === 'single' ? 0 : $children,
            'tax_resident' => true,
        ]);

        $statutory = Contributions::for($employee, [
            'normal' => $salary,
            'additional' => $bonus,
            'epf_wages' => $salary + $bonus,
            'epf_additional' => $bonus,
            'epf_bonus' => $bonus,
            'socso_wages' => $salary,
        ], CarbonImmutable::parse('2027-01-01'));

        $socso = $statutory['socso_employee'] + $statutory['skbbk'];

        return [
            'salary' => $salary,
            'bonus' => $bonus,
            'epf' => $statutory['epf_employee'],
            'socso' => $socso,
            'eis' => $statutory['eis_employee'],
            'pcb' => $statutory['pcb'],
            'net' => $salary + $bonus - $statutory['epf_employee'] - $socso - $statutory['eis_employee'] - $statutory['pcb'],
            'employer' => $statutory['epf_employer'] + $statutory['socso_employer'] + $statutory['eis_employer'],
        ];
    }
}
