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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;

/**
 * An employee's basic salary plus the salary components assigned to them, from a start date until their next salary
 * starts. The first one has no start date: it applies from the beginning. `is_active` is the same on all of them.
 *
 * @property int $id
 * @property int $employee_id
 * @property Carbon|null $effective_from
 * @property string $basic_salary
 * @property bool $is_active
 * @property string|null $notes
 * @property Carbon|null $pay_changed_at
 * @property-read Employee $employee
 * @property-read Collection<int, EmployeeSalary> $history
 * @property-read Collection<int, SalaryComponent> $components
 */
#[Fillable(['employee_id', 'effective_from', 'basic_salary', 'is_active', 'notes'])]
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
            'effective_from' => 'date:Y-m-d',
            'basic_salary' => 'decimal:2',
            'is_active' => 'boolean',
            'pay_changed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $salary) {
            if ($salary->isDirty(['basic_salary', 'effective_from'])) {
                $salary->setAttribute('pay_changed_at', now());
            }
        });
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
     * One salary per employee: the one that applies on the day (today when none is given).
     *
     * @param  Builder<self>  $query
     */
    public function scopeInForce(Builder $query, ?CarbonInterface $day = null): void
    {
        $day = ($day ?? today())->toDateString();

        $query->where(fn ($q) => $q->whereNull('employee_salaries.effective_from')->orWhereDate('employee_salaries.effective_from', '<=', $day))
            ->whereNotExists(fn ($q) => $q->from('employee_salaries as later')
                ->whereColumn('later.employee_id', 'employee_salaries.employee_id')
                ->whereDate('later.effective_from', '<=', $day)
                ->where(fn ($q) => $q->whereNull('employee_salaries.effective_from')->orWhereColumn('later.effective_from', '>', 'employee_salaries.effective_from')));
    }

    /**
     * An employee's salaries, oldest first.
     *
     * @return SupportCollection<int, self>
     */
    public function timeline(): SupportCollection
    {
        return $this->history->toBase()->sortBy(fn (self $salary) => $salary->effective_from?->toDateString() ?? '')->values();
    }

    /**
     * Whether a completed payroll run has paid this salary: from then on it stays on record as it is.
     */
    public function isPaid(): bool
    {
        $next = $this->timeline()->first(fn (self $salary) => $salary->effective_from && (! $this->effective_from || $salary->effective_from->gt($this->effective_from)));

        return PayrollRun::query()
            ->where('status', 'completed')
            ->where('updated_at', '>', $this->created_at)
            ->whereHas('payslips', fn ($q) => $q->where('employee_id', $this->employee_id))
            ->when($this->effective_from, fn ($q, $from) => $q->whereDate('pay_period_end', '>=', $from->toDateString()))
            ->when($next?->effective_from, fn ($q, $to) => $q->whereDate('pay_period_start', '<', $to->toDateString()))
            ->exists();
    }

    /**
     * The pay for a payroll run, or for a full month when no run is given: basic plus earning components for the days
     * employed, less unpaid leave, plus the run's own entries (overtime, bonus, absence...), less deductions and the
     * statutory amounts. Employer contributions are in `statutory`.
     *
     * Part of a month is paid by calendar days: monthly wages ÷ days in the wage period × days employed, less unpaid
     * leave days on the same basis (s18A Employment Act 1955). A run pays each day at the salary in force on it, so a
     * rise in the middle of the period pays each part by its days.
     *
     * @return array{basic_salary: string, earnings: list<array{name: string, amount: string}>, deductions: list<array{name: string, amount: string}>, total_earnings: string, gross_pay: string, total_deductions: string, net_pay: string, statutory: array<string, int>}
     */
    public function calculate(?CarbonInterface $month = null, ?PayrollRun $run = null): array
    {
        ['basic' => $basic, 'unpaid_basic' => $unpaidBasic, 'wages' => $wages, 'lines' => $lines, 'sums' => $sums] = $this->fixedPay($run);
        $reimbursed = 0;

        $add = function (string $type, string $name, int $amount) use (&$lines, &$sums) {
            $lines[$type][] = ['name' => $name, 'amount' => Money::format($amount)];
            $sums[$type] += $amount;
        };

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
     * Basic salary and components less unpaid leave for a run, before its own entries and the statutory deductions.
     * Amounts are in sen.
     *
     * @return array{basic: int, unpaid_basic: int, wages: array{normal: int, additional: int, epf_wages: int, epf_additional: int, epf_bonus: int, socso_wages: int}, lines: array<string, list<array{name: string, amount: string}>>, sums: array<string, int>} `lines` and `sums` by component type
     */
    public function fixedPay(?PayrollRun $run): array
    {
        $periods = $run ? $run->salaryPeriods($this) : [['salary' => $this, 'from' => null, 'to' => null]];
        $share = $run ? $run->shareFor($this->employee, $periods) : ['employed' => fn (array $monthly): int => $monthly[0], 'period' => fn (array $monthly): int => $monthly[0], 'unpaid' => fn (array $monthly): int => 0, 'unpaid_days' => 0];
        $wages = ['normal' => 0, 'additional' => 0, 'epf_wages' => 0, 'epf_additional' => 0, 'epf_bonus' => 0, 'socso_wages' => 0];
        $lines = ['earning' => [], 'deduction' => []];
        $sums = ['earning' => 0, 'deduction' => 0];
        $unpaid = 0;

        $add = function (string $type, string $name, int $amount) use (&$lines, &$sums) {
            $lines[$type][] = ['name' => $name, 'amount' => Money::format($amount)];
            $sums[$type] += $amount;
        };
        // One item of the fixed monthly pay, as its monthly amount in each salary period: what was earned, with its
        // unpaid leave taken off the wages.
        $earn = function (array $monthly, bool $taxable, bool $epf, bool $socso) use ($share, &$wages, &$unpaid): int {
            $earned = $share['employed']($monthly);
            $leave = min($earned, $share['unpaid']($monthly));
            $unpaid += $leave;
            $wages['normal'] += $taxable ? $earned - $leave : 0;
            $wages['epf_wages'] += $epf ? $earned - $leave : 0;
            $wages['socso_wages'] += $socso ? $earned - $leave : 0;

            return $earned;
        };

        $basics = array_map(fn (array $period) => Money::toCents($period['salary']->basic_salary), $periods);
        $basic = $earn($basics, true, true, true);
        $unpaidBasic = $unpaid;

        foreach (collect($periods)->flatMap(fn (array $period) => $period['salary']->components)->where('status', 'active')->unique('id')->sortBy('id') as $component) {
            $monthly = array_map(fn (array $period, int $basic) => $period['salary']->components->contains($component) ? $component->amountFor($basic) : 0, $periods, $basics);
            $amount = $component->type === 'earning'
                ? $earn($monthly, $component->is_taxable, $component->subject_to_epf, $component->subject_to_socso)
                : $share['period']($monthly);

            // A component of an earlier salary only shows when this run pays some of it.
            if ($run?->payroll_frequency !== 'one_off' && ($amount !== 0 || $this->components->contains($component))) {
                $add($component->type, $component->name, $amount);
            }
        }

        if ($unpaid > 0) {
            $add('earning', __('Unpaid leave (:days days)', ['days' => $share['unpaid_days']]), -$unpaid);
        }

        return ['basic' => $basic, 'unpaid_basic' => $unpaidBasic, 'wages' => $wages, 'lines' => $lines, 'sums' => $sums];
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * All of the employee's salaries, this one included.
     *
     * @return HasMany<self, $this>
     */
    public function history(): HasMany
    {
        return $this->hasMany(self::class, 'employee_id', 'employee_id');
    }

    /**
     * @return BelongsToMany<SalaryComponent, $this>
     */
    public function components(): BelongsToMany
    {
        return $this->belongsToMany(SalaryComponent::class, 'employee_salary_component');
    }
}
