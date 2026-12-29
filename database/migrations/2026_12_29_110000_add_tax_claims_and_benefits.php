<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What else decides the monthly tax (PCB): reliefs claimed on Form TP1 or TP3, benefits in kind, disability.
     */
    public function up(): void
    {
        Schema::create('employee_tax_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            // The deduction month on Form TP1; null: claimed with a previous employer that year (Form TP3).
            $table->unsignedTinyInteger('month')->nullable();
            $table->string('item', 40);
            $table->decimal('amount', 15, 2);
            $table->timestamps();

            $table->index(['employee_id', 'year']);
        });

        Schema::create('employee_benefits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('kind', 10);
            $table->string('description');
            $table->unsignedTinyInteger('start_month');
            $table->unsignedTinyInteger('end_month');
            // monthly: the amount is per month; total: it is spread over the months from start to end.
            $table->string('basis', 10);
            $table->decimal('amount', 15, 2);
            $table->timestamps();

            $table->index(['employee_id', 'year']);
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->boolean('disabled')->default(false)->after('tax_children');
            $table->boolean('spouse_disabled')->default(false)->after('disabled');
        });
    }

    public function down(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn(['disabled', 'spouse_disabled']));
        Schema::dropIfExists('employee_benefits');
        Schema::dropIfExists('employee_tax_claims');
    }
};
