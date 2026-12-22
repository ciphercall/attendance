@php
    $conditionFields = $def['condition_fields'] ?? [];
    $placeholders = $def['placeholders'] ?? [];
    $recipientKinds = $def['recipient_kinds'] ?? ['approver'];
    $reminderAllowed = (bool) ($def['reminder_allowed'] ?? false);
    $formId = $form['id'] ?? null;
    $companyId = $form['company_id'] ?? config('pcns.company_ref');
    $companyName = config('app.name');
    $priorities = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'critical' => 'Critical'];
@endphp

<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Notifications"
        title="Notification rules"
        description="Who gets told about offline devices and absent employees, and how."
        :back="route('pcns.notifications')"
        back-label="Back to inbox"
    >
        <x-slot:actions>
            @if ($paused)
                <x-ui.badge variant="danger" dot>Dispatch paused</x-ui.badge>
            @endif
            <x-ui.badge variant="neutral" class="ui-mono">{{ $form['event_key'] ?? 'no event' }}</x-ui.badge>
        </x-slot:actions>
    </x-ui.page-header>

    @if ($error !== '')
        <div class="pcns-notice pcns-notice-danger" role="alert">{{ $error }}</div>
    @endif
    @if ($message !== '')
        <div class="pcns-notice pcns-notice-success" role="status">{{ $message }}</div>
    @endif

    <div class="pcns-rules-grid">
        <aside class="pcns-rules-aside">
            <button type="button" class="ui-btn-primary ui-btn-sm w-full" wire:click="newRule">
                <x-ui.icon name="plus" class="h-3.5 w-3.5" />
                New rule
            </button>

            @forelse ($ruleRows as $row)
                <button
                    type="button"
                    class="pcns-rule-card {{ (int) $row['id'] === (int) $formId ? 'pcns-rule-card-active' : '' }}"
                    wire:key="pcns-rule-{{ $row['id'] }}"
                    wire:click="selectRule({{ (int) $row['id'] }})"
                >
                    <span class="pcns-rule-card-title">{{ $row['messages']['en']['title'] ?? $row['event_key'] }}</span>
                    <span class="pcns-rule-card-meta">
                        #{{ $row['id'] }} · v{{ $row['version'] }} ·
                        <span class="{{ $row['enabled'] ? 'pcns-on' : 'pcns-off' }}">{{ $row['enabled'] ? 'Enabled' : 'Disabled' }}</span>
                    </span>
                    <span class="pcns-rule-card-meta ui-mono">{{ $row['event_key'] }}</span>
                </button>
            @empty
                <p class="ui-hint">No rules yet. The migration seeds one rule per event, disabled.</p>
            @endforelse

            <div class="ui-card pcns-aside-card">
                <p class="pcns-aside-title">Outbox</p>
                @if ($outbox === [])
                    <p class="ui-hint">Nothing has been queued yet.</p>
                @else
                    @foreach ($outbox as $row)
                        <p class="pcns-outbox-row">
                            <span class="ui-mono">{{ $row['status'] }}</span>
                            <span>{{ $row['total'] }}</span>
                        </p>
                    @endforeach
                @endif
            </div>

            <div class="ui-card pcns-aside-card">
                <p class="pcns-aside-title">Recent changes</p>
                @forelse ($audit as $entry)
                    <p class="pcns-audit-row">
                        <span class="ui-mono">#{{ $entry['rule_id'] }} · v{{ $entry['version'] }}</span>
                        <span class="ui-muted">{{ $this->displayTime($entry['changed_at'] ?? null) }} · user {{ $entry['changed_by'] }}</span>
                    </p>
                @empty
                    <p class="ui-hint">No rule has been edited yet.</p>
                @endforelse
            </div>
        </aside>

        <form class="ui-card pcns-rule-form" wire:submit="save">
            <h2 class="pcns-rule-form-title">
                {{ $def['label'] ?? ($form['event_key'] ?? 'Select an event') }}
                @if ($formId)
                    <span class="ui-muted text-xs font-normal">#{{ $formId }} · v{{ $form['version'] ?? 1 }}</span>
                @else
                    <span class="ui-muted text-xs font-normal">new rule</span>
                @endif
            </h2>

            <div class="pcns-form-grid">
                <label class="block">
                    <span class="ui-label">Event</span>
                    <select class="ui-select" wire:model.live="form.event_key">
                        @foreach ($events as $event)
                            <option value="{{ $event['event_key'] }}">
                                {{ $event['label'] }} · {{ $event['event_key'] }}
                            </option>
                        @endforeach
                    </select>
                    <span class="ui-hint">
                        {{ $def['record_type'] ?? '' }} → {{ $def['route_key'] ?? '' }}
                    </span>
                </label>

                <label class="block">
                    <span class="ui-label">Priority</span>
                    <select class="ui-select" wire:model="form.priority">
                        @foreach ($priorities as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <span class="ui-hint">Critical rules can only be changed by a super admin.</span>
                </label>

                <label class="block">
                    <span class="ui-label">Company</span>
                    {{-- Single-company app: locked to this instance's company reference. --}}
                    <select class="ui-select" disabled aria-readonly="true">
                        <option>{{ $companyName }} · {{ $companyId }}</option>
                    </select>
                    <span class="ui-hint">This installation serves one company.</span>
                </label>

                <label class="block">
                    <span class="ui-label">Sector</span>
                    <select class="ui-select" wire:model="form.sector_id">
                        <option value="">All sectors</option>
                        @foreach ($sectors as $sector)
                            <option value="{{ $sector['id'] }}">
                                {{ $sector['name'] }}@if (! empty($sector['sector_code'])) ({{ $sector['sector_code'] }})@endif
                            </option>
                        @endforeach
                    </select>
                    <span class="ui-hint">Limits recipients to users who manage that sector.</span>
                </label>
            </div>

            @if ($conditionFields !== [])
                <fieldset class="pcns-fieldset">
                    <legend class="pcns-legend">Conditions</legend>
                    <div class="pcns-form-grid">
                        @foreach ($conditionFields as $key => $meta)
                            <label class="block" wire:key="pcns-condition-{{ $key }}">
                                <span class="ui-label">{{ $meta['label'] ?? $key }}</span>
                                <input
                                    type="number"
                                    min="0"
                                    step="any"
                                    class="ui-input"
                                    wire:model="form.conditions.{{ $key }}"
                                >
                            </label>
                        @endforeach
                    </div>
                    <span class="ui-hint">A record below the threshold is skipped (0 = no threshold).</span>
                </fieldset>
            @endif

            <fieldset class="pcns-fieldset">
                <legend class="pcns-legend">Recipients</legend>
                @foreach ($form['recipients'] ?? [] as $index => $recipient)
                    <div class="pcns-recipient-row" wire:key="pcns-recipient-{{ $index }}">
                        <label class="block">
                            <span class="ui-label">Kind</span>
                            <select class="ui-select" wire:model.live="form.recipients.{{ $index }}.kind">
                                @foreach ($recipientKinds as $kind)
                                    <option value="{{ $kind }}">{{ $kind }}</option>
                                @endforeach
                            </select>
                        </label>

                        @if (($recipient['kind'] ?? '') === 'role')
                            <label class="block">
                                <span class="ui-label">Role</span>
                                <select class="ui-select" wire:model="form.recipients.{{ $index }}.ref">
                                    <option value="">Select role</option>
                                    @foreach ($roles as $role)
                                        <option value="{{ $role['id'] }}">{{ $role['name'] }} · {{ $role['id'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @elseif (($recipient['kind'] ?? '') === 'user')
                            <label class="block">
                                <span class="ui-label">User</span>
                                <select class="ui-select" wire:model="form.recipients.{{ $index }}.ref">
                                    <option value="">Select user</option>
                                    @foreach ($users as $user)
                                        <option value="{{ $user['id'] }}">{{ $user['name'] }} · {{ $user['id'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @elseif (($recipient['kind'] ?? '') === 'approver')
                            <p class="ui-hint pcns-recipient-hint">
                                Super admins, admins and every user holding
                                <code class="ui-code">{{ $def['permission'] ?? '' }}</code>.
                            </p>
                        @else
                            <p class="ui-hint pcns-recipient-hint">Resolved from the record itself.</p>
                        @endif

                        @if (count($form['recipients'] ?? []) > 1)
                            <button type="button" class="ui-btn-secondary ui-btn-sm" wire:click="removeRecipient({{ $index }})">
                                Remove
                            </button>
                        @endif
                    </div>
                @endforeach

                <button type="button" class="ui-btn-secondary ui-btn-sm" wire:click="addRecipient">
                    <x-ui.icon name="plus" class="h-3.5 w-3.5" />
                    Add recipient
                </button>
            </fieldset>

            <fieldset class="pcns-fieldset">
                <legend class="pcns-legend">Schedule</legend>
                <div class="pcns-form-grid">
                    <label class="block">
                        <span class="ui-label">Reminder minutes</span>
                        <input type="number" min="0" class="ui-input" wire:model="form.reminder_minutes"
                            @disabled(! $reminderAllowed)>
                        <span class="ui-hint">{{ $reminderAllowed ? 'Re-notify while the condition is still open.' : 'Not supported for this event.' }}</span>
                    </label>
                    <label class="block">
                        <span class="ui-label">Escalate minutes</span>
                        <input type="number" min="0" class="ui-input" wire:model="form.escalate_minutes"
                            @disabled(! $reminderAllowed)>
                        <span class="ui-hint">Needs a reminder and an escalation event (none configured).</span>
                    </label>
                    <label class="block">
                        <span class="ui-label">Cooldown minutes</span>
                        <input type="number" min="0" class="ui-input" wire:model="form.cooldown">
                        <span class="ui-hint">Minimum gap between reminders.</span>
                    </label>
                </div>
            </fieldset>

            <fieldset class="pcns-fieldset">
                <legend class="pcns-legend">
                    Messages
                    @if ($placeholders !== [])
                        <small class="pcns-placeholders">allowed: {{ implode(' ', $placeholders) }}</small>
                    @endif
                </legend>
                <div class="pcns-message-grid">
                    @foreach (['en', 'bn'] as $locale)
                        <div class="pcns-message-col" wire:key="pcns-message-{{ $locale }}">
                            <label class="block">
                                <span class="ui-label">Title ({{ strtoupper($locale) }})</span>
                                <input class="ui-input" wire:model="form.messages.{{ $locale }}.title">
                            </label>
                            <label class="block">
                                <span class="ui-label">Body ({{ strtoupper($locale) }})</span>
                                <textarea rows="3" class="ui-textarea" wire:model="form.messages.{{ $locale }}.body"></textarea>
                            </label>
                        </div>
                    @endforeach
                </div>
                <span class="ui-hint">Plain text plus the allowlisted placeholders only — no HTML or other braces.</span>
            </fieldset>

            <div class="pcns-form-actions">
                <label class="flex items-center gap-2 text-[13px] text-[color:var(--ink-2)]">
                    <input type="checkbox" class="ui-checkbox" wire:model="form.enabled">
                    Enabled
                </label>
                <button type="submit" class="ui-btn-primary ui-btn-sm" wire:loading.attr="disabled">
                    <x-ui.icon name="check" class="h-3.5 w-3.5" />
                    Save rule
                </button>
                @if ($dirty)
                    <span class="text-xs text-[color:var(--warning-ink)]">Unsaved changes</span>
                @endif
            </div>

            @if ($formId)
                <div class="pcns-preview">
                    <label class="block">
                        <span class="ui-label">Preview record ID</span>
                        <input class="ui-input pcns-preview-input" inputmode="numeric" wire:model="previewRecordId" placeholder="e.g. 12">
                    </label>
                    <button type="button" class="ui-btn-secondary ui-btn-sm" wire:click="previewRule" wire:loading.attr="disabled">
                        <x-ui.icon name="eye" class="h-3.5 w-3.5" />
                        Preview
                    </button>

                    @if ($preview)
                        <div class="pcns-preview-result">
                            <p class="font-semibold">
                                Matches: {{ ($preview['matches'] ?? false) ? 'yes' : 'no' }} ·
                                Priority: {{ $preview['message']['priority'] ?? '—' }}
                            </p>
                            <p>EN: {{ $preview['message']['title']['en'] ?? '' }} — {{ $preview['message']['body']['en'] ?? '' }}</p>
                            <p>BN: {{ $preview['message']['title']['bn'] ?? '' }} — {{ $preview['message']['body']['bn'] ?? '' }}</p>
                            <p class="mt-1">
                                Recipients:
                                @php
                                    $names = collect($preview['recipients'] ?? [])->map(fn ($u) => ($u['name'] ?? '').' ('.($u['id'] ?? '').')')->all();
                                @endphp
                                {{ $names !== [] ? implode(', ', $names) : 'none' }}
                            </p>
                        </div>
                    @endif
                </div>
            @endif
        </form>
    </div>
</div>
