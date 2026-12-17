@props([
    'title',
    'subtitle' => null,
    'generatedAt' => null,
    'filtersSummary' => null,
])

@php
    $filterLines = collect(explode(' · ', (string) $filtersSummary))
        ->map(fn (string $line) => trim($line))
        ->filter()
        ->values();

    $printedBy = auth()->user()?->name ?? 'System';
@endphp

<div class="report-print-header hidden print:block">
    <div class="text-center">
        <p class="text-[17px] font-bold leading-tight text-slate-900">Attendance Automation</p>
        <p class="mt-0.5 text-[9px] leading-snug text-slate-700">Automated attendance and device management</p>
    </div>

    <div class="mb-3 mt-4 flex items-start justify-between gap-4">
        <div class="min-w-0 flex-1">
            @if ($subtitle)
                <p class="mt-0.5 text-[9px] leading-snug text-slate-600">{{ $subtitle }}</p>
            @endif
            @if ($generatedAt)
                <p class="mt-0.5 text-[8px] text-slate-500">Generated {{ $generatedAt }}</p>
            @endif
        </div>

        <div class="w-[260px] max-w-[45%] shrink-0 rounded-md border border-slate-300 bg-slate-50 px-2 py-1.5">
            <p class="text-[7px] font-bold uppercase tracking-wider text-slate-500">Applied Filters</p>
            @if ($filterLines->isNotEmpty())
                @foreach ($filterLines as $line)
                    <p class="mt-0.5 text-[8px] leading-snug text-slate-900">{{ $line }}</p>
                @endforeach
            @else
                <p class="mt-0.5 text-[8px] text-slate-400">No filters applied</p>
            @endif
        </div>
    </div>

    <div class="report-print-footer hidden print:flex">
        <span>Attendance Automation — {{ $title }}</span>
        <span>Printed by {{ $printedBy }} on {{ now()->format('d-m-Y H:i') }}</span>
    </div>
</div>
