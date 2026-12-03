<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_advances', function (Blueprint $table) {
            // First day of the kinsena cutoff (the 1st or the 16th) whose
            // payroll starts collecting this advance. Null means "the next
            // payroll that runs", which is how advances behaved before.
            $table->date('deduct_starting')->nullable()->after('deduction_per_payroll');
        });
    }

    public function down(): void
    {
        Schema::table('cash_advances', function (Blueprint $table) {
            $table->dropColumn('deduct_starting');
        });
    }
};
