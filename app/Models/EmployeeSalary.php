<?php

namespace App\Models;

use App\Support\Money;
use App\Support\Statutory\Contributions;
use Carbon\CarbonInterface;
use Database\Factories\EmployeeSalaryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An employee's basic salary plus the salary components assigned to them.
 *
 * @property int $id
 * @property int $employee_id
 * @property string $basic_salary
 * @property bool $is_active
 * @property-read Employee $employee
 * @property-read Collection<int, SalaryComponent> $components
 */
#[Fillable(['employee_id', 'basic_salary', 'is_active', 'notes'])]
class EmployeeSalary extends Model
{
    /** @use HasFactory<EmployeeSalaryFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'employee_id' => 'integer',
            'basic_salary' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Everyone for manage-any-employee-salaries; only the user's own for manage-own-employee-salaries.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->can('manage-any-employee-salaries')) {
            $query->whereHas('employee', fn ($q) => $q->where('user_id', $user->can('manage-own-employee-salaries') ? $user->id : 0));
        }
    }

    /**
     * The pay for a payroll run, or for a full month when no run is given: basic plus earning components for the days
     * employed, less unpaid leave, plus the run's own entries (overtime, bonus, absence...), less deductions and the
     * statutory amounts. Employer contributions are in `statutory`.
     *
     * Part of a month is paid by calendar days: monthly wages ÷ days in the wage period × days employed, less unpaid
     * leave days on the same basis (s18A Employment Act 1955).
     *
     * @return array{basic_salary: string, earnings: list<array{name: string, amount: string}>, deductions: list<array{name: string, amount: string}>, total_earnings: string, gross_pay: string, total_deductions: string, net_pay: string, statutory: array<string, int>}
     */
    public function calculate(?CarbonInterface $month = null, ?PayrollRun $run = null): array
    {
        $share = $run ? $run->shareFor($this->employee) : ['employed' => fn (int $monthly): int => $monthly, 'period' => fn (int $monthly): int => $monthly, 'unpaid' => fn (int $monthly): int => 0, 'unpaid_days' => 0];
        $wages = ['normal' => 0, 'additional' => 0, 'epf_wages' => 0, 'epf_additional' => 0, 'epf_bonus' => 0, 'socso_wages' => 0];
        $lines = ['earning' => [], 'deduction' => []];
        $sums = ['earning' => 0, 'deduction' => 0];
        $unpaid = 0;
        $reimbursed = 0;

        $add = function (string $type, string $name, int $amount) use (&$lines, &$sums) {
            $lines[$type][] = ['name' => $name, 'amount' => Money::format($amount)];
            $sums[$type] += $amount;
        };
        // One item of the fixed monthly pay: what was earned, with its unpaid leave taken off the wages.
        $earn = function (int $monthly, bool $taxable, bool $epf, bool $socso) use ($share, &$wages, &$unpaid): int {
            $earned = $share['employed']($monthly);
            $leave = min($earned, $share['unpaid']($monthly));
            $unpaid += $leave;
            $wages['normal'] += $taxable ? $earned - $leave : 0;
            $wages['epf_wages'] += $epf ? $earned - $leave : 0;
            $wages['socso_wages'] += $socso ? $earned - $leave : 0;

            return $earned;
        };

        $fullBasic = Money::toCents($this->basic_salary);
        $basic = $earn($fullBasic, true, true, true);
        $unpaidBasic = $unpaid;

        foreach ($this->components->where('status', 'active')->sortBy('id') as $component) {
            $monthly = $component->amountFor($fullBasic);
            $amount = $component->type === 'earning'
                ? $earn($monthly, $component->is_taxable, $component->subject_to_epf, $component->subject_to_socso)
                : $share['period']($monthly);

            if ($run?->payroll_frequency !== 'one_off') {
                $add($component->type, $component->name, $amount);
            }
        }

        if ($unpaid > 0) {
            $add('earning', __('Unpaid leave (:days days)', ['days' => $share['unpaid_days']]), -$unpaid);
        }

        foreach ($run ? $run->entries->where('employee_id', $this->employee_id) : [] as $entry) {
            $kind = PayrollEntry::KINDS[$entry->kind];
            $amount = Money::toCents($entry->amount);

            if ($kind['sign'] === 0) {
                $add('deduction', $entry->label(), $amount);

                continue;
            }

            $amount *= $kind['sign'];
            $add('earning', $entry->label(), $amount);
            $wages['epf_wages'] += $kind['epf'] ? $amount : 0;
            $wages['socso_wages'] += $kind['socso'] ? $amount : 0;

            if ($kind['pcb'] === 'normal') {
                $wages['normal'] += $amount;
            } elseif ($kind['pcb'] === 'additional') {
                $wages['additional'] += $amount;
                $wages['epf_additional'] += $kind['epf'] ? $amount : 0;
            }

            $reimbursed += $entry->kind === 'reimbursement' ? $amount : 0;
            $wages['epf_bonus'] += $entry->kind === 'bonus' ? $amount : 0;
        }

        $available = $basic + $sums['earning'] - $reimbursed - $sums['deduction'];
        $statutory = Contributions::for($this->employee, $wages, $month ?? $run->pay_period_start ?? now(), $run, $available);

        foreach (Contributions::deductionLines($statutory) as $name => $amount) {
            $add('deduction', $name, $amount);
        }

        $gross = $basic + $sums['earning'];

        return [
            'basic_salary' => Money::format($basic),
            'earnings' => $lines['earning'],
            'deductions' => $lines['deduction'],
            'total_earnings' => Money::format($sums['earning']),
            'gross_pay' => Money::format($gross),
            'total_deductions' => Money::format($sums['deduction']),
            'net_pay' => Money::format($gross - $sums['deduction']),
            'statutory' => [...$statutory, 'unpaid_basic' => $unpaidBasic],
        ];
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsToMany<SalaryComponent, $this>
     */
    public function components(): BelongsToMany
    {
        return $this->belongsToMany(SalaryComponent::class, 'employee_salary_component');
    }
}
