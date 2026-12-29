<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pay, EPF, PCB and zakat already recorded elsewhere for a year: with a previous employer (Form TP3), or with this
 * employer before its payroll moved here. PCB counts both; Form EA and C.P.8D only this employer's.
 *
 * @property int $id
 * @property int $employee_id
 * @property int $year
 * @property bool $previous_employer
 * @property string $gross
 * @property string $epf
 * @property string $pcb
 * @property string $zakat
 */
#[Fillable(['employee_id', 'year', 'previous_employer', 'gross', 'epf', 'pcb', 'zakat'])]
class EmployeeTaxOpening extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'employee_id' => 'integer',
            'year' => 'integer',
            'previous_employer' => 'boolean',
            'gross' => 'decimal:2',
            'epf' => 'decimal:2',
            'pcb' => 'decimal:2',
            'zakat' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
