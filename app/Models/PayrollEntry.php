<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One employee's extra pay or deduction in one payroll run, on top of the salary and its components.
 *
 * @property int $id
 * @property int $payroll_run_id
 * @property int $employee_id
 * @property string $kind
 * @property string|null $description
 * @property string|null $quantity
 * @property string $amount
 * @property bool $from_attendance
 */
#[Fillable(['payroll_run_id', 'employee_id', 'kind', 'description', 'quantity', 'amount', 'from_attendance'])]
class PayrollEntry extends Model
{
    /**
     * How each kind is treated. `sign`: added to pay (1), taken from this month's wages (-1), or a plain deduction
     * from net pay (0). `epf` / `socso`: part of the wages for EPF and for SOCSO + EIS. `pcb`: "additional" goes
     * through LHDN's additional-remuneration formula, "normal" counts as recurring pay (LHDN's
     * list has overtime and monthly commission there since July 2013), null is not taxed.
     */
    public const KINDS = [
        'overtime' => ['label' => 'Overtime', 'sign' => 1, 'epf' => false, 'socso' => true, 'pcb' => 'normal'],
        'bonus' => ['label' => 'Bonus', 'sign' => 1, 'epf' => true, 'socso' => false, 'pcb' => 'additional'],
        'commission' => ['label' => 'Commission', 'sign' => 1, 'epf' => true, 'socso' => true, 'pcb' => 'additional'],
        'commission_monthly' => ['label' => 'Commission (paid every month)', 'sign' => 1, 'epf' => true, 'socso' => true, 'pcb' => 'normal'],
        'allowance' => ['label' => 'One-off allowance', 'sign' => 1, 'epf' => true, 'socso' => true, 'pcb' => 'additional'],
        'arrears' => ['label' => 'Salary arrears', 'sign' => 1, 'epf' => true, 'socso' => true, 'pcb' => 'additional'],
        'leave_pay' => ['label' => 'Unused leave pay', 'sign' => 1, 'epf' => true, 'socso' => true, 'pcb' => 'additional'],
        'notice_pay' => ['label' => 'Pay in lieu of notice', 'sign' => 1, 'epf' => false, 'socso' => false, 'pcb' => 'additional'],
        'reimbursement' => ['label' => 'Reimbursement', 'sign' => 1, 'epf' => false, 'socso' => false, 'pcb' => null],
        'absence' => ['label' => 'Absence', 'sign' => -1, 'epf' => true, 'socso' => true, 'pcb' => 'normal'],
        'deduction' => ['label' => 'Other deduction', 'sign' => 0, 'epf' => false, 'socso' => false, 'pcb' => null],
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payroll_run_id' => 'integer',
            'employee_id' => 'integer',
            'quantity' => 'decimal:2',
            'amount' => 'decimal:2',
            'from_attendance' => 'boolean',
        ];
    }

    /**
     * The payslip line: the description when given, else the kind.
     */
    public function label(): string
    {
        return $this->description ?: self::KINDS[$this->kind]['label'];
    }

    /**
     * @return BelongsTo<PayrollRun, $this>
     */
    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class);
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
