{{--
    Report an ID card OUT punched with a colleague (AttendanceTracker::saveCardReport).
    The IN is always the employee's own face; only an ID card OUT can be
    punched with someone else's card. HR approves or rejects on Punch
    Exceptions — nothing changes until then.
--}}
@php
    $reportStatus = [
        'requested' => ['Waiting for HR', 'bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-300'],
        'approved' => ['Approved', 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300'],
        'rejected' => ['Rejected', 'bg-rose-50 text-rose-700 dark:bg-rose-500/10 dark:text-rose-300'],
        'reverted' => ['Undone by HR', 'bg-zinc-100 text-zinc-600 dark:bg-white/5 dark:text-slate-300'],
    ];
    $mine = $cardCase === 'colleague_used_my_card';
@endphp

<flux:modal name="card-report" class="w-full max-w-lg">
    <div class="space-y-4" data-card-report>
        <div>
            <flux:heading size="lg">Report an ID card OUT</flux:heading>
            <flux:subheading>Your IN is your own face. Use this when an ID card OUT was punched with a colleague. Nothing changes until HR approves it.</flux:subheading>
        </div>

        <div class="grid gap-2" role="radiogroup" aria-label="What happened">
            @foreach(\App\Models\AttendanceException::CARD_CASES as $value => $label)
                <button type="button" wire:click="$set('cardCase', '{{ $value }}')" role="radio" aria-checked="{{ $cardCase === $value ? 'true' : 'false' }}" data-card-case="{{ $value }}" @class([
                    'flex items-start gap-3 rounded-xl border px-3 py-2.5 text-left text-sm transition',
                    'border-orange-400 bg-orange-50 dark:border-orange-400/60 dark:bg-orange-500/10' => $cardCase === $value,
                    'border-zinc-200 hover:border-zinc-300 dark:border-white/10' => $cardCase !== $value,
                ])>
                    <span @class(['mt-0.5 size-4 shrink-0 rounded-full border-2', 'border-orange-500 bg-orange-500 ring-2 ring-inset ring-white dark:ring-zinc-900' => $cardCase === $value, 'border-zinc-300 dark:border-zinc-600' => $cardCase !== $value])></span>
                    <span>
                        <span class="block font-semibold text-zinc-900 dark:text-white">{{ $label }}</span>
                        <span class="block text-xs text-zinc-500 dark:text-slate-400">
                            {{ $value === 'colleague_used_my_card' ? 'The ID card OUT on your record was not you — someone else tapped your card.' : 'You forgot your card and tapped a colleague\'s, so your OUT went onto their record.' }}
                        </span>
                    </span>
                </button>
            @endforeach
        </div>

        <div class="grid grid-cols-2 gap-3">
            <flux:input wire:model.live="cardDate" type="date" label="Date" max="{{ now()->toDateString() }}" min="{{ now()->subDays(\App\Models\AttendanceException::REPORT_WINDOW_DAYS)->toDateString() }}" />
            <flux:select wire:model="cardColleagueId" label="Colleague" placeholder="Choose…">
                @foreach($this->cardColleagues as $c)
                    <flux:select.option value="{{ $c->id }}">{{ $c->user?->name }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        @if($mine)
            <flux:field>
                <flux:label>Which ID card OUT was not yours?</flux:label>
                @if($this->cardPunches->isEmpty())
                    <p class="text-sm text-zinc-500 dark:text-slate-400" data-no-card-punches>No ID card punch on your record that day.</p>
                @else
                    <div class="mt-1 flex flex-wrap gap-2">
                        @foreach($this->cardPunches as $p)
                            <button type="button" wire:click="$set('cardPunchId', '{{ $p->id }}')" data-card-punch="{{ $p->id }}" @class([
                                'rounded-lg border px-3 py-1.5 text-sm font-semibold tabular-nums transition',
                                'border-orange-400 bg-orange-50 text-orange-700 dark:bg-orange-500/10 dark:text-orange-300' => (string) $cardPunchId === (string) $p->id,
                                'border-zinc-200 text-zinc-700 hover:border-zinc-300 dark:border-white/10 dark:text-slate-200' => (string) $cardPunchId !== (string) $p->id,
                            ])>{{ $p->punched_at->toImmutable()->userTime() }}</button>
                        @endforeach
                    </div>
                @endif
                <flux:error name="cardPunchId" />
            </flux:field>
            <flux:input wire:model="cardActualOut" type="time" label="When did you actually leave? (optional)" description="HR adds this as your OUT if they approve." />
        @else
            <flux:input wire:model="cardTime" type="time" label="When did you punch OUT with their card?" />
        @endif

        <flux:textarea wire:model="cardNote" label="What happened" rows="2" placeholder="e.g. I forgot my card at home and used Ravi's card at the gate" />
        @error('cardNote')<p class="text-xs text-rose-600" data-card-error>{{ $message }}</p>@enderror
        @error('cardColleagueId')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror
        @error('cardTime')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror

        <div class="flex justify-end gap-2">
            <flux:modal.close><flux:button variant="ghost">Close</flux:button></flux:modal.close>
            <flux:button wire:click="saveCardReport" variant="primary">Send to HR</flux:button>
        </div>

        @if($this->myCardReports->isNotEmpty())
            <div class="space-y-2 border-t border-zinc-100 pt-3 dark:border-white/10" data-my-card-reports>
                <div class="text-xs font-medium text-zinc-500 dark:text-slate-400">Your reports</div>
                @foreach($this->myCardReports as $r)
                    @php [$statusText, $statusChip] = $reportStatus[$r->status] ?? [ucfirst($r->status), $reportStatus['reverted'][1]]; @endphp
                    <div class="flex flex-wrap items-start justify-between gap-2 text-sm">
                        <div class="min-w-0">
                            <div class="font-medium text-zinc-900 dark:text-white">@userDate($r->work_date) · <span class="tabular-nums">{{ $r->punched_at?->toImmutable()->userTime() }}</span></div>
                            <div class="text-xs text-zinc-500 dark:text-slate-400">{{ $r->cardCaseLabel() }} · {{ $r->relatedEmployee?->user?->name ?? '—' }}</div>
                            @if($r->review_note && $r->status !== 'requested')<div class="text-xs text-zinc-500 dark:text-slate-400">HR: {{ $r->review_note }}</div>@endif
                        </div>
                        <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $statusChip }}">{{ $statusText }}</span>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</flux:modal>
