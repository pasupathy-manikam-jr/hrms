<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEmployee;
use App\Support\Statutory\TaxReliefs;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One relief an employee claims from their monthly tax: on Form TP1 for a month, or already claimed with a previous
 * employer that year (Form TP3, no month). Items and limits are in TaxReliefs.
 *
 * @property int $id
 * @property int $employee_id
 * @property int $year
 * @property int|null $month
 * @property key-of<TaxReliefs::ITEMS> $item
 * @property string $amount
 * @property-read Employee $employee
 */
#[Fillable(['employee_id', 'year', 'month', 'item', 'amount'])]
class EmployeeTaxClaim extends Model
{
    use BelongsToEmployee;

    /** Seen by whoever may see the employee's salary. */
    public const MODULE = 'employee-salaries';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'employee_id' => 'integer',
            'year' => 'integer',
            'month' => 'integer',
            'amount' => 'decimal:2',
        ];
    }
}
