<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pay that changes from month to month (overtime, bonus, absence...), the year-to-date figures an employee
     * brings along, and separate EPF and SOCSO / EIS flags on salary components (one "taxable" flag drove all).
     */
    public function up(): void
    {
        Schema::create('payroll_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->string('description')->nullable();
            // Overtime hours or absent days, kept for the payslip line.
            $table->decimal('quantity', 8, 2)->nullable();
            $table->decimal('amount', 15, 2);
            $table->boolean('from_attendance')->default(false);
            $table->timestamps();
        });

        Schema::create('employee_tax_openings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            // true: a previous employer's figures (Form TP3); false: this employer's months before payroll moved here.
            $table->boolean('previous_employer')->default(false);
            $table->decimal('gross', 15, 2)->default(0);
            $table->decimal('epf', 15, 2)->default(0);
            $table->decimal('pcb', 15, 2)->default(0);
            $table->decimal('zakat', 15, 2)->default(0);
            $table->timestamps();

            $table->unique(['employee_id', 'year', 'previous_employer']);
        });

        Schema::table('salary_components', function (Blueprint $table) {
            $table->boolean('subject_to_epf')->default(false)->after('is_taxable');
            $table->boolean('subject_to_socso')->default(false)->after('subject_to_epf');
        });

        // What "taxable" meant until now.
        DB::table('salary_components')->where('is_taxable', true)->update(['subject_to_epf' => true, 'subject_to_socso' => true]);
    }

    public function down(): void
    {
        Schema::table('salary_components', fn (Blueprint $table) => $table->dropColumn(['subject_to_epf', 'subject_to_socso']));
        Schema::dropIfExists('employee_tax_openings');
        Schema::dropIfExists('payroll_entries');
    }
};
