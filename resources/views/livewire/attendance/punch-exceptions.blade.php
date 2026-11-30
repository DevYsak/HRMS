{{--
    Attendance → Punch Exceptions (HR / admins). IN / OUT exceptions for a
    missed Face Recognition or ID card punch, and suspected proxy attendance
    to review. Face recognition and ID card (ADMS) punches are never changed.
--}}
@use('App\Models\AttendanceException')

@php
    $chip = [
        'applied' => 'bg-emerald-50 text-emerald-700 ring-emerald-200 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-500/30',
        'reverted' => 'bg-zinc-100 text-zinc-600 ring-zinc-200 dark:bg-white/5 dark:text-zinc-300 dark:ring-white/10',
        'open' => 'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-500/30',
        'confirmed' => 'bg-rose-50 text-rose-700 ring-rose-200 dark:bg-rose-500/10 dark:text-rose-300 dark:ring-rose-500/30',
        'dismissed' => 'bg-zinc-100 text-zinc-600 ring-zinc-200 dark:bg-white/5 dark:text-zinc-300 dark:ring-white/10',
    ];
    $statusLabel = ['applied' => 'Applied', 'reverted' => 'Undone', 'open' => 'To review', 'confirmed' => 'Proxy confirmed', 'dismissed' => 'Dismissed'];
    $input = 'rounded-lg border border-zinc-200 bg-white px-3 py-1.5 text-[13px] text-zinc-700 focus:border-orange-400 focus:ring-0 dark:border-white/10 dark:bg-zinc-900 dark:text-zinc-200';
    $isProxy = $tab === 'proxy';
@endphp

