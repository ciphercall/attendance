@php
    $signatureLabels = ['Prepared By', 'Reviewed By', 'Approved By'];
@endphp

<div class="report-print-signatures mt-10 hidden gap-6 print:flex">
    @foreach ($signatureLabels as $label)
        <div class="flex-1 text-center">
            <div class="mt-10 w-full border-t border-slate-500"></div>
            <p class="mt-1 text-[10px] text-slate-600">{{ $label }}</p>
        </div>
    @endforeach
</div>
