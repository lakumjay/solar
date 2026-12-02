<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Daily fixed-rate salary mode: employee earns a fixed Rs amount per attended
        // full day / half day instead of a prorated monthly salary.
        Schema::table('employee_salary_rates', function (Blueprint $table) {
            $table->string('salary_mode', 20)->default('monthly')->after('effective_month');
            $table->decimal('full_day_rate', 12, 2)->nullable()->after('monthly_salary');
            $table->decimal('half_day_rate', 12, 2)->nullable()->after('full_day_rate');
        });

        Schema::table('employee_salary_rates', function (Blueprint $table) {
            $table->decimal('monthly_salary', 12, 2)->nullable()->change();
        });

        // Which half of the day a half-day attendance belongs to:
        // first_half (morning) or second_half (afternoon).
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->string('half_day_part', 20)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropColumn('half_day_part');
        });

        Schema::table('employee_salary_rates', function (Blueprint $table) {
            $table->decimal('monthly_salary', 12, 2)->nullable(false)->change();
        });

        Schema::table('employee_salary_rates', function (Blueprint $table) {
            $table->dropColumn(['salary_mode', 'full_day_rate', 'half_day_rate']);
        });
    }
};
