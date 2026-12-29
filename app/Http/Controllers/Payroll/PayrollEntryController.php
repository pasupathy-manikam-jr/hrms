<?php

namespace App\Http\Controllers\Payroll;

use App\Http\Controllers\Controller;
use App\Models\PayrollEntry;
use App\Models\PayrollRun;
use App\Support\AttendancePay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The extra pay and deductions of a draft payroll run, typed in or taken from attendance. They reach the payslips
 * the next time the run is processed.
 */
class PayrollEntryController extends Controller
{
    public function store(Request $request, PayrollRun $payrollRun): RedirectResponse
    {
        if ($payrollRun->isLocked()) {
            return $this->toast('error', __('This payroll run is locked.'));
        }

        $payrollRun->entries()->create($request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employee_salaries', 'employee_id')->where('is_active', true)],
            'kind' => ['required', Rule::in(array_keys(PayrollEntry::KINDS))],
            'description' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'decimal:0,2', 'gt:0', 'max:9999999999'],
        ], [
            'employee_id.exists' => __('This employee has no active salary.'),
        ]));

        return $this->done(__('Added. Process the payroll run to update the payslips.'));
    }

    public function destroy(PayrollRun $payrollRun, PayrollEntry $entry): RedirectResponse
    {
        if ($payrollRun->isLocked()) {
            return $this->toast('error', __('This payroll run is locked.'));
        }

        $entry->delete();

        return $this->done(__('Removed. Process the payroll run to update the payslips.'));
    }

    /**
     * Replace the entries taken from attendance: overtime, rest-day and holiday work, and absent days.
     */
    public function attendance(PayrollRun $payrollRun): RedirectResponse
    {
        if ($payrollRun->isLocked()) {
            return $this->toast('error', __('This payroll run is locked.'));
        }

        if ($payrollRun->payroll_frequency === 'one_off') {
            return $this->toast('error', __('A one-off run has no attendance to take.'));
        }

        $result = AttendancePay::import($payrollRun);
        $warnings = array_filter([
            $result['over_wage_limit'] === [] ? null : __('Overtime not added for people earning above RM4,000, whose contract decides it: :names.', ['names' => implode(', ', $result['over_wage_limit'])]),
            $result['over_hours'] === [] ? null : __('More than 104 overtime hours: :names.', ['names' => implode(', ', $result['over_hours'])]),
            $result['incomplete'] === [] ? null : __('Half days or days with no attendance, not taken off: :names.', ['names' => implode(', ', $result['incomplete'])]),
        ]);

        return $this->toast($warnings === [] ? 'success' : 'warning', implode(' ', [__(':count lines added from attendance.', ['count' => $result['entries']]), ...$warnings]));
    }
}
