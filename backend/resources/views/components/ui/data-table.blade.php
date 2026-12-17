@props([
    'columns' => 1,
    'isEmpty' => false,
    'loading' => false,
    'emptyTitle' => 'No records found',
    'emptyDescription' => 'Try adjusting your filters or search.',
    'emptyIcon' => 'inbox',
])

<div {{ $attributes->class('ui-card overflow-hidden') }}>
    <div class="ui-table-wrap">
        <table class="ui-table">
            <thead>{{ $head ?? '' }}</thead>
            <tbody @if ($loading) wire:loading.class="ui-table-loading" @endif>
                @if ($isEmpty)
                    <tr>
                        <td colspan="{{ $columns }}" class="ui-table-empty-cell">
                            <x-ui.empty-state :icon="$emptyIcon" :title="$emptyTitle" :description="$emptyDescription">
                                @isset($emptyAction)
                                    <x-slot:action>{{ $emptyAction }}</x-slot:action>
                                @endisset
                            </x-ui.empty-state>
                        </td>
                    </tr>
                @else
                    {{ $slot }}
                @endif
            </tbody>
        </table>
    </div>

    @isset($footer)
        {{ $footer }}
    @endisset
</div>
