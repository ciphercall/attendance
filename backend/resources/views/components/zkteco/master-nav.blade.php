@props(['class' => ''])

@php
    // One definition of the master pages, shared by this nav and by the Master
    // Data sidebar section in config/navigation.php. Kept here rather than read
    // back out of the nav config so the tab strip and the sidebar cannot drift
    // apart.
    //
    // The curated company master lives here alongside the ERP master
    // pages: it is written by the seeder and the Sales sync, never by
    // hand, so it belongs on the same read-only tab strip.
    $masterTabs = [
        ['label' => 'Companies', 'route' => 'masters.companies'],
        ['label' => 'ERP Sectors', 'route' => 'masters.erp-sectors'],
        ['label' => 'ERP Departments', 'route' => 'masters.erp-departments'],
        ['label' => 'ERP Designations', 'route' => 'masters.erp-designations'],
        ['label' => 'ERP Employees', 'route' => 'masters.erp-employees'],
    ];
@endphp

@canPermission('masters.view')
    <nav {{ $attributes->class(['zk-page-nav', 'zk-page-nav-standalone', $class]) }}>
        <div class="flex items-center gap-1">
            @foreach ($masterTabs as $tab)
                <a href="{{ route($tab['route']) }}"
                   @class([
                       'zk-page-tab',
                       'zk-page-tab-active' => request()->routeIs($tab['route']),
                       'zk-page-tab-idle' => ! request()->routeIs($tab['route']),
                   ])>
                    {{ $tab['label'] }}
                </a>
            @endforeach
        </div>
    </nav>
@endcanPermission
