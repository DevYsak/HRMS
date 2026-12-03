<?php

use App\Notifications\LeaveRequestNotification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Leave emails used to add the request's details under whatever text Admin
 * had saved. The details are part of the template now, so a text saved before
 * gets them at its end: the email it makes keeps saying what it said.
 */
return new class extends Migration
{
    private const DETAILS = <<<'TEMPLATE'
        Employee: {{employee_details}}
        Leave type: {{leave_type}}
        Dates: {{leave_dates}}
        Duration: {{duration}}
        Paid or unpaid: {{paid_status}}
        Status: {{status}}
        Decided by: {{decided_by}}
        Remarks: {{remarks}}
        Remaining balance: {{remaining_balance}}
        TEMPLATE;

    public function up(): void
    {
        if (! Schema::hasTable('notification_settings') || ! Schema::hasTable('notification_role_settings')) {
            return;
        }

        // The event itself and its stages ("…@approved").
        $settings = DB::table('notification_settings')->pluck('key', 'id')
            ->filter(fn (string $key) => Str::before($key, '@') === LeaveRequestNotification::class)
            ->keys()->all();

        $this->append('notification_settings', 'id', $settings);
        $this->append('notification_role_settings', 'notification_setting_id', $settings);
    }

    /** @param  array<int, int>  $settingIds */
    private function append(string $table, string $column, array $settingIds): void
    {
        $rows = DB::table($table)->whereIn($column, $settingIds)->whereNotNull('custom_body')->where('custom_body', '!=', '')->get(['id', 'custom_body']);

        foreach ($rows as $row) {
            if (! str_contains($row->custom_body, '{{leave_dates}}')) {
                DB::table($table)->where('id', $row->id)->update(['custom_body' => rtrim($row->custom_body)."\n\n".self::DETAILS]);
            }
        }
    }

    /** The saved texts stay as they are: the details read correctly either way. */
    public function down(): void {}
};
