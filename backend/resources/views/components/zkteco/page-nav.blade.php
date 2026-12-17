@props(['class' => '', 'inline' => false])

<nav {{ $attributes->class([
    'zk-page-nav',
    'zk-page-nav-inline' => $inline,
    'zk-page-nav-standalone' => ! $inline,
    $class,
]) }}>
    @canPermission('zkteco.dashboard.view')
        <a href="{{ route('zkteco.dashboard') }}"
           @class([
               'zk-page-tab',
               'zk-page-tab-active' => request()->routeIs('zkteco.dashboard'),
               'zk-page-tab-idle' => ! request()->routeIs('zkteco.dashboard'),
           ])>
            Dashboard
        </a>
    @endcanPermission

    @canPermission('zkteco.register.view')
        <a href="{{ route('zkteco.register-user') }}"
           @class([
               'zk-page-tab',
               'zk-page-tab-active' => request()->routeIs('zkteco.register-user'),
               'zk-page-tab-idle' => ! request()->routeIs('zkteco.register-user'),
           ])>
            Register Users
        </a>
    @endcanPermission
</nav>
