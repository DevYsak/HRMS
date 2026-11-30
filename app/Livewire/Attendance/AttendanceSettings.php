<?php

namespace App\Livewire\Attendance;

use App\Models\AttendanceScoreSetting;
use App\Models\AttendanceSetting;
use App\Models\Office;
use App\Models\ShiftSetting;
use App\Services\Attendance\MissedPunchTracker;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class AttendanceSettings extends Component
{
    public $settings;

    /**
     * Fallback shift, OT rate and check-in requirements. A plain array: with
     * legacy model binding off, wire:model on the Eloquent $settings threw
     * "Can't set model properties directly" and save() never wrote them.
     */
    public array $general = [];

    /** Engine policy thresholds (plain array so tests + binding both work). */
    public array $policy = [];

    /** Score-engine weights (Rule 11) — HR-editable, DB-driven. */
    public array $weights = [];

    public $offices;

    public $shifts;

    // Shift form fields (shared for create & edit)
    public string $shiftName = '';

    public string $shiftStart = '';

    public string $shiftEnd = '';

    public int $shiftGrace = 5;

    public float $shiftStandardHours = 9.0;

    /** When the shift's break starts (H:i), or '' for no scheduled break. */
    public string $shiftBreakStart = '';

    /** How long the break is, in minutes. */
    public int $shiftBreakMinutes = 60;

    public string $shiftDescription = '';

    public ?int $editingShiftId = null;

    public bool $showShiftModal = false;

    /** Non-working weekdays as Carbon dayOfWeek numbers (0 = Sunday … 6 = Saturday). */
    public array $weeklyOffDays = [];

    /** The 10 configurable score-weight keys (Rule 11). */
    private const WEIGHT_KEYS = [
        'late_arrival_penalty', 'late_per_30m_penalty', 'early_exit_penalty',
        'missing_punch_penalty', 'auto_punch_out_penalty', 'regularization_penalty',
        'break_violation_penalty', 'short_hours_penalty', 'overtime_bonus', 'holiday_work_bonus',
    ];

    protected $rules = [
        'general.shift_start' => 'required|date_format:H:i',
        'general.shift_end' => 'required|date_format:H:i',
        'general.ot_rate_per_hour' => 'required|numeric|min:0|max:100000',
        'general.requires_location' => 'boolean',
        'general.requires_qr' => 'boolean',
        'general.requires_photo' => 'boolean',
        'policy.late_grace_period' => 'required|integer|min:0|max:120',
        'policy.late_warning_threshold' => 'required|integer|min:1|max:31',
        'policy.auto_checkout_buffer_minutes' => 'required|integer|min:0|max:240',
        'policy.missed_punch_monthly_allowance' => 'required|integer|min:1|max:50',
        'policy.missed_punch_warning_at' => 'required|integer|min:0|max:50',
        'policy.missed_punch_starts_on' => 'nullable|date_format:Y-m-d',
    ];

    public function mount(): void
    {
        abort_unless(Auth::user()->canManageSettings(), 403);

        $this->settings = AttendanceSetting::firstOrCreate([]);
        $this->general = [
            'shift_start' => substr((string) ($this->settings->shift_start ?: '09:00'), 0, 5),
            'shift_end' => substr((string) ($this->settings->shift_end ?: '18:00'), 0, 5),
            'ot_rate_per_hour' => (float) ($this->settings->ot_rate_per_hour ?? 0),
            'requires_location' => (bool) $this->settings->requires_location,
            'requires_photo' => (bool) $this->settings->requires_photo,
            'requires_qr' => (bool) $this->settings->requires_qr,
        ];
        $this->policy = [
            'late_grace_period' => (int) ($this->settings->late_grace_period ?? 15),
            'late_warning_threshold' => (int) ($this->settings->late_warning_threshold ?? 3),
            'auto_checkout_buffer_minutes' => (int) ($this->settings->auto_checkout_buffer_minutes ?? 30),
            'missed_punch_monthly_allowance' => (int) ($this->settings->missed_punch_monthly_allowance ?? MissedPunchTracker::DEFAULT_ALLOWANCE),
            'missed_punch_warning_at' => (int) ($this->settings->missed_punch_warning_at ?? MissedPunchTracker::DEFAULT_WARNING_AT),
            'missed_punch_starts_on' => $this->settings->missed_punch_starts_on?->toDateString() ?? '',
        ];

        $this->weeklyOffDays = AttendanceSetting::weeklyOffDays();

        $scores = AttendanceScoreSetting::current();
        $this->weights = collect(self::WEIGHT_KEYS)->mapWithKeys(fn ($k) => [$k => (float) $scores->{$k}])->all();

        $this->offices = Office::all();
        $this->loadShifts();
    }

    // ─── Global Settings ──────────────────────────────────────────────────────

    public function save(): void
    {
        abort_unless(Auth::user()->canManageSettings(), 403);

        $this->validate();

        // At least one working day must remain, or every employee would be
        // permanently off and attendance would stop meaning anything.
        $offDays = array_values(array_unique(array_map('intval', $this->weeklyOffDays)));
        if (count($offDays) >= 7) {
            \Flux::toast('At least one day must remain a working day.', variant: 'danger');

            return;
        }

        $this->settings->fill([
            'shift_start' => $this->general['shift_start'],
            'shift_end' => $this->general['shift_end'],
            'ot_rate_per_hour' => (float) $this->general['ot_rate_per_hour'],
            'requires_location' => (bool) $this->general['requires_location'],
            'requires_photo' => (bool) $this->general['requires_photo'],
            'requires_qr' => (bool) $this->general['requires_qr'],
            'weekly_off_days' => $offDays !== [] ? $offDays : null,
            'late_grace_period' => $this->policy['late_grace_period'],
            'late_warning_threshold' => $this->policy['late_warning_threshold'],
            'auto_checkout_buffer_minutes' => $this->policy['auto_checkout_buffer_minutes'],
            'missed_punch_monthly_allowance' => (int) $this->policy['missed_punch_monthly_allowance'],
            'missed_punch_warning_at' => (int) $this->policy['missed_punch_warning_at'],
            'missed_punch_starts_on' => ($this->policy['missed_punch_starts_on'] ?? '') !== '' ? $this->policy['missed_punch_starts_on'] : null,
        ])->save();

        \Flux::toast('Attendance settings updated.');
    }

    /** Persist the Rule 11 score-engine weights. */
    public function saveScoreSettings(): void
    {
        abort_unless(Auth::user()->canManageSettings(), 403);

        $this->validate(collect(self::WEIGHT_KEYS)
            ->mapWithKeys(fn ($k) => ["weights.{$k}" => 'required|numeric|min:0|max:100'])->all());

        AttendanceScoreSetting::current()->update($this->weights);
        \Flux::toast('Attendance score weights updated.');
    }

    public function updateOffice($id, $lat, $lng, $radius): void
    {
        abort_unless(Auth::user()->canManageSettings(), 403);

        $office = Office::findOrFail($id);
        $office->update([
            'latitude' => $lat !== '' && $lat !== null ? (float) $lat : null,
            'longitude' => $lng !== '' && $lng !== null ? (float) $lng : null,
            'radius' => $radius !== '' && $radius !== null ? (float) $radius : null,
        ]);
        $this->offices = Office::all();
        \Flux::toast('Office geofence updated.');
    }

    // ─── Shift Management ─────────────────────────────────────────────────────

    public function loadShifts(): void
    {
        $this->shifts = ShiftSetting::withCount('employees')->get();
    }

    public function openNewShift(): void
    {
        $this->reset(['shiftName', 'shiftStart', 'shiftEnd', 'shiftDescription', 'editingShiftId', 'shiftBreakStart']);
        $this->shiftGrace = 5;
        $this->shiftStandardHours = 9.0;
        $this->shiftBreakMinutes = 60;
        $this->resetErrorBag();
        $this->showShiftModal = true;
    }

    public function editShift(int $id): void
    {
        $shift = ShiftSetting::findOrFail($id);

        $this->editingShiftId = $id;
        $this->shiftName = $shift->name;
        $this->shiftStart = substr($shift->start_time, 0, 5); // HH:MM for <input type="time">
        $this->shiftEnd = substr($shift->end_time, 0, 5);
        $this->shiftGrace = $shift->grace_minutes;
        $this->shiftStandardHours = (float) $shift->standard_hours;
        $this->shiftBreakStart = $shift->break_start_time ? substr((string) $shift->break_start_time, 0, 5) : '';
        $this->shiftBreakMinutes = (int) ($shift->break_duration ?? 60);
        $this->shiftDescription = $shift->description ?? '';
        $this->resetErrorBag();
        $this->showShiftModal = true;
    }

    public function saveShift(): void
    {
        abort_unless(Auth::user()->canManageSettings(), 403);

        $this->validate([
            'shiftName' => 'required|string|max:100',
            'shiftStart' => 'required|date_format:H:i',
            'shiftEnd' => 'required|date_format:H:i',
            'shiftGrace' => 'required|integer|min:0|max:60',
            'shiftStandardHours' => 'required|numeric|min:1|max:24',
            'shiftBreakStart' => 'nullable|date_format:H:i',
            'shiftBreakMinutes' => 'required|integer|min:0|max:240',
        ]);

        // The break must sit inside the shift (an overnight shift wraps past midnight).
        if ($this->shiftBreakStart !== '') {
            $toMinutes = fn (string $hm): int => (int) substr($hm, 0, 2) * 60 + (int) substr($hm, 3, 2);
            [$start, $end, $break] = [$toMinutes($this->shiftStart), $toMinutes($this->shiftEnd), $toMinutes($this->shiftBreakStart)];
            $end = $end <= $start ? $end + 1440 : $end;
            $break = $break < $start ? $break + 1440 : $break;
            if ($break + $this->shiftBreakMinutes > $end) {
                $this->addError('shiftBreakStart', 'The break must fall between the shift start and end.');

                return;
            }
            if ($this->shiftBreakMinutes === 0) {
                $this->addError('shiftBreakMinutes', 'Give the break a length, or clear the break time.');

                return;
            }
        }

        $data = [
            'name' => $this->shiftName,
            'start_time' => $this->shiftStart.':00',
            'end_time' => $this->shiftEnd.':00',
            'grace_minutes' => $this->shiftGrace,
            'standard_hours' => $this->shiftStandardHours,
            'ot_threshold_hours' => $this->shiftStandardHours,
            'break_duration' => $this->shiftBreakMinutes,
            'break_start_time' => $this->shiftBreakStart !== '' ? $this->shiftBreakStart.':00' : null,
            'description' => $this->shiftDescription ?: null,
        ];

        if ($this->editingShiftId) {
            ShiftSetting::findOrFail($this->editingShiftId)->update($data);
            \Flux::toast('Shift updated successfully.');
        } else {
            ShiftSetting::create($data);
            \Flux::toast('Shift created successfully.');
        }

        $this->showShiftModal = false;
        $this->reset(['shiftName', 'shiftStart', 'shiftEnd', 'shiftDescription', 'editingShiftId', 'shiftBreakStart']);
        $this->shiftGrace = 5;
        $this->shiftStandardHours = 9.0;
        $this->shiftBreakMinutes = 60;
        $this->loadShifts();
    }

    public function deleteShift(int $id): void
    {
        abort_unless(Auth::user()->canManageSettings(), 403);

        $shift = ShiftSetting::withCount('employees')->findOrFail($id);

        if ($shift->employees_count > 0) {
            \Flux::toast("Cannot delete: {$shift->employees_count} employee(s) are assigned to this shift.", variant: 'danger');

            return;
        }

        $shift->delete();
        $this->loadShifts();
        \Flux::toast('Shift deleted.');
    }

    public function render()
    {
        abort_unless(Auth::user()->canManageSettings(), 403);

        return view('livewire.attendance.attendance-settings')
            ->layout('layouts.app', ['title' => 'Attendance Settings']);
    }
}
