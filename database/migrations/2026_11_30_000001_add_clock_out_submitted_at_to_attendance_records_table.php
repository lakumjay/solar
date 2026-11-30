<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            // Actual moment the employee pressed Time Out submit. Differs from
            // clock_out_at when a forgotten Time Out is submitted the next day
            // (clock_out_at then holds the scheduled shift end for hour maths).
            $table->dateTime('clock_out_submitted_at')->nullable()->after('clock_out_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropColumn('clock_out_submitted_at');
        });
    }
};
