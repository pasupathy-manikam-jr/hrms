<?php

namespace App\Http\Controllers\Payroll;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeTaxClaim;
use App\Models\User;
use App\Support\Csv;
use App\Support\Money;
use App\Support\Statutory\Contributions;
use App\Support\Statutory\TaxReliefs;
use App\Support\TableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reliefs employees claim from their monthly tax (Form TP1), and those already claimed with a previous employer this
 * year (Form TP3). They reach the payslips the next time a run is processed.
 */
class TaxClaimController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $years = range(TaxReliefs::FIRST_YEAR, max(TaxReliefs::FIRST_YEAR, now()->year) + 1);
        $claims = TableQuery::paginate($this->filteredQuery($request), $request, [], ['year', 'amount', 'created_at']);

        foreach ($claims->items() as $claim) {
            $claim->forceFill(Arr::only(TaxReliefs::ITEMS[$claim->item], ['form', 'label']));
        }

        return Inertia::render('hr/tax-claims/index', [
            'claims' => $claims,
            'employees' => EmployeeTaxClaim::employeeOptions($user),
            'items' => collect($years)->mapWithKeys(fn (int $year) => [$year => TaxReliefs::items($year)]),
            'filters' => TableQuery::filters($request, ['employee_id', 'year', 'month']),
        ]);
    }

    /**
     * The list of claims, which LHDN asks payroll software to provide (MTD specification 2027, section E 16).
     */
    public function export(Request $request): StreamedResponse
    {
        return Csv::download('tax-reliefs-'.now()->format('Y-m-d').'.csv', ['Employee ID', 'Employee', 'Year', 'Month', 'Form Item', 'Relief', 'Amount', 'Entered'],
            $this->filteredQuery($request)->orderBy('year')->orderBy('month')->orderBy('id')->lazy()->map(fn (EmployeeTaxClaim $claim) => [
                $claim->employee->employee_id, $claim->employee->user->name, $claim->year, $claim->month ?? 'TP3',
                TaxReliefs::ITEMS[$claim->item]['form'], TaxReliefs::ITEMS[$claim->item]['label'], $claim->amount, $claim->created_at?->toDateString(),
            ]));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'year' => ['required', 'integer', 'between:'.TaxReliefs::FIRST_YEAR.','.(now()->year + 1)],
            // Empty: claimed with a previous employer.
            'month' => ['present', 'nullable', 'integer', 'between:1,12'],
            'item' => ['required', Rule::in(array_column(TaxReliefs::items($request->integer('year')), 'key'))],
            'amount' => ['required', 'decimal:0,2', 'gt:0', 'max:9999999999'],
        ], ['item.in' => __('This relief cannot be claimed in :year.', ['year' => $request->integer('year')])]);

        DB::transaction(function () use ($data) {
            // One claim at a time per employee, so two together cannot pass the limit.
            $employee = Employee::query()->lockForUpdate()->findOrFail((int) $data['employee_id']);
            $this->check($employee, $data);
            $employee->taxClaims()->create($data);
        });

        return $this->done(__('Claim added. Process the payroll run to update the payslips.'));
    }

    /**
     * A claim already used in a paid month can go too: that payslip keeps its tax, and the later ones of the year
     * make up the difference.
     */
    public function destroy(EmployeeTaxClaim $taxClaim): RedirectResponse
    {
        $taxClaim->delete();

        return $this->done(__('Claim removed. Process the payroll run to update the payslips.'));
    }

    /**
     * @param  array{employee_id: int, year: int, month: int|null, item: key-of<TaxReliefs::ITEMS>, amount: string}  $data
     */
    private function check(Employee $employee, array $data): void
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        $year = (int) $data['year'];

        if ($data['month'] !== null && $employee->monthIsPaid($year, (int) $data['month'])) {
            $fail('month', (int) $data['month'] === 12
                ? __('December is already paid, so the employee claims this in their yearly tax return.')
                : __('This month is already paid. Choose the next month: the tax for the rest of the year counts it in full.'));
        }

        if ($data['month'] === null && $data['item'] === TaxReliefs::ZAKAT) {
            $fail('item', __('Enter zakat from a previous employer under Employee Salaries, Pay from earlier in the year.'));
        }

        if ($data['item'] === 'alimony' && Contributions::taxCategory($employee) === 2) {
            $fail('item', __('Alimony cannot be claimed together with the spouse relief, which this employee gets.'));
        }

        $left = TaxReliefs::left($data['item'], $employee->taxClaims()->where('year', $year)->get());

        if ($left !== null && Money::toCents($data['amount']) > $left) {
            $fail('amount', $left === 0
                ? __('Nothing is left of this relief\'s yearly limit in :year.', ['year' => $year])
                : __('Only RM:left is left of this relief\'s yearly limit in :year.', ['left' => Money::format($left), 'year' => $year]));
        }
    }

    /**
     * @return Builder<EmployeeTaxClaim>
     */
    private function filteredQuery(Request $request): Builder
    {
        /** @var User $user */
        $user = $request->user();
        $search = addcslashes(trim($request->string('search')->toString()), '%_\\');

        return EmployeeTaxClaim::query()
            ->visibleTo($user)
            ->with(['employee:id,user_id,employee_id,gender', 'employee.user:id,name,email,avatar_path'])
            ->when($request->integer('employee_id'), fn ($q, $id) => $q->where('employee_id', $id))
            ->when($request->integer('year'), fn ($q, $year) => $q->where('year', $year))
            ->when($request->integer('month'), fn ($q, $month) => $q->where('month', $month))
            ->when($search, fn ($q) => $q->whereHas('employee', fn ($e) => $e
                ->where('employee_id', 'like', "%{$search}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%"))));
    }
}