<flux:main class="min-h-screen bg-[#FFF8F3] p-4 md:p-6">
<div class="mx-auto max-w-[1400px] space-y-4" data-punch-exceptions>

    {{-- Header --}}
    <header class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="pulse-page-title">Punch Exceptions</h1>
            <p class="mt-1 max-w-3xl text-[13px] text-zinc-500 dark:text-zinc-400">
                Add an IN or OUT when an employee missed the face recognition or ID card punch, and review attendance that looks like someone else punched it.
                Face recognition and ID card punches are never changed.
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button type="button" wire:click="checkNow" wire:loading.attr="disabled" wire:target="checkNow"
                class="inline-flex items-center gap-1.5 rounded-lg border border-zinc-200 bg-white px-3 py-2 text-[13px] font-medium text-zinc-700 transition hover:bg-zinc-50 dark:border-white/10 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-white/5" data-check-proxy>
                <flux:icon.shield-exclamation class="size-4 text-orange-500" /> Check for proxy now
            </button>
            <button type="button" wire:click="openAdd" data-add-exception
                class="inline-flex items-center gap-1.5 rounded-lg bg-orange-500 px-4 py-2 text-[13px] font-semibold text-white shadow-sm transition hover:bg-orange-600">
                <flux:icon.plus class="size-4" /> Add IN / OUT exception
            </button>
        </div>
    </header>

    {{-- Tabs + filters --}}
    <section class="ui-surface">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-orange-100/70 px-4 pt-2 dark:border-white/10">
            <nav class="-mb-px flex items-center gap-1" aria-label="Punch exception views">
                @foreach(\App\Livewire\Attendance\PunchExceptions::TABS as $key => $label)
                    <button type="button" wire:click="$set('tab', '{{ $key }}')" data-tab="{{ $key }}" @class([
                        'inline-flex items-center gap-2 border-b-2 px-3 py-2.5 text-[13px] font-semibold transition',
                        'border-orange-500 text-orange-600 dark:text-orange-400' => $tab === $key,
                        'border-transparent text-zinc-500 hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-100' => $tab !== $key,
                    ])>
                        {{ $label }}
                        @if($key === 'proxy' && $openProxy > 0)<span class="rounded-full bg-rose-500 px-1.5 py-px text-[11px] font-semibold text-white" data-open-proxy>{{ $openProxy }}</span>@endif
                    </button>
                @endforeach
            </nav>
            <div class="flex flex-wrap items-center gap-2 pb-2">
                <div class="relative">
                    <flux:icon.magnifying-glass class="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-zinc-400" />
                    <input type="search" wire:model.live.debounce.400ms="search" placeholder="Search employee…" aria-label="Search employee" class="{{ $input }} w-48 pl-8">
                </div>
                <input type="date" wire:model.live="from" max="{{ now()->toDateString() }}" aria-label="From" class="{{ $input }}">
                <span class="text-zinc-300">–</span>
                <input type="date" wire:model.live="to" max="{{ now()->toDateString() }}" aria-label="To" class="{{ $input }}">
                <select wire:model.live="status" aria-label="Status" class="{{ $input }} pr-8">
                    @if($isProxy)
                        <option value="">To review</option>
                        <option value="confirmed">Proxy confirmed</option>
                        <option value="dismissed">Dismissed</option>
                    @else
                        <option value="">Any status</option>
                        <option value="applied">Applied</option>
                        <option value="reverted">Undone</option>
                    @endif
                    <option value="all">All</option>
                </select>
                @if($isProxy)
                    <select wire:model.live="signal" aria-label="Signal" class="{{ $input }} pr-8">
                        <option value="">Every signal</option>
                        @foreach(AttendanceException::SIGNALS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    </select>
                @endif
            </div>
        </div>

        @if($rows->isEmpty())
            <div class="px-5 py-14 text-center">
                <flux:icon :icon="$isProxy ? 'shield-check' : 'finger-print'" class="mx-auto mb-2 size-9 text-zinc-300" />
                <p class="text-sm text-zinc-500">{{ $isProxy ? 'Nothing to review — no suspected proxy attendance in these dates.' : 'No IN / OUT exceptions in these dates.' }}</p>
            </div>
        @elseif(! $isProxy)
            <div class="overflow-x-auto">
                <table class="w-full min-w-[980px] text-left text-[13px]" data-exceptions-table>
                    <thead class="border-b border-orange-100/70 bg-orange-50/40 text-[11px] font-semibold uppercase tracking-wide text-zinc-500 dark:border-white/10 dark:bg-white/[0.02] dark:text-zinc-400">
                        <tr><th class="px-5 py-2.5">Date</th><th class="py-2.5">Employee</th><th class="py-2.5">Punch added</th><th class="py-2.5">Missed</th><th class="py-2.5">Reason</th><th class="py-2.5">By</th><th class="py-2.5">Status</th><th class="px-5 py-2.5"><span class="sr-only">Actions</span></th></tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-white/5">
                        @foreach($rows as $row)
                            <tr wire:key="exception-{{ $row->id }}" data-exception-row="{{ $row->id }}" class="align-middle text-zinc-700 dark:text-zinc-200">
                                <td class="whitespace-nowrap px-5 py-3">{{ $row->work_date->toImmutable()->userDate() }}<div class="text-xs text-zinc-400">{{ $row->work_date->format('l') }}</div></td>
                                <td class="py-3"><div class="font-semibold text-zinc-900 dark:text-white">{{ $row->employee?->user?->name ?? '—' }}</div><div class="text-xs text-zinc-500">{{ $row->employee?->employee_id }}@if($row->employee?->department) · {{ $row->employee->department->name }}@endif</div></td>
                                <td class="whitespace-nowrap py-3">
                                    <span @class(['mr-1.5 rounded px-1.5 py-0.5 text-[11px] font-semibold', 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300' => $row->direction === 'in', 'bg-orange-50 text-orange-700 dark:bg-orange-500/10 dark:text-orange-300' => $row->direction === 'out'])>{{ strtoupper((string) $row->direction) }}</span>
                                    <span class="font-semibold tabular-nums">{{ $row->punched_at?->toImmutable()->userTime() }}</span>
                                </td>
                                <td class="py-3">{{ $row->methodLabel() }}</td>
                                <td class="max-w-xs py-3"><span class="line-clamp-2" title="{{ $row->reason }}">{{ $row->reason }}</span></td>
                                <td class="py-3"><div>{{ $row->creator?->name ?? '—' }}</div><div class="text-xs text-zinc-400 tabular-nums">{{ $row->created_at?->toImmutable()->userDateTime() }}</div></td>
                                <td class="py-3">
                                    <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $chip[$row->status] ?? $chip['reverted'] }}">{{ $statusLabel[$row->status] ?? ucfirst($row->status) }}</span>
                                    @if($row->status === 'reverted' && $row->review_note)<div class="mt-0.5 text-xs text-zinc-500" title="{{ $row->review_note }}">by {{ $row->reviewer?->name ?? '—' }}</div>@endif
                                </td>
                                <td class="px-5 py-3 text-right">
                                    @if($row->status === 'applied')
                                        <button type="button" wire:click="openAct({{ $row->id }}, 'undo')" class="rounded-lg border border-zinc-200 px-2.5 py-1 text-xs font-semibold text-zinc-600 transition hover:border-rose-300 hover:bg-rose-50 hover:text-rose-700 dark:border-white/10 dark:text-zinc-300" data-undo="{{ $row->id }}">Undo</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[1040px] text-left text-[13px]" data-proxy-table>
                    <thead class="border-b border-orange-100/70 bg-orange-50/40 text-[11px] font-semibold uppercase tracking-wide text-zinc-500 dark:border-white/10 dark:bg-white/[0.02] dark:text-zinc-400">
                        <tr><th class="px-5 py-2.5">Date</th><th class="py-2.5">Employee</th><th class="py-2.5">Why it looks like proxy</th><th class="py-2.5">Punches</th><th class="py-2.5">Status</th><th class="px-5 py-2.5"><span class="sr-only">Actions</span></th></tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-white/5">
                        @foreach($rows as $row)
                            @php
                                $names = [$row->employee_id => $row->employee?->user?->name, $row->related_employee_id => $row->relatedEmployee?->user?->name];
                            @endphp
                            <tr wire:key="proxy-{{ $row->id }}" data-proxy-row="{{ $row->id }}" data-signal="{{ $row->signal }}" class="align-top text-zinc-700 dark:text-zinc-200">
                                <td class="whitespace-nowrap px-5 py-3">{{ $row->work_date->toImmutable()->userDate() }}<div class="text-xs text-zinc-400">{{ $row->work_date->format('l') }}</div></td>
                                <td class="py-3">
                                    <div class="font-semibold text-zinc-900 dark:text-white">{{ $row->employee?->user?->name ?? '—' }}</div>
                                    <div class="text-xs text-zinc-500">{{ $row->employee?->employee_id }}</div>
                                    @if($row->relatedEmployee)<div class="mt-0.5 text-xs text-rose-600 dark:text-rose-400">with {{ $row->relatedEmployee->user?->name ?? $row->relatedEmployee->employee_id }}</div>@endif
                                </td>
                                <td class="max-w-sm py-3">
                                    <div class="font-semibold text-zinc-900 dark:text-white">{{ $row->signalLabel() }}</div>
                                    @if($row->evidence['note'] ?? null)<div class="text-xs text-zinc-500 dark:text-zinc-400">{{ $row->evidence['note'] }}</div>@endif
                                </td>
                                <td class="py-3">
                                    <div class="flex max-w-md flex-wrap gap-1">
                                        @foreach($row->evidence['punches'] ?? [] as $p)
                                            <span class="inline-flex items-center gap-1 whitespace-nowrap rounded-md bg-zinc-100 px-1.5 py-0.5 text-xs text-zinc-700 dark:bg-white/5 dark:text-zinc-200" title="{{ $p['device'] ? 'Device '.$p['device'] : '' }}">
                                                <span class="font-semibold tabular-nums">{{ $p['time'] }}</span> {{ $p['method'] }}
                                                @if(count(array_filter($names)) > 1 && isset($names[$p['employee_id']]))<span class="text-zinc-500">· {{ \Illuminate\Support\Str::before((string) $names[$p['employee_id']], ' ') }}</span>@endif
                                            </span>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="py-3">
                                    <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $chip[$row->status] ?? $chip['open'] }}">{{ $statusLabel[$row->status] ?? ucfirst($row->status) }}</span>
                                    @if($row->reviewed_at)<div class="mt-0.5 max-w-[14rem] text-xs text-zinc-500" title="{{ $row->review_note }}">{{ $row->reviewer?->name ?? '—' }}: {{ \Illuminate\Support\Str::limit((string) $row->review_note, 60) }}</div>@endif
                                </td>
                                <td class="whitespace-nowrap px-5 py-3 text-right">
                                    <a href="{{ route('attendance.employees', ['employee' => $row->employee_id, 'day' => $row->work_date->toDateString()]) }}" wire:navigate class="mr-1 text-xs font-semibold text-orange-600 hover:underline dark:text-orange-400">View day</a>
                                    @if($row->status === 'open')
                                        <button type="button" wire:click="openAct({{ $row->id }}, 'confirmed')" class="rounded-lg border border-rose-200 px-2.5 py-1 text-xs font-semibold text-rose-700 transition hover:bg-rose-50 dark:border-rose-500/30 dark:text-rose-300" data-confirm="{{ $row->id }}">Confirm proxy</button>
                                        <button type="button" wire:click="openAct({{ $row->id }}, 'dismissed')" class="rounded-lg border border-zinc-200 px-2.5 py-1 text-xs font-semibold text-zinc-600 transition hover:bg-zinc-50 dark:border-white/10 dark:text-zinc-300" data-dismiss="{{ $row->id }}">Dismiss</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if($rows->hasPages())
            <div class="border-t border-orange-100/70 px-5 py-3 dark:border-white/10">{{ $rows->links() }}</div>
        @endif
    </section>

    @if($isProxy)
        <p class="text-xs text-zinc-500 dark:text-zinc-400">
            Checked every hour from the device punches: an ID card used with no face all day, a punch on approved leave or outside employment, two devices within {{ intdiv(\App\Services\Attendance\ProxyAttendanceDetector::TWO_DEVICES_SECONDS, 60) }} minutes, or two employees' ID cards read within {{ \App\Services\Attendance\ProxyAttendanceDetector::CARDS_TOGETHER_SECONDS }} seconds on {{ \App\Services\Attendance\ProxyAttendanceDetector::CARDS_TOGETHER_DAYS }}+ days in {{ \App\Services\Attendance\ProxyAttendanceDetector::CARDS_TOGETHER_LOOKBACK_DAYS }}.
            Confirming or dismissing never changes attendance — correct the day with an exception or a regularisation if needed.
        </p>
    @endif

    {{-- Add IN / OUT exception --}}
    <flux:modal name="punch-exception-add" class="w-full max-w-lg" data-add-modal>
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">Add IN / OUT exception</flux:heading>
                <flux:subheading>For a missed face recognition or ID card punch. It adds one punch to the day; the device punches stay as they are.</flux:subheading>
            </div>

            <flux:select wire:model.live="formEmployeeId" label="Employee" placeholder="Choose an employee…">
                @foreach($employees as $e)
                    <flux:select.option value="{{ $e->id }}">{{ $e->user?->name }} ({{ $e->employee_id ?? 'No ID' }})</flux:select.option>
                @endforeach
            </flux:select>

            <div class="grid grid-cols-2 gap-3">
                <flux:input wire:model.live="formDate" type="date" label="Date" max="{{ now()->toDateString() }}" />
                <flux:input wire:model="formTime" type="time" label="Time" />
            </div>

            <div class="grid grid-cols-2 gap-3">
                <flux:field>
                    <flux:label>Punch</flux:label>
                    <div class="mt-1 grid grid-cols-2 gap-2">
                        @foreach(['in' => 'IN', 'out' => 'OUT'] as $value => $label)
                            <button type="button" wire:click="$set('formDirection', '{{ $value }}')" @class([
                                'rounded-lg border py-2 text-[13px] font-semibold transition',
                                'border-orange-400 bg-orange-50 text-orange-700 dark:bg-orange-500/10 dark:text-orange-300' => $formDirection === $value,
                                'border-zinc-200 text-zinc-600 hover:border-zinc-300 dark:border-white/10 dark:text-zinc-300' => $formDirection !== $value,
                            ])>{{ $label }}</button>
                        @endforeach
                    </div>
                </flux:field>
                <flux:select wire:model="formMethod" label="Missed">
                    @foreach(AttendanceException::METHODS as $value => $label)
                        <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if($formEmployeeId !== '')
                <div class="rounded-lg bg-zinc-50 px-3 py-2 text-[13px] dark:bg-white/5" data-form-punches>
                    <div class="text-xs font-medium text-zinc-500 dark:text-zinc-400">Punches that day</div>
                    @if($formPunches->isEmpty())
                        <div class="text-zinc-500">None</div>
                    @else
                        <div class="mt-1 flex flex-wrap gap-1">
                            @foreach($formPunches as $p)
                                <span class="rounded-md bg-white px-1.5 py-0.5 text-xs ring-1 ring-inset ring-zinc-200 dark:bg-zinc-900 dark:ring-white/10">
                                    <span class="font-semibold tabular-nums">{{ $p->punched_at->toImmutable()->userTime() }}</span>
                                    {{ $p->source === AttendanceException::PUNCH_SOURCE ? 'Exception' : ($p->source === 'regularisation' ? 'Correction' : ($p->methodEnum()?->label() ?? 'Punch')) }}
                                    {{ strtoupper(app(\App\Services\Attendance\PunchTimeline::class)->directionOf($p) ?? '') }}
                                </span>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endif

            <flux:textarea wire:model="formReason" label="Reason" rows="2" placeholder="e.g. Face device did not read; confirmed with the team lead" />
            @error('formEmployeeId')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror
            @error('formDate')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror
            @error('formTime')<p class="text-xs text-rose-600" data-add-error>{{ $message }}</p>@enderror

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                <flux:button wire:click="saveAdd" variant="primary">Add {{ strtoupper($formDirection) }}</flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Undo an exception / confirm or dismiss a proxy flag --}}
    <flux:modal name="punch-exception-act" class="w-full max-w-md">
        @if($acting)
            <div class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ match ($actingOutcome) { 'undo' => 'Undo this exception', 'confirmed' => 'Confirm proxy attendance', default => 'Dismiss this flag' } }}</flux:heading>
                    <flux:subheading>
                        {{ $acting->employee?->user?->name }} · {{ $acting->work_date->toImmutable()->userDate() }}
                        @if($actingOutcome === 'undo') — removes the {{ strtoupper((string) $acting->direction) }} at {{ $acting->punched_at?->toImmutable()->userTime() }} it added.
                        @else — attendance is not changed.
                        @endif
                    </flux:subheading>
                </div>
                <flux:textarea wire:model="actingNote" :label="$actingOutcome === 'undo' ? 'Why undo it' : 'Note'" rows="3" />
                @error('actingNote')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                    <flux:button wire:click="saveAct" :variant="$actingOutcome === 'dismissed' ? 'primary' : 'danger'">{{ match ($actingOutcome) { 'undo' => 'Undo', 'confirmed' => 'Confirm proxy', default => 'Dismiss' } }}</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>
</flux:main>
