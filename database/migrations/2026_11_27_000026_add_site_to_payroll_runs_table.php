<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A cutoff can be run one site at a time. A null site means the run
     * covered every site at once.
     */
    public function up(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->string('site')->nullable()->after('payroll_period_id');
            $table->index(['payroll_period_id', 'site']);
        });
    }

    public function down(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropIndex(['payroll_period_id', 'site']);
            $table->dropColumn('site');
        });
    }
};
