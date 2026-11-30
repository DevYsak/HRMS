<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a shift's break starts. With the break length (break_duration) it is
 * the shift's break window: time out inside it is the break, time out before
 * or after it is time away. Empty = no scheduled break (every step-out counts
 * as break, as before). HR sets it per shift on Attendance Settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shift_settings', function (Blueprint $table) {
            $table->time('break_start_time')->nullable()->after('break_duration');
        });
    }

    public function down(): void
    {
        Schema::table('shift_settings', function (Blueprint $table) {
            $table->dropColumn('break_start_time');
        });
    }
};
