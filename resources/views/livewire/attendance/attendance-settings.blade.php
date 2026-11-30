<flux:main class="min-h-screen bg-zinc-50 p-6 space-y-6">

    {{-- ─── PAGE HEADER ─── --}}
    <div class="pulse-action-bar">
        <div>
            <h1 class="pulse-page-title">Attendance Settings</h1>
            <p class="pulse-page-subtitle">Configure global rules, shifts, and geo-fencing locations.</p>
        </div>
        <flux:button wire:click="save" variant="primary" icon="check">Save Global Settings</flux:button>
    </div>

    {{-- ─── ROW 1: Global Rules + Geo-fencing ─── --}}
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">

        {{-- Global Rules --}}
        <div class="ui-surface p-6">
            <div class="mb-5 flex items-center gap-2">
                <div class="rounded-lg bg-sky-50 p-1.5 dark:bg-sky-900/20">
                    <flux:icon.cog-6-tooth class="size-4 text-sky-600 dark:text-sky-400" />
                </div>
                <h3 class="text-sm font-black text-zinc-900 dark:text-white">General Rules</h3>
            </div>

            <div
                class="mb-4 rounded-xl border border-zinc-100 bg-zinc-50 p-3 text-xs text-zinc-500 dark:border-zinc-800 dark:bg-zinc-800/50">
                <flux:icon.information-circle class="mb-0.5 inline size-3.5 text-zinc-400" />
                These are <strong>fallback</strong> times for employees with no shift assigned.
                Per-employee timing is controlled by the <strong>Shift Management</strong> section below.
            </div>

            <div class="space-y-4">
                <div class="grid grid-cols-2 gap-4">
                    <flux:input wire:model="general.shift_start" type="time" label="Default Start" />
                    <flux:input wire:model="general.shift_end" type="time" label="Default End" />
                </div>
                <flux:input wire:model="general.ot_rate_per_hour" type="number" step="0.01" min="0"
                    label="Overtime rate (₹ / hour)"
                    description="Used to compute OT pay when an overtime request is approved." />

                {{-- Working week — drives absence, attendance score, payable days and every report --}}
                <div>
                    <flux:label>Weekly offs</flux:label>
                    <flux:description>
                        Days that are never counted as working days. Anything not ticked is a working day, so an
                        employee without attendance on it is marked absent.
                    </flux:description>
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach([0 => 'Sun', 1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat'] as $dayNumber => $dayLabel)
                            <label class="cursor-pointer">
                                <input type="checkbox" wire:model="weeklyOffDays" value="{{ $dayNumber }}" class="peer sr-only">
                                <span class="inline-flex items-center rounded-lg border border-zinc-200 px-3 py-1.5 text-sm font-semibold text-zinc-600 transition-colors peer-checked:border-orange-500 peer-checked:bg-orange-50 peer-checked:text-orange-700 dark:border-zinc-700 dark:text-zinc-300 dark:peer-checked:border-orange-500/60 dark:peer-checked:bg-orange-500/10 dark:peer-checked:text-orange-400">
                                    {{ $dayLabel }}
                                </span>
                            </label>
                        @endforeach
                    </div>
                    @if(count($weeklyOffDays) >= 7)
                        <p class="mt-2 text-xs font-semibold text-rose-600">At least one day must remain a working day.</p>
                    @endif
                </div>

                {{-- Policy thresholds — drive the engine, editable without code --}}
                <div class="grid grid-cols-2 gap-4">
                    <flux:input wire:model="policy.late_grace_period" type="number" min="0" max="120" suffix="min"
                        label="Fallback grace period"
                        description="Grace for employees with no shift assigned." />
                    <flux:input wire:model="policy.late_warning_threshold" type="number" min="1" max="31"
                        label="Late-mark warning at"
                        description="Monthly late marks that trigger a warning letter." />
                </div>
                <div class="grid grid-cols-2 gap-4">
                    <flux:input wire:model="policy.auto_checkout_buffer_minutes" type="number" min="0" max="240" suffix="min"
                        label="Missing-checkout buffer"
                        description="A day is Missing Checkout at shift end + 1 hour. The system never creates a check-out; the employee regularises." />
                </div>
                {{-- Monthly missed-punch rules (every day of the calendar month, starting again on the 1st) --}}
                <div class="grid grid-cols-2 gap-4" data-missed-punch-settings>
                    <flux:input wire:model="policy.missed_punch_monthly_allowance" type="number" min="1" max="50"
                        label="Missed punches allowed per month"
                        description="Every day of the month counts, weekends too, starting again on the 1st. One more flags the employee for HR review; HR and the employee are told." />
                    <flux:input wire:model="policy.missed_punch_warning_at" type="number" min="0" max="50"
                        label="Early warning at"
                        description="Missed punches in a month that bring a warning to the employee. 0 = no early warning." />
                    <flux:input wire:model="policy.missed_punch_starts_on" type="date" data-missed-punch-starts-on
                        label="Missed-punch tracking starts on"
                        description="Nothing before this day is counted, shown, alerted, flagged or scored per punch. Leave empty to track every day." />
                </div>
                <div class="space-y-3 pt-2">
                    <flux:switch wire:model="general.requires_location" label="Require Geolocation"
                        description="Block clock-in if location is not shared." />
                    <flux:switch wire:model="general.requires_photo" label="Require Selfie Photo"
                        description="Block clock-in if a punch selfie is not captured." />
                    <flux:switch wire:model="general.requires_qr" label="Require QR Scan"
                        description="Require scanning a physical QR code at the office." />
                </div>
            </div>

            {{-- ═══ Attendance Score Weights (Rule 11 · HR-editable) ═══ --}}
            <div class="ui-surface p-6">
                <div class="mb-1 flex items-center gap-2">
                    <div class="rounded-lg bg-blue-50 p-1.5 dark:bg-blue-900/20"><flux:icon.scale class="size-4 text-blue-600 dark:text-blue-400" /></div>
                    <h3 class="text-sm font-black text-zinc-900 dark:text-white">Attendance Score Weights</h3>
                </div>
                <div class="mb-4 rounded-xl border border-zinc-100 bg-zinc-50 p-3 text-xs text-zinc-500 dark:border-zinc-800 dark:bg-zinc-800/50">
                    <flux:icon.information-circle class="mb-0.5 inline size-3.5 text-zinc-400" />
                    Points the engine deducts (penalties) or adds (bonuses) per day. Every day starts at 100.
                </div>
                <div class="grid grid-cols-2 gap-4">
                    <flux:input wire:model="weights.late_arrival_penalty" type="number" step="0.5" min="0" label="Late arrival" suffix="pts" />
                    <flux:input wire:model="weights.late_per_30m_penalty" type="number" step="0.5" min="0" label="Extra per 30 min late" suffix="pts" />
                    <flux:input wire:model="weights.early_exit_penalty" type="number" step="0.5" min="0" label="Early exit" suffix="pts" />
                    <flux:input wire:model="weights.missing_punch_penalty" type="number" step="0.5" min="0" label="Missing punch" suffix="pts" />
                    <flux:input wire:model="weights.auto_punch_out_penalty" type="number" step="0.5" min="0" label="Auto punch-out" suffix="pts" />
                    <flux:input wire:model="weights.regularization_penalty" type="number" step="0.5" min="0" label="Regularised day" suffix="pts" />
                    <flux:input wire:model="weights.break_violation_penalty" type="number" step="0.5" min="0" label="Break over allowance" suffix="pts" />
                    <flux:input wire:model="weights.short_hours_penalty" type="number" step="0.5" min="0" label="Short working hours" suffix="pts" />
                    <flux:input wire:model="weights.overtime_bonus" type="number" step="0.5" min="0" label="Overtime bonus" suffix="pts" />
                    <flux:input wire:model="weights.holiday_work_bonus" type="number" step="0.5" min="0" label="Holiday/weekend bonus" suffix="pts" />
                </div>
                <div class="mt-4 flex justify-end">
                    <flux:button wire:click="saveScoreSettings" variant="primary" icon="check" size="sm">Save Score Weights</flux:button>
                </div>
            </div>
        </div>

        {{-- Geo-fencing Locations --}}
        <div class="space-y-4 lg:col-span-2">
            <div
                class="ui-surface p-6">
                <div class="mb-5 flex items-center gap-2">
                    <div class="rounded-lg bg-sky-50 p-1.5 dark:bg-sky-900/20">
                        <flux:icon.map-pin class="size-4 text-sky-600 dark:text-sky-400" />
                    </div>
                    <h3 class="text-sm font-black text-zinc-900 dark:text-white">Office Geo-fencing</h3>
                </div>

                <div class="space-y-4">
                    @foreach($offices as $office)
                        <div class="rounded-xl border border-zinc-100 bg-zinc-50/50 p-4 dark:border-zinc-800 dark:bg-zinc-800/30"
                            x-data="{ id: {{ $office->id }}, lat: '{{ $office->latitude }}', lng: '{{ $office->longitude }}', radius: '{{ $office->radius }}' }">
                            <div class="mb-4 flex items-start justify-between">
                                <div>
                                    <div class="text-sm font-bold text-zinc-900 dark:text-white">{{ $office->name }}</div>
                                    <div class="text-xs text-zinc-400">{{ $office->city }}, {{ $office->country }}</div>
                                </div>
                                <flux:button x-on:click="$wire.updateOffice(id, lat, lng, radius)" size="sm" variant="ghost"
                                    icon="arrow-path">
                                    Update
                                </flux:button>
                            </div>
                            <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
                                <flux:input x-model="lat" label="Latitude" placeholder="0.000000" />
                                <flux:input x-model="lng" label="Longitude" placeholder="0.000000" />
                                <flux:input x-model="radius" label="Radius (meters)" placeholder="200" />
                            </div>
                            <div class="mt-3 flex items-center gap-1.5 text-[11px] text-zinc-400">
                                <flux:icon.information-circle class="size-3.5 shrink-0" />
                                Employees at this office must be within this radius to clock in.
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>

    {{-- ─── ROW 2: Shift Management ─── --}}
    <div class="ui-surface">

        {{-- Section header --}}
        <div class="flex items-center justify-between border-b border-zinc-50 px-6 py-4 dark:border-zinc-800">
            <div class="flex items-center gap-3">
                <div class="rounded-lg bg-violet-50 p-1.5 dark:bg-violet-900/20">
                    <flux:icon.clock class="size-4 text-violet-600 dark:text-violet-400" />
                </div>
                <div>
                    <h3 class="text-sm font-black text-zinc-900 dark:text-white">Shift Management</h3>
                    <p class="text-[11px] text-zinc-400">Define named shifts — each employee is assigned one, which
                        controls their late-detection time.</p>
                </div>
            </div>
            <flux:button wire:click="openNewShift" variant="primary" icon="plus" size="sm">New Shift</flux:button>
        </div>

        {{-- How it works callout --}}
        <div
            class="mx-6 mt-4 rounded-xl border border-blue-100 bg-blue-50 p-4 dark:border-blue-900/40 dark:bg-blue-950/20">
            <div class="flex gap-3">
                <flux:icon.light-bulb class="mt-0.5 size-4 shrink-0 text-blue-600 dark:text-blue-400" />
                <div class="text-xs leading-relaxed text-blue-700 dark:text-blue-300">
                    <strong>How shift detection works:</strong>
                    When an employee clocks in, the system reads their assigned shift's <strong>Start Time</strong>.
                    If clock-in time is beyond <strong>Start Time + Grace Period</strong>, they are flagged <span
                        class="font-black text-amber-600">LATE</span>.<br>
                    <span class="mt-1 block">
                        Example — <strong>UK Sales Shift</strong> starts at 1:00 PM with 5 min grace →
                        clocking in at 1:06 PM or later = <span class="font-black text-amber-600">LATE</span>.
                    </span>
                    Assign a shift to an employee in <strong>Employee Management → Edit Employee → Shift</strong>.
                </div>
            </div>
        </div>

        {{-- Shifts table --}}
        <div class="mt-4 overflow-x-auto">
            <table class="w-full text-left">
                <thead>
                    <tr class="border-b border-zinc-50 bg-zinc-50/50 dark:border-zinc-800/50 dark:bg-zinc-950/30">
                        <th class="py-3 pl-6 pr-4 text-[10px] font-black uppercase tracking-[0.12em] text-zinc-400">
                            Shift Name</th>
                        <th class="px-4 py-3 text-[10px] font-black uppercase tracking-[0.12em] text-zinc-400">Start
                            Time</th>
                        <th class="px-4 py-3 text-[10px] font-black uppercase tracking-[0.12em] text-zinc-400">End Time
                        </th>
                        <th
                            class="px-4 py-3 text-center text-[10px] font-black uppercase tracking-[0.12em] text-zinc-400">
                            Grace</th>
                        <th
                            class="px-4 py-3 text-center text-[10px] font-black uppercase tracking-[0.12em] text-zinc-400">
                            Break</th>
                        <th
                            class="px-4 py-3 text-center text-[10px] font-black uppercase tracking-[0.12em] text-zinc-400">
                            Std Hrs</th>
                        <th
                            class="px-4 py-3 text-center text-[10px] font-black uppercase tracking-[0.12em] text-zinc-400">
                            Employees</th>
                        <th
                            class="py-3 pr-6 text-right text-[10px] font-black uppercase tracking-[0.12em] text-zinc-400">
                            Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-50 dark:divide-zinc-800/30">
                    @forelse($shifts as $shift)
                        <tr class="transition-colors hover:bg-zinc-50/60 dark:hover:bg-zinc-800/20">
                            <td class="py-4 pl-6 pr-4">
                                <div class="text-sm font-bold text-zinc-900 dark:text-white">{{ $shift->name }}</div>
                                @if($shift->description)
                                    <div class="text-[11px] text-zinc-400">{{ $shift->description }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-4">
                                <div
                                    class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-50 px-2.5 py-1 text-xs font-black text-emerald-700 dark:bg-emerald-900/20 dark:text-emerald-400">
                                    <flux:icon.arrow-right-circle class="size-3" />
                                    {{ \Illuminate\Support\Carbon::parse($shift->start_time)->toImmutable()->userTime() }}
                                </div>
                            </td>
                            <td class="px-4 py-4">
                                <div
                                    class="inline-flex items-center gap-1.5 rounded-lg bg-zinc-50 px-2.5 py-1 text-xs font-bold text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400">
                                    <flux:icon.arrow-left-circle class="size-3" />
                                    {{ \Illuminate\Support\Carbon::parse($shift->end_time)->toImmutable()->userTime() }}
                                </div>
                            </td>
                            <td class="px-4 py-4 text-center">
                                <span
                                    class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2.5 py-1 text-[11px] font-black text-amber-700 dark:bg-amber-900/20 dark:text-amber-400">
                                    <flux:icon.clock class="size-3" />
                                    {{ $shift->grace_minutes }}m
                                </span>
                            </td>
                            <td class="px-4 py-4 text-center" data-shift-break="{{ $shift->id }}">
                                @if($shift->break_start_time && (int) $shift->break_duration > 0)
                                    <span class="text-xs font-bold text-zinc-800 dark:text-zinc-100">{{ \Illuminate\Support\Carbon::parse($shift->break_start_time)->toImmutable()->userTime() }}</span>
                                    <span class="block text-[11px] text-zinc-400">{{ (int) $shift->break_duration }} min</span>
                                @else
                                    <span class="text-xs font-semibold text-amber-600 dark:text-amber-400" title="Every step-out counts as break until a break time is set">Not set</span>
                                @endif
                            </td>
                            <td class="px-4 py-4 text-center">
                                <span
                                    class="text-sm font-black text-zinc-900 dark:text-white">{{ (float) $shift->standard_hours }}h</span>
                            </td>
                            <td class="px-4 py-4 text-center">
                                <span
                                    class="inline-flex size-7 items-center justify-center rounded-full bg-zinc-100 text-xs font-black text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">
                                    {{ $shift->employees_count }}
                                </span>
                            </td>
                            <td class="py-4 pr-6 text-right">
                                <div class="flex items-center justify-end gap-2">
                                    <flux:button wire:click="editShift({{ $shift->id }})" size="sm" variant="ghost"
                                        icon="pencil-square">
                                        Edit
                                    </flux:button>
                                    <flux:button wire:click="deleteShift({{ $shift->id }})"
                                        wire:confirm="Delete '{{ $shift->name }}'? This cannot be undone." size="sm"
                                        variant="ghost" class="text-rose-500 hover:text-rose-700">
                                        Delete
                                    </flux:button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="py-14 text-center">
                                <div class="flex flex-col items-center gap-3">
                                    <div
                                        class="flex size-14 items-center justify-center rounded-2xl bg-zinc-50 dark:bg-zinc-800">
                                        <flux:icon.clock class="size-7 text-zinc-300 dark:text-zinc-600" />
                                    </div>
                                    <div>
                                        <p class="text-sm font-bold text-zinc-400">No shifts configured yet.</p>
                                        <p class="mt-0.5 text-xs text-zinc-300 dark:text-zinc-600">Click "New Shift" to add
                                            IT Shift, UK Sales Shift, etc.</p>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="h-4"></div>
    </div>

    {{-- ─── SHIFT CREATE / EDIT MODAL ─── --}}
    @if($showShiftModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4" x-data
            x-on:keydown.escape.window="$wire.set('showShiftModal', false)">
            <div class="absolute inset-0 bg-black/40 backdrop-blur-sm" @click="$wire.set('showShiftModal', false)"></div>
            <div
                class="relative w-full max-w-lg bg-white dark:bg-zinc-800 rounded-2xl shadow-xl ring ring-black/5 dark:ring-zinc-700 p-6 max-h-[90vh] overflow-y-auto">
                <button type="button" @click="$wire.set('showShiftModal', false)"
                    class="absolute top-4 right-4 text-zinc-400 hover:text-zinc-600 dark:hover:text-zinc-200 transition-colors">
                    <svg class="size-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>

                <div class="space-y-6">
                    <div class="flex items-start gap-3">
                        <div class="shrink-0 rounded-xl bg-violet-50 p-2.5 dark:bg-violet-900/20">
                            <flux:icon.clock class="size-5 text-violet-600 dark:text-violet-400" />
                        </div>
                        <div>
                            <flux:heading size="lg">{{ $editingShiftId ? 'Edit Shift' : 'New Shift' }}</flux:heading>
                            <flux:subheading>
                                {{ $editingShiftId ? 'Update the shift timing and grace period.' : 'Define a new named shift for your team.' }}
                            </flux:subheading>
                        </div>
                    </div>

                    <div class="space-y-4">
                        <flux:input wire:model="shiftName" label="Shift Name" placeholder="e.g. IT Shift, UK Sales Shift"
                            required />

                        <div class="grid grid-cols-2 gap-4">
                            <flux:input wire:model="shiftStart" type="time" label="Start Time" required />
                            <flux:input wire:model="shiftEnd" type="time" label="End Time" required />
                        </div>

                        <div class="grid grid-cols-2 gap-4">
                            <flux:field>
                                <flux:label>Grace Period (minutes)</flux:label>
                                <flux:input wire:model="shiftGrace" type="number" min="0" max="60" suffix="mins" required />
                                <flux:description>Clock-in allowed within this buffer after Start Time without being marked
                                    Late.</flux:description>
                            </flux:field>
                            <flux:field>
                                <flux:label>Standard Hours</flux:label>
                                <flux:input wire:model="shiftStandardHours" type="number" step="0.5" min="1" max="24"
                                    suffix="hrs" required />
                                <flux:description>Expected net work hours per day (used for OT calculation).
                                </flux:description>
                            </flux:field>
                        </div>

                        <div class="grid grid-cols-2 gap-4" data-shift-break-fields>
                            <flux:field>
                                <flux:label>Break starts at</flux:label>
                                <flux:input wire:model="shiftBreakStart" type="time" />
                                <flux:error name="shiftBreakStart" />
                            </flux:field>
                            <flux:field>
                                <flux:label>Break length</flux:label>
                                <flux:input wire:model="shiftBreakMinutes" type="number" min="0" max="240" suffix="mins" required />
                                <flux:error name="shiftBreakMinutes" />
                            </flux:field>
                            <flux:description class="col-span-2">Time out inside the break counts as break. Time out before or after it shows as time away. The web Break button works only during the break. Leave the time empty to count every step-out as break.</flux:description>
                        </div>

                        <flux:input wire:model="shiftDescription" label="Description (optional)"
                            placeholder="e.g. UK sales team aligned to BST business hours" />

                        {{-- Live preview --}}
                        @if($shiftStart && $shiftEnd)
                            <div
                                class="rounded-xl border border-violet-100 bg-violet-50 p-3 dark:border-violet-900/40 dark:bg-violet-950/20">
                                <p class="text-xs font-bold text-orange-700 dark:text-violet-300">
                                    <flux:icon.eye class="inline size-3.5 mr-1" />
                                    Preview: Clock-in deadline =
                                    <span class="font-black">
                                        {{ \Illuminate\Support\Carbon::parse($shiftStart)->addMinutes((int) $shiftGrace)->toImmutable()->userTime() }}
                                    </span>
                                    ({{ $shiftStart }} + {{ $shiftGrace }} min grace)
                                </p>
                            </div>
                        @endif
                    </div>

                    <div class="flex justify-end gap-3 pt-2">
                        <button type="button" @click="$wire.set('showShiftModal', false)"
                            class="px-4 py-2 text-sm font-semibold text-zinc-600 dark:text-zinc-300 border border-zinc-200 dark:border-zinc-600 rounded-xl hover:bg-zinc-50 dark:hover:bg-zinc-700 transition-colors">Cancel</button>
                        <flux:button wire:click="saveShift" variant="primary">
                            {{ $editingShiftId ? 'Update Shift' : 'Create Shift' }}
                        </flux:button>
                    </div>
                </div>

            </div>
        </div>
    @endif

</flux:main>