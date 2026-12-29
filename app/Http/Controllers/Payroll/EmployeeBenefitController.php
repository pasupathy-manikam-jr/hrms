<?php

namespace App\Http\Controllers\Payroll;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeBenefit;
use App\Models\User;
use App\Support\Money;
use App\Support\TableQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Benefits in kind and living accommodation: taxed each month, never paid. They reach the payslips the next time a
 * run is processed.
 */
class EmployeeBenefitController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $search = addcslashes(trim($request->string('search')->toString()), '%_\\');

        $query = EmployeeBenefit::query()
            ->visibleTo($user)
            ->with(['employee:id,user_id,employee_id,gender', 'employee.user:id,name,email,avatar_path'])
            ->when($request->integer('employee_id'), fn ($q, $id) => $q->where('employee_id', $id))
            ->when($request->integer('year'), fn ($q, $year) => $q->where('year', $year))
            ->when($search, fn ($q) => $q->where(fn ($q) => $q
                ->where('description', 'like', "%{$search}%")
                ->orWhereHas('employee', fn ($e) => $e->where('employee_id', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")))));
        $benefits = TableQuery::paginate($query, $request, [], ['year', 'created_at']);

        foreach ($benefits->items() as $benefit) {
            $benefit->forceFill(['taxed' => Money::format($benefit->in($benefit->start_month)['taxed'])]);
        }

        return Inertia::render('hr/employee-benefits/index', [
            'benefits' => $benefits,
            'employees' => EmployeeBenefit::employeeOptions($user),
            'years' => range(now()->year - 1, now()->year + 1),
            'filters' => TableQuery::filters($request, ['employee_id', 'year']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'year' => ['required', 'integer', 'between:'.(now()->year - 1).','.(now()->year + 1)],
            'kind' => ['required', Rule::in(EmployeeBenefit::KINDS)],
            'description' => ['required', 'string', 'max:255'],
            'start_month' => ['required', 'integer', 'between:1,12'],
            'end_month' => ['required', 'integer', 'between:1,12', 'gte:start_month'],
            'basis' => ['required', Rule::in(EmployeeBenefit::BASES)],
            'amount' => ['required', 'decimal:0,2', 'gt:0', 'max:9999999999'],
        ]);

        if (Employee::query()->findOrFail((int) $data['employee_id'])->monthIsPaid((int) $data['year'], (int) $data['start_month'])) {
            throw ValidationException::withMessages(['start_month' => (int) $data['start_month'] === 12
                ? __('December is already paid, so payroll can no longer take the tax on this benefit this year.')
                : __('This month is already paid. Start from the next month and enter the total, so the rest of the year is taxed on all of it.')]);
        }

        EmployeeBenefit::create($data);

        return $this->done(__('Benefit added. Process the payroll run to update the payslips.'));
    }

    public function destroy(EmployeeBenefit $benefit): RedirectResponse
    {
        $benefit->delete();

        return $this->done(__('Benefit removed. Months already paid keep it.'));
    }
}
