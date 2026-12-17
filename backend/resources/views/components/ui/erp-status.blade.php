@props(['status' => null, 'subject' => 'ERP', 'message' => null])

@php
    $normalized = strtolower((string) $status);
    $map = [
        'disabled' => ['warning', 'ERP integration is disabled for this environment.'],
        'missing_session_token' => ['warning', 'No ERP session token is configured.',
        ],
        'fetch_failed' => ['danger', 'The ERP API could not be reached.'],
        'unauthorized' => ['danger', 'The ERP API rejected the configured token.'],
        'error' => ['danger', 'The ERP API returned an unexpected error.'],
    ];
    $entry = $map[$normalized] ?? null;
@endphp

@if ($entry)
    <div {{ $attributes->class(['flex items-start gap-2 rounded-xl border px-3 py-2 text-xs', $entry[0] === 'danger' ? 'ui-badge-danger' : 'ui-badge-warning']) }}>
        <x-ui.icon :name="$entry[0] === 'danger' ? 'alert-circle' : 'alert-triangle'" class="mt-0.5 h-4 w-4 shrink-0" />
        <span><strong>{{ $subject }}:</strong> {{ $message ?: $entry[1] }}</span>
    </div>
@endif
