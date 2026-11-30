<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A device punch HR set aside because it is not the employee's own — an ID
 * card OUT a colleague punched with their card, or theirs punched with a
 * colleague's card. The punch row and its device data stay exactly as the
 * device sent them (and the sync never writes these columns); the timeline
 * simply leaves it out. Cleared when HR undoes the approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->dateTime('excluded_at')->nullable()->after('lng');
            $table->string('excluded_reason', 255)->nullable()->after('excluded_at');
            $table->foreignId('excluded_exception_id')->nullable()->after('excluded_reason')
                ->constrained('attendance_exceptions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('excluded_exception_id');
            $table->dropColumn(['excluded_at', 'excluded_reason']);
        });
    }
};
