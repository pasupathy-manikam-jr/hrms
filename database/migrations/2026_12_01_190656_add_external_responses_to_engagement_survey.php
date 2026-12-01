<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Surveys run outside HRMS (Google Forms / Jotform for a client) are imported: those responses have no
     * employee, carry the department as typed, and may hold a free-text comment. The campaign's headcount is
     * the number surveyed, for the response rate when they aren't our own employees.
     */
    public function up(): void
    {
        Schema::table('engagement_responses', function (Blueprint $table) {
            $table->foreignId('employee_id')->nullable()->change();
            $table->string('department_name', 100)->nullable()->after('department_id');
            $table->text('comment')->nullable()->after('tenure_band');
        });

        Schema::table('engagement_campaigns', function (Blueprint $table) {
            $table->unsignedInteger('headcount')->nullable()->after('min_group_size');
        });
    }

    public function down(): void
    {
        Schema::table('engagement_campaigns', function (Blueprint $table) {
            $table->dropColumn('headcount');
        });

        DB::table('engagement_responses')->whereNull('employee_id')->delete();

        Schema::table('engagement_responses', function (Blueprint $table) {
            $table->dropColumn(['department_name', 'comment']);
            $table->foreignId('employee_id')->nullable(false)->change();
        });
    }
};
