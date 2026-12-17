<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Machines &amp; Attendance"
        title="Supervisor Assignments"
        description="Map team leaders to subordinates by ERP sector."
    />

    @if ($canManage)
        <x-ui.card title="Create assignment" icon="user-plus" subtitle="Subordinates decide whose attendance requests the leader can review.">
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                <x-ui.field label="Sector" :error="$errors->first('sector_id')">
                    <x-ui.select wire:model.defer="sector_id">
                        <option value="0">Select sector</option>
                        @foreach ($sectors as $sector)
                            @php
                                $sectorCode = $sector['sectorCode'] ?? null;
                            @endphp
                            <option value="{{ $sector['id'] }}">
                                {{ $sector['name'] }}@if ($sectorCode !== null && $sectorCode !== '') ({{ $sectorCode }})@endif
                            </option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>

                <x-ui.field label="Leader employee ID" :error="$errors->first('leader_employee_id')">
                    <x-ui.input wire:model.defer="leader_employee_id" type="number" min="1" placeholder="Leader employee ID" />
                </x-ui.field>
            </div>

            <div class="mt-3">
                <x-ui.field label="Subordinates" :error="$errors->first('subordinate_employee_ids')" hint="Add one employee ID at a time, then save.">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-ui.input wire:model.defer="subordinateInput" type="number" min="1" placeholder="Subordinate employee ID" class="max-w-xs" />
                        <x-ui.button type="button" variant="secondary" size="sm" icon="plus" wire:click="addSubordinate">Add subordinate</x-ui.button>
                    </div>
                </x-ui.field>

                @if ($subordinate_employee_ids !== [])
                    <div class="mt-3 flex flex-wrap items-center gap-1">
                        <span class="ui-section-title mr-1">Queued</span>
                        @foreach ($subordinate_employee_ids as $subId)
                            <x-ui.badge variant="brand" class="ui-mono">{{ $subId }}</x-ui.badge>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="mt-4 flex flex-wrap gap-2">
                <x-ui.button icon="check" wire:click="save">Save assignments</x-ui.button>
            </div>
        </x-ui.card>
    @endif

    <x-ui.data-table
        :columns="5"
        :is-empty="$rows->isEmpty()"
        empty-title="No supervisor assignments"
        empty-description="Create an assignment to give a team leader review rights."
        empty-icon="users"
    >
        <x-slot:head>
            <tr>
                <th>Sector</th>
                <th>Leader</th>
                <th>Subordinate</th>
                <th>Status</th>
                <th class="text-right">Actions</th>
            </tr>
        </x-slot:head>

        @foreach ($rows as $row)
            @php
                $sectorEntry = $sectorLabels[(int) $row->sector_id] ?? null;
            @endphp
            <tr wire:key="supervisor-row-{{ $row->id }}">
                <td>
                    @if ($sectorEntry === null)
                        <span class="text-[color:var(--ink-3)]">—</span>
                    @else
                        <div class="flex flex-wrap items-center gap-1">
                            <x-ui.badge variant="brand">{{ $sectorEntry['name'] }}</x-ui.badge>
                            @if ($sectorEntry['code'] !== null)
                                <x-ui.badge variant="neutral" class="ui-mono">{{ $sectorEntry['code'] }}</x-ui.badge>
                            @endif
                        </div>
                    @endif
                </td>
                <td class="ui-mono">{{ $row->leader_employee_id }}</td>
                <td class="ui-mono">{{ $row->subordinate_employee_id }}</td>
                <td>
                    <x-ui.badge :variant="$row->is_active ? 'success' : 'neutral'" dot>
                        {{ $row->is_active ? 'Active' : 'Inactive' }}
                    </x-ui.badge>
                </td>
                <td class="text-right">
                    @if ($canManage)
                        <x-ui.action-menu>
                            <x-ui.action-menu-item icon="refresh" wire-click="toggle({{ $row->id }})">
                                {{ $row->is_active ? 'Deactivate' : 'Activate' }}
                            </x-ui.action-menu-item>
                            <div class="ui-dropdown-divider"></div>
                            <x-ui.action-menu-item icon="trash" danger wire-click="remove({{ $row->id }})">Delete</x-ui.action-menu-item>
                        </x-ui.action-menu>
                    @else
                        <span class="text-[color:var(--ink-3)]">—</span>
                    @endif
                </td>
            </tr>
        @endforeach

        <x-slot:footer>
            <x-zkteco.pager :paginator="$rows" />
        </x-slot:footer>
    </x-ui.data-table>
</div>
