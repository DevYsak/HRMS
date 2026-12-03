{{--
    Notifications & Email → Email templates: every email written from a
    template, who is emailed now and whether its text was changed. Leave first.
--}}
@php
    $emailedTo = function ($s) use ($catalog, $settings) {
        $on = fn ($row) => $row->mail_enabled && $row->is_automatic;
        if (! $on($s)) {
            return null;
        }
        // A stage goes to the people its event allows.
        $event = str_contains($s->key, '@') ? $settings->flatten(1)->firstWhere('key', \App\Services\Notifications\NotificationCatalog::parentKey($s->key)) : $s;
        $roles = $catalog->rolesFor($s->key);

        return ! $event || $event->roleSettings->isEmpty()
            ? 'The person concerned'
            : ($event->roleSettings->filter(fn ($r) => $on($r) && \App\Services\Notifications\NotificationCatalog::reachesRole($s->key, $r->role))->map(fn ($r) => $roles[$r->role] ?? \Illuminate\Support\Str::headline($r->role))->implode(', ') ?: null);
    };
    $groups = $settings
        ->map(fn ($rows) => $rows->filter(fn ($s) => \App\Services\Notifications\EmailTemplates::editable($s->key)))
        ->filter(fn ($rows) => $rows->isNotEmpty())
        ->sortBy(fn ($rows, $group) => ($group === 'Leave' ? '0' : '1').$group);
@endphp

<div class="flex flex-wrap items-end justify-between gap-3">
    <p class="max-w-3xl text-sm text-zinc-500 dark:text-slate-400">
        The wording of every email the system sends. Change the subject, the text and which details are shown, see the email as you type, and send yourself a test.
        A template you have not changed uses the standard text.
    </p>
    <div class="w-full max-w-xs"><flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" placeholder="Search templates…" size="sm" /></div>
</div>

<div class="space-y-5" data-email-templates>
    @forelse($groups as $group => $rows)
        <section class="ui-surface overflow-hidden" wire:key="templates-{{ \Illuminate\Support\Str::slug($group) }}">
            <h3 class="border-b border-zinc-100 bg-zinc-50/70 px-5 py-3 text-xs font-bold uppercase tracking-widest text-zinc-500 dark:border-white/5 dark:bg-zinc-800/40">{{ $group }}</h3>
            <div class="overflow-x-auto"><table class="w-full min-w-[680px] table-fixed text-left text-sm">
                <thead><tr class="text-[11px] font-semibold uppercase tracking-wide text-zinc-400">
                    <th class="w-2/5 px-5 py-2">Email</th><th class="w-1/4 px-3 py-2">Emailed to</th><th class="w-32 px-3 py-2">Text</th><th class="px-5 py-2"><span class="sr-only">Actions</span></th>
                </tr></thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-white/5">
                    @foreach($rows as $s)
                        @php
                            $stage = str_contains($s->key, '@');
                            $to = $emailedTo($s);
                            $changedRoles = $s->roleSettings->filter(fn ($r) => $r->custom_subject || $r->custom_body);
                        @endphp
                        <tr wire:key="template-{{ $s->id }}" data-template="{{ $s->key }}" class="align-top">
                            <td @class(['py-3 pr-3', 'pl-5' => ! $stage, 'pl-10' => $stage])>
                                <div class="font-semibold text-zinc-900 dark:text-white">{{ $s->label }}</div>
                                @if(! $stage && $settings->flatten(1)->contains(fn ($x) => str_starts_with($x->key, $s->key.'@')))
                                    <div class="text-xs text-zinc-500 dark:text-slate-400">Used where a stage below has no text of its own</div>
                                @endif
                            </td>
                            <td class="px-3 py-3 text-zinc-600 dark:text-zinc-300">@if($to){{ $to }}@else<span class="text-zinc-400">Nobody — email is off</span>@endif</td>
                            <td class="px-3 py-3">
                                @if($s->custom_subject || $s->custom_body)
                                    <span class="rounded-full bg-orange-50 px-2.5 py-0.5 text-xs font-semibold text-orange-700 dark:bg-orange-500/10 dark:text-orange-300">Changed</span>
                                @else
                                    <span class="text-xs text-zinc-400">Standard</span>
                                @endif
                                @if($changedRoles->isNotEmpty())
                                    <div class="mt-1 text-xs text-zinc-500">Own text for {{ $changedRoles->map(fn ($r) => $catalog->rolesFor($s->key)[$r->role] ?? $r->role)->implode(', ') }}</div>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-right">
                                <div class="flex flex-wrap items-center justify-end gap-1">
                                    @if(! $stage && $s->roleSettings->count() > 1 && ! \App\Services\Notifications\EmailTemplates::isLeave($s->key))
                                        <flux:dropdown position="bottom" align="end">
                                            <flux:button size="xs" variant="ghost" icon-trailing="chevron-down">Per person</flux:button>
                                            <flux:menu>
                                                @foreach($s->roleSettings as $rs)
                                                    <flux:menu.item wire:click="openEditRole({{ $rs->id }})">Text for {{ $catalog->rolesFor($s->key)[$rs->role] ?? $rs->role }}</flux:menu.item>
                                                @endforeach
                                            </flux:menu>
                                        </flux:dropdown>
                                    @endif
                                    <flux:button wire:click="openEdit({{ $s->id }})" size="xs" icon="pencil-square" data-edit-template="{{ $s->id }}">Edit</flux:button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table></div>
        </section>
    @empty
        <div class="rounded-2xl border border-dashed border-zinc-300 p-10 text-center text-sm text-zinc-400 dark:border-zinc-700">No email templates match.</div>
    @endforelse
</div>
