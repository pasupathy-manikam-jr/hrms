<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEmployee;
use App\Support\Money;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A benefit in kind (BIK) or living accommodation (VOLA) an employee gets in part of one year. It counts in the
 * monthly tax only, never in gross or net pay, EPF or SOCSO, and does not carry over to the next year (LHDN's MTD
 * specification 2027, section E, paragraphs 11 and 12).
 *
 * @property int $id
 * @property int $employee_id
 * @property int $year
 * @property 'bik'|'vola' $kind
 * @property string $description
 * @property int $start_month
 * @property int $end_month
 * @property 'monthly'|'total' $basis
 * @property string $amount
 * @property-read Employee $employee
 */
#[Fillable(['employee_id', 'year', 'kind', 'description', 'start_month', 'end_month', 'basis', 'amount'])]
class EmployeeBenefit extends Model
{
    use BelongsToEmployee;

    /** Seen by whoever may see the employee's salary. */
    public const MODULE = 'employee-salaries';

    public const KINDS = ['bik', 'vola'];

    public const BASES = ['monthly', 'total'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'employee_id' => 'integer',
            'year' => 'integer',
            'start_month' => 'integer',
            'end_month' => 'integer',
            'amount' => 'decimal:2',
        ];
    }

    /**
     * In sen, for one month: what the benefit is worth, and what PCB taxes. A total is divided over its months; PCB
     * drops the sen of the result (paragraph 12: RM25,000 over 9 months is RM2,777.77, taken as RM2,777.00), while
     * the worth adds up to the total, for Form EA.
     *
     * @return array{worth: int, taxed: int}
     */
    public function in(int $month): array
    {
        if ($month < $this->start_month || $month > $this->end_month) {
            return ['worth' => 0, 'taxed' => 0];
        }

        $amount = Money::toCents($this->amount);

        if ($this->basis === 'monthly') {
            return ['worth' => $amount, 'taxed' => $amount];
        }

        $months = $this->end_month - $this->start_month + 1;
        $nth = $month - $this->start_month + 1;

        return [
            'worth' => intdiv($amount * $nth, $months) - intdiv($amount * ($nth - 1), $months),
            'taxed' => intdiv($amount, $months * 100) * 100,
        ];
    }
}
