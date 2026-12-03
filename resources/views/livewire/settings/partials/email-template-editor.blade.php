{{--
    The email template editor: subject and text on the left with the details
    it can use, the email itself on the right, updated while typing. Opened by
    openEdit() (an event or stage) and openEditRole() (one role's text).
--}}
<flux:modal wire:model.self="showEditModal" class="w-full max-w-6xl">
    @if($showEditModal)
    <div class="space-y-4" data-template-editor
         x-data="{
            field: 'custom_body',
            insert(token) {
                const el = this.$refs[this.field]?.querySelector('input, textarea') ?? this.$refs[this.field];
                const at = el.selectionStart ?? el.value.length, end = el.selectionEnd ?? at;
                el.value = el.value.slice(0, at) + token + el.value.slice(end);
                el.dispatchEvent(new Event('input', { bubbles: true }));
                el.focus();
                el.setSelectionRange(at + token.length, at + token.length);
            },
         }">
        <div class="pr-8">
            <flux:heading size="lg">{{ $editingLabel }}</flux:heading>
            <flux:subheading>Change the email's wording. The preview uses made-up details, never a real employee's.</flux:subheading>
        </div>

        <div class="grid gap-5 lg:grid-cols-2">
            <div class="min-w-0 space-y-4">
                <div x-ref="custom_subject" x-on:focusin="field = 'custom_subject'">
                    <flux:input wire:model.live.debounce.500ms="custom_subject" label="Subject" maxlength="255" />
                </div>
                <div x-ref="custom_body" x-on:focusin="field = 'custom_body'">
                    <flux:textarea wire:model.live.debounce.500ms="custom_body" label="Message" rows="14" maxlength="{{ \App\Services\Notifications\EmailTemplates::MAX_BODY }}" />
                </div>
                <ul class="list-disc space-y-0.5 pl-4 text-xs text-zinc-500 dark:text-slate-400">
                    <li>Each line is its own paragraph. A line like <b>Dates: @{{leave_dates}}</b> becomes a row in the details table.</li>
                    <li>A row with nothing to show, such as remarks before a decision, is left out.</li>
                    <li>The greeting and the button are added for you.</li>
                </ul>

                <div class="rounded-xl border border-zinc-200 bg-zinc-50/60 p-3 dark:border-white/10 dark:bg-zinc-800/30">
                    <div class="mb-2 text-xs font-semibold text-zinc-600 dark:text-zinc-300">Click to add a detail where your cursor is</div>
                    <div class="flex max-h-40 flex-wrap gap-1.5 overflow-y-auto" data-template-variables>
                        @foreach($editVariables as $name => $description)
                            {{-- The braces apart: written together, Blade compiles them as an echo. --}}
                            @php($token = '{'.'{'.$name.'}'.'}')
                            <button type="button" x-on:mousedown.prevent x-on:click="insert(@js($token))" title="{{ $description }}"
                                class="rounded-md border border-zinc-200 bg-white px-2 py-0.5 text-xs font-medium text-orange-700 transition hover:border-orange-300 hover:bg-orange-50 dark:border-white/10 dark:bg-zinc-900 dark:text-orange-300">{{ \Illuminate\Support\Str::of($name)->replace(['_url', '_'], [' link', ' '])->ucfirst() }}</button>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="min-w-0">
                <div class="mb-1.5 flex items-center justify-between gap-2">
                    <span class="text-sm font-medium text-zinc-800 dark:text-white">Preview</span>
                    <span class="flex items-center gap-3">
                        <span wire:loading wire:target="custom_subject, custom_body, resetTemplate" class="text-xs text-zinc-400">Updating…</span>
                        <button type="button" wire:click="previewEdit" class="text-xs font-semibold text-orange-600 hover:underline dark:text-orange-400">Larger</button>
                    </span>
                </div>
                @if($templatePreview)
                    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-white/10" data-template-preview>
                        <div class="border-b border-zinc-100 px-4 py-2.5 text-sm text-zinc-900"><span class="text-zinc-500">Subject</span> <b class="ml-1 break-words" data-preview-subject>{{ $templatePreview['subject'] }}</b></div>
                        <iframe title="Email preview" sandbox="" tabindex="-1" class="block h-[560px] w-full bg-white" srcdoc="{{ $templatePreview['html'] }}"></iframe>
                    </div>
                @endif
            </div>
        </div>

        <div class="flex flex-wrap items-end justify-between gap-3 border-t border-zinc-100 pt-4 dark:border-white/5">
            <div class="flex flex-wrap items-end gap-2">
                <div class="w-60"><flux:input wire:model="testEmail" type="email" size="sm" placeholder="you@example.com" aria-label="Send a test to" /></div>
                <flux:button wire:click="sendTestFromEdit" size="sm" variant="ghost" icon="paper-airplane">Send test</flux:button>
                <flux:error name="testEmail" />
            </div>
            <div class="flex flex-wrap justify-end gap-2">
                <flux:button wire:click="resetTemplate" variant="ghost" icon="arrow-uturn-left">Use standard text</flux:button>
                <flux:button wire:click="$set('showEditModal', false)" variant="ghost">Cancel</flux:button>
                <flux:button wire:click="saveEdit" variant="primary">Save</flux:button>
            </div>
        </div>
    </div>
    @endif
</flux:modal>

{{-- The same email on its own, larger. --}}
<flux:modal wire:model.self="showPreviewModal" class="w-full max-w-3xl">
    <div class="space-y-3">
        <flux:heading size="lg">{{ $previewSubject }}</flux:heading>
        <iframe title="Email preview" sandbox="" class="block h-[70vh] w-full rounded-xl border border-zinc-200 bg-white dark:border-white/10" srcdoc="{{ $previewHtml }}"></iframe>
    </div>
</flux:modal>

