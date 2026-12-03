{{--
    The email a leave application will send (LeaveEmailPreview): to whom, the
    subject and the email itself. Needs $preview. The frame runs no scripts
    and follows no links; it only grows to the email's own height.
--}}
<section class="mt-4 overflow-hidden rounded-xl border border-zinc-200 dark:border-white/10" x-data="{ open: true }" data-email-preview>
    <div class="flex items-center justify-between gap-3 border-b border-zinc-100 px-4 py-2.5 dark:border-zinc-800">
        <h3 class="flex items-center gap-2 text-sm font-semibold text-zinc-900 dark:text-white"><flux:icon.envelope class="size-4 text-orange-500" /> Email preview</h3>
        <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open" class="text-xs font-semibold text-orange-600 hover:underline dark:text-orange-400" x-text="open ? 'Hide' : 'Show'">Hide</button>
    </div>
    <dl class="space-y-1 px-4 py-3 text-sm">
        <div class="flex gap-4"><dt class="w-16 shrink-0 text-zinc-500">To</dt><dd class="min-w-0 flex-1 text-zinc-900 dark:text-white" data-email-to>{{ $preview['to'] === [] ? 'Nobody' : implode(', ', $preview['to']) }}</dd></div>
        <div class="flex gap-4"><dt class="w-16 shrink-0 text-zinc-500">Subject</dt><dd class="min-w-0 flex-1 break-words font-medium text-zinc-900 dark:text-white" data-email-subject>{{ $preview['subject'] }}</dd></div>
    </dl>
    @if($preview['note'])
        <p class="mx-4 mb-3 flex gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-200" data-email-note><flux:icon.information-circle class="size-4 shrink-0" /> {{ $preview['note'] }} This is how the email would read.</p>
    @endif
    <div x-show="open" class="border-t border-zinc-100 bg-zinc-50 dark:border-zinc-800">
        <iframe title="Email preview" sandbox="allow-same-origin" tabindex="-1" class="pointer-events-none block h-[640px] w-full bg-white"
            x-on:load="$el.style.height = $el.contentDocument.documentElement.scrollHeight + 'px'" srcdoc="{{ $preview['html'] }}"></iframe>
    </div>
</section>
