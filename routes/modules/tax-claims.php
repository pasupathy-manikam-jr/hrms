<?php

use App\Http\Controllers\Payroll\EmployeeBenefitController;
use App\Http\Controllers\Payroll\TaxClaimController;
use Illuminate\Support\Facades\Route;

// Both are inputs to an employee's pay, so they follow the employee salary permissions: everyone sees their own, and
// only someone who may edit every employee's salary changes them.
$edit = ['permission:edit-employee-salaries', 'permission:manage-any-employee-salaries'];

Route::middleware(['auth', 'verified', 'permission:manage-employee-salaries'])->prefix('hr')->name('hr.')->group(function () use ($edit) {
    Route::controller(TaxClaimController::class)->prefix('tax-claims')->name('tax-claims.')->group(function () use ($edit) {
        Route::get('/', 'index')->name('index');
        Route::get('export', 'export')->name('export');
        Route::post('/', 'store')->middleware($edit)->name('store');
        Route::delete('{taxClaim}', 'destroy')->middleware($edit)->name('destroy');
    });

    Route::controller(EmployeeBenefitController::class)->prefix('employee-benefits')->name('employee-benefits.')->group(function () use ($edit) {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware($edit)->name('store');
        Route::delete('{benefit}', 'destroy')->middleware($edit)->name('destroy');
    });
});
