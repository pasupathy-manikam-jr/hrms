<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Several salaries per employee, each from its own start date. The salaries already there keep an empty start
     * date: they apply from the beginning, until a later one starts.
     */
    public function up(): void
    {
        Schema::table('employee_salaries', function (Blueprint $table) {
            $table->date('effective_from')->nullable()->after('employee_id');
            // When the pay itself was last entered or changed, to find completed runs it came too late for.
            $table->timestamp('pay_changed_at')->nullable()->after('notes');
        });

        // The new index first: MySQL needs one on employee_id for the foreign key.
        Schema::table('employee_salaries', fn (Blueprint $table) => $table->unique(['employee_id', 'effective_from']));
        Schema::table('employee_salaries', fn (Blueprint $table) => $table->dropUnique(['employee_id']));
    }

    /**
     * Back to one salary per employee: the one in force today stays, the rest of the history is lost.
     */
    public function down(): void
    {
        $today = now()->toDateString();

        foreach (DB::table('employee_salaries')->groupBy('employee_id')->havingRaw('count(*) > 1')->pluck('employee_id') as $employeeId) {
            $starts = DB::table('employee_salaries')->where('employee_id', $employeeId)->pluck('effective_from', 'id')
                ->map(fn ($start) => substr((string) $start, 0, 10))->sort();
            $current = $starts->filter(fn (string $start) => $start <= $today)->keys()->last() ?? $starts->keys()->first();
            DB::table('employee_salaries')->where('employee_id', $employeeId)->where('id', '!=', $current)->delete();
        }

        Schema::table('employee_salaries', fn (Blueprint $table) => $table->unique('employee_id'));
        Schema::table('employee_salaries', fn (Blueprint $table) => $table->dropUnique(['employee_id', 'effective_from']));
        Schema::table('employee_salaries', fn (Blueprint $table) => $table->dropColumn(['effective_from', 'pay_changed_at']));
    }
};
