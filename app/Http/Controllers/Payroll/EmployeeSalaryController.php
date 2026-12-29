<?php

namespace App\Http\Controllers\Payroll;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\EmployeeTaxOpening;
use App\Models\LeaveApplication;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryComponent;
use App\Models\User;
use App\Support\Money;
use App\Support\SalaryArrears;
use App\Support\TableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeSalaryController extends Controller
{
    private const START_RULES = ['required', 'date', 'after_or_equal:2000-01-01', 'before:+5 years'];

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $search = addcslashes(trim($request->string('search')->toString()), '%_\\');

        $query = EmployeeSalary::query()
            ->visibleTo($user)
            ->inForce()
            ->with(['employee:id,user_id,employee_id,gender,date_of_birth,id_type,citizenship,marital_status,spouse_working,tax_children,disabled,spouse_disabled,tax_resident,lindung24_opt_out', 'employee.user:id,name,email,avatar_path', 'employee.taxOpenings', 'employee.taxClaims', 'employee.benefits', 'components', 'history.components'])
            ->when($request->integer('employee_id'), fn ($q, $id) => $q->where('employee_id', $id))
            ->when($search, fn ($q) => $q->whereHas('employee', fn ($e) => $e
                ->where('employee_id', 'like', "%{$search}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))));

        $counts = TableQuery::countBy($query, 'is_active');
        $status = $request->input('status') ?? ($request->filled('is_active') ? ($request->boolean('is_active') ? 'active' : 'inactive') : null);
        $query->when(in_array($status, ['active', 'inactive'], true), fn ($q) => $q->where('is_active', $status === 'active'));

        $salaries = TableQuery::paginate($query, $request, [], ['basic_salary', 'created_at']);
        foreach ($salaries->items() as $salary) {
            // A rise that has not started yet is HR's to announce.
            $salary->setRelation('history', $salary->timeline()->reverse()->values()
                ->reject(fn (EmployeeSalary $entry) => $entry->effective_from?->isFuture() && ! $user->can('manage-any-employee-salaries'))->values());
            $salary->forceFill(Arr::only($salary->calculate(), ['gross_pay', 'total_deductions', 'net_pay']));
        }

        return Inertia::render('hr/employee-salaries/index', [
            'employeeSalaries' => $salaries,
            'employees' => $user->can('manage-any-employee-salaries')
                ? Employee::query()->join('users', 'users.id', '=', 'employees.user_id')->orderBy('users.name')->get(['employees.id', 'users.name', 'employees.employee_id'])
                : [],
            'salaryComponents' => SalaryComponent::query()->where('status', 'active')->orderBy('type')->orderBy('id')
                ->get(['id', 'name', 'type', 'calculation_type', 'default_amount', 'percentage_of_basic']),
            'statusCounts' => ['all' => (int) $counts->sum(), 'active' => (int) ($counts[1] ?? 0), 'inactive' => (int) ($counts[0] ?? 0)],
            'filters' => TableQuery::filters($request, ['employee_id', 'is_active', 'status']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id', Rule::unique('employee_salaries')],
            ...$this->payRules(),
            'is_active' => ['boolean'],
        ], [
            'employee_id.unique' => __('This employee already has a salary.'),
        ]);
        $this->save(new EmployeeSalary, $data);

        return $this->done(__('Employee salary created successfully.'));
    }

    /**
     * Correct a salary. Once a completed run has paid it only the notes and the status can change: a rise is a new
     * salary with its own start date.
     */
    public function update(Request $request, EmployeeSalary $employeeSalary): RedirectResponse
    {
        $this->authorizeVisible($request, $employeeSalary);
        $data = $request->validate([
            // Another employee only when they have no salary yet.
            'employee_id' => ['required', 'integer', 'exists:employees,id', Rule::unique('employee_salaries')->where(fn ($q) => $q->where('employee_id', '!=', $employeeSalary->employee_id))],
            ...$this->payRules(),
            'effective_from' => $employeeSalary->effective_from ? ['sometimes', ...self::START_RULES] : ['exclude'],
            'is_active' => ['boolean'],
        ], [
            'employee_id.unique' => __('This employee already has a salary.'),
        ]);

        if (isset($data['effective_from']) && $this->startingOn($employeeSalary, $data['effective_from'])->whereKeyNot($employeeSalary->id)->exists()) {
            throw ValidationException::withMessages(['effective_from' => __('Another salary already starts on this date.')]);
        }

        $components = array_map(intval(...), $data['component_ids'] ?? []);
        $payChanges = (new EmployeeSalary)->forceFill(['basic_salary' => $data['basic_salary']])->basic_salary !== $employeeSalary->basic_salary
            || (isset($data['effective_from']) && ! $employeeSalary->effective_from?->isSameDay($data['effective_from']))
            || $employeeSalary->components->pluck('id')->sort()->values()->all() !== array_values(Arr::sort($components));

        if ($payChanges && $employeeSalary->isPaid()) {
            throw ValidationException::withMessages(['basic_salary' => __('A completed payroll run already paid this salary, so it stays on record. Use Change Salary and give the new pay a start date.')]);
        }

        DB::transaction(function () use ($employeeSalary, $data) {
            // The history goes with the employee, and the status is the same on all of it.
            EmployeeSalary::query()->where('employee_id', $employeeSalary->employee_id)
                ->update(['employee_id' => $data['employee_id'], ...Arr::only($data, 'is_active')]);
            $this->save($employeeSalary->refresh(), $data);
        });

        return $this->saved($employeeSalary, __('Employee salary updated successfully.'));
    }

    /**
     * A new salary from a start date: a rise, or other components. The one before it stays on record. A start date
     * that is already there replaces that salary, which is how a mistake in one already paid is corrected.
     */
    public function change(Request $request, EmployeeSalary $employeeSalary): RedirectResponse
    {
        $this->authorizeVisible($request, $employeeSalary);
        $data = $request->validate(['effective_from' => self::START_RULES, ...$this->payRules()]);
        $salary = $this->startingOn($employeeSalary, $data['effective_from'])->first()
            ?? new EmployeeSalary(['employee_id' => $employeeSalary->employee_id, 'is_active' => $employeeSalary->is_active]);
        $this->save($salary, $data);

        return $this->saved($salary, $salary->effective_from?->isFuture()
            ? __('Salary change saved. It applies from :date.', ['date' => $salary->effective_from->format('d/m/Y')])
            : __('Salary change saved.'));
    }

    /**
     * Take back a salary change that no completed run has paid: the salary before it applies again.
     */
    public function destroyChange(Request $request, EmployeeSalary $employeeSalary): RedirectResponse
    {
        $this->authorizeVisible($request, $employeeSalary);

        if (! $employeeSalary->effective_from) {
            return $this->toast('error', __('The first salary cannot be removed from the history.'));
        }

        if ($employeeSalary->isPaid()) {
            return $this->toast('error', __('A completed payroll run already paid this salary, so it stays on record. To correct it, use Change Salary with the same start date.'));
        }

        $employeeSalary->delete();

        return $this->done(__('Salary change removed.'));
    }

    /**
     * The lock action: switch the salary on or off for payroll runs.
     */
    public function toggleStatus(Request $request, EmployeeSalary $employeeSalary): RedirectResponse
    {
        $this->authorizeVisible($request, $employeeSalary);
        EmployeeSalary::query()->where('employee_id', $employeeSalary->employee_id)->update(['is_active' => ! $employeeSalary->is_active]);

        return $this->done(__('Employee salary status updated.'));
    }

    /**
     * Save the year-to-date figures the employee brings along; all zero removes them.
     */
    public function opening(Request $request, EmployeeSalary $employeeSalary): RedirectResponse
    {
        $this->authorizeVisible($request, $employeeSalary);
        $amount = ['required', 'decimal:0,2', 'min:0', 'max:9999999999'];
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:2020,'.(now()->year + 1)],
            'previous_employer' => ['required', 'boolean'],
            'gross' => $amount,
            'epf' => [...$amount, 'lte:gross'],
            'pcb' => [...$amount, 'lte:gross'],
            'zakat' => $amount,
        ]);

        $key = ['employee_id' => $employeeSalary->employee_id, ...Arr::only($data, ['year', 'previous_employer'])];
        $figures = Arr::only($data, ['gross', 'epf', 'pcb', 'zakat']);

        if (array_sum($figures) > 0) {
            EmployeeTaxOpening::updateOrCreate($key, $figures);
        } else {
            EmployeeTaxOpening::query()->where($key)->delete();
        }

        return $this->done(__('Year-to-date figures saved.'));
    }

    /**
     * The demo's "Payroll Calculation" page: one payroll run's payslip for this employee, with the
     * attendance behind it. Goes back with an error when the employee has never been paid.
     */
    public function payroll(Request $request, EmployeeSalary $employeeSalary): Response|RedirectResponse
    {
        $this->authorizeVisible($request, $employeeSalary);
        $employee = $employeeSalary->employee()->with('user:id,name')->firstOrFail();

        $runs = PayrollRun::query()
            ->whereHas('payslips', fn ($q) => $q->where('employee_id', $employee->id))
            ->orderByDesc('pay_period_start')
            ->get(['id', 'title', 'pay_period_start', 'pay_period_end', 'status']);

        if ($runs->isEmpty()) {
            return $this->toast('error', __('No payroll runs found for this employee.'));
        }

        /** @var PayrollRun $run */
        $run = $runs->firstWhere('id', $request->integer('payroll_run_id')) ?? $runs->first();
        $payslip = Payslip::query()->where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->firstOrFail();
        $parts = $run->basicParts($employeeSalary);
        // Only while they still explain the payslip: the salaries may have changed since.
        $explained = count($parts) > 1 && array_sum(array_column($parts, 'amount')) === Money::toCents($payslip->basic_salary);

        $records = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('date', [$run->pay_period_start->toDateString(), $run->pay_period_end->toDateString()])
            ->get(['status', 'overtime_hours']);
        $count = fn (string $status) => $records->where('status', $status)->count();

        return Inertia::render('hr/employee-salaries/payroll', [
            'employeeSalary' => $employeeSalary->only('id', 'basic_salary', 'is_active'),
            'employeeName' => $employee->user->name,
            'payrollRuns' => $runs,
            'selectedRunId' => $run->id,
            'payslip' => $payslip->only('basic_salary', 'total_earnings', 'gross_pay', 'total_deductions', 'net_pay', 'earnings', 'deductions', 'statutory'),
            'basicParts' => $explained ? $parts : [],
            'attendance' => [
                'working_days' => LeaveApplication::workingDaysBetween($run->pay_period_start, $run->pay_period_end, $employee->branch_id),
                'full_present_days' => $count('present'),
                'half_days' => $count('half_day'),
                'holiday_days' => $count('holiday'),
                'paid_leave_days' => $count('on_leave'),
                'absent_days' => $count('absent'),
                'overtime_hours' => round((float) $records->sum('overtime_hours'), 1),
                'present_days' => $count('present') + $count('holiday') + $count('on_leave') + $count('half_day') / 2,
            ],
        ]);
    }

    /**
     * Delete the employee's salary with its history.
     */
    public function destroy(EmployeeSalary $employeeSalary): RedirectResponse
    {
        EmployeeSalary::query()->where('employee_id', $employeeSalary->employee_id)->delete();

        return $this->done(__('Employee salary deleted successfully.'));
    }

    private function authorizeVisible(Request $request, EmployeeSalary $salary): void
    {
        abort_unless(EmployeeSalary::query()->visibleTo($request->user())->whereKey($salary->id)->exists(), 404);
    }

    /**
     * The success toast, or a warning with the arrears when completed runs already paid the old salary.
     */
    private function saved(EmployeeSalary $salary, string $message): RedirectResponse
    {
        $owed = SalaryArrears::owed($salary->employee_id);

        return $owed === [] ? $this->done($message) : $this->toast('warning', $message.' '.SalaryArrears::message($owed[0]));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function save(EmployeeSalary $salary, array $data): void
    {
        DB::transaction(function () use ($salary, $data) {
            $salary->fill(Arr::except($data, 'component_ids'))->save();

            if (array_filter($salary->components()->sync($data['component_ids'] ?? [])) !== []) {
                $salary->forceFill(['pay_changed_at' => now()])->save();
            }
        });
    }

    /**
     * @return Builder<EmployeeSalary>
     */
    private function startingOn(EmployeeSalary $salary, string $date): Builder
    {
        return EmployeeSalary::query()->where('employee_id', $salary->employee_id)->whereDate('effective_from', Carbon::parse($date)->toDateString());
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function payRules(): array
    {
        return [
            'basic_salary' => ['required', 'decimal:0,2', 'min:0', 'max:9999999999999'],
            'component_ids' => ['array'],
            'component_ids.*' => ['integer', 'distinct', 'exists:salary_components,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
