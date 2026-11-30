<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Punch exceptions, beside the Face Recognition and ID card (ADMS) punches —
 * which are never changed:
 *  - missed_punch: an IN or OUT HR/Admin added because the employee missed
 *    the face or ID card punch. It writes one punch (source "exception")
 *    that the day's timeline pairs with the device punches; undoing it
 *    removes that punch.
 *  - suspected_proxy: a punch that looks like someone else's — an ID card
 *    used with no face all day, a punch on approved leave or outside
 *    employment, two devices at once, or cards repeatedly tapped together.
 *    For HR review only: it never changes attendance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->string('kind', 20);                         // missed_punch | suspected_proxy
            $table->string('direction', 3)->nullable();         // in | out
            $table->dateTime('punched_at')->nullable();         // the exception punch / the suspect punch
            $table->string('method', 20)->nullable();           // face | id_card
            $table->string('signal', 30)->nullable();           // proxy signal
            $table->foreignId('related_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('attendance_punch_id')->nullable()->constrained('attendance_punches')->nullOnDelete();
            $table->json('evidence')->nullable();
            $table->text('reason')->nullable();
            $table->string('status', 20);                       // applied | reverted | open | confirmed | dismissed
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->string('dedupe_key', 191)->nullable()->unique();
            $table->timestamps();

            $table->index(['kind', 'status', 'work_date']);
            $table->index(['employee_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_exceptions');
    }
};
