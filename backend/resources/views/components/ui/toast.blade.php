@php
    $initial = [];
    if (session('status')) {
        $initial[] = ['type' => 'success', 'message' => session('status')];
    }
    if (session('error')) {
        $initial[] = ['type' => 'danger', 'message' => session('error')];
    }
    if ($errors->any()) {
        $initial[] = ['type' => 'danger', 'message' => $errors->first()];
    }
    $initial = collect($initial)->values()->map(fn ($toast, $index) => $toast + ['id' => $index])->all();
@endphp

<div
    class="ui-toast-stack"
    x-data="{
        toasts: {{ Js::from($initial) }},
        seq: 100,
        add(payload) {
            const list = Array.isArray(payload) ? payload : [payload];
            list.forEach((item) => {
                const id = ++this.seq;
                const toast = {
                    id,
                    type: item.type || item.variant || 'info',
                    message: item.message || item.title || 'Done.',
                };
                this.toasts.push(toast);
                setTimeout(() => this.remove(id), item.duration || 5200);
            });
        },
        remove(id) { this.toasts = this.toasts.filter((toast) => toast.id !== id); }
    }"
    @toast.window="add($event.detail)"
    x-init="toasts.forEach((toast) => setTimeout(() => remove(toast.id), 5200))"
    aria-live="polite"
>
    <template x-for="toast in toasts" :key="toast.id">
        <div class="ui-toast" :class="'ui-toast-' + toast.type" x-transition>
            <span class="ui-dot" :class="{ 'ui-dot-live': toast.type === 'success' }"></span>
            <p class="flex-1 text-xs font-medium leading-relaxed text-[color:var(--ink-2)]" x-text="toast.message"></p>
            <button type="button" class="ui-icon-btn !h-6 !w-6" @click="remove(toast.id)" aria-label="Dismiss notification">
                <x-ui.icon name="x" class="h-3.5 w-3.5" />
            </button>
        </div>
    </template>
</div>
