<?php /* Toast-Benachrichtigungen (innerhalb einer Alpine-Komponente mit "toasts"-Array einbinden) */ ?>
<div class="pointer-events-none fixed inset-x-0 bottom-4 z-50 flex flex-col items-center gap-2 px-4" aria-live="polite">
    <template x-for="toast in toasts" :key="toast.id">
        <div x-transition.opacity class="pointer-events-auto max-w-md rounded-lg px-4 py-3 text-sm shadow-lg"
             :class="toast.type === 'error' ? 'bg-red-600 text-white' : 'bg-slate-900 text-white'">
            <span x-text="toast.message"></span>
        </div>
    </template>
</div>
