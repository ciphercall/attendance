@props(['value' => '', 'label' => 'Copy'])

<span
    class="inline-flex"
    x-data="{
        copied: false,
        copy() {
            const text = @js((string) $value);
            const done = () => { this.copied = true; setTimeout(() => this.copied = false, 1600); };
            if (navigator.clipboard?.writeText) {
                navigator.clipboard.writeText(text).then(done).catch(done);
            } else {
                done();
            }
        }
    }"
>
    <button type="button" class="ui-icon-btn" @click="copy()" :aria-label="copied ? 'Copied' : @js($label)" :title="copied ? 'Copied' : @js($label)">
        <x-ui.icon name="copy" class="h-3.5 w-3.5" x-show="!copied" />
        <x-ui.icon name="check" class="h-3.5 w-3.5 text-[color:var(--success)]" x-show="copied" x-cloak />
    </button>
</span>
