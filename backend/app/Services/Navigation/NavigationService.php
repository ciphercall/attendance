<?php

namespace App\Services\Navigation;

use App\Models\User;
use App\Services\AccessControlService;
use Illuminate\Support\Facades\Route;

class NavigationService
{
    public function __construct(private readonly AccessControlService $accessControl)
    {
    }

    /**
     * Permission- and route-guarded navigation tree.
     *
     * A nav entry whose route name no longer exists (or whose permission is
     * missing) is dropped instead of throwing RouteNotFoundException while
     * every authenticated page renders the sidebar.
     *
     * @return array<int, array<string, mixed>>
     */
    public function tree(?User $user): array
    {
        $sections = [];

        foreach (config('navigation', []) as $section) {
            $children = [];

            foreach ($section['children'] ?? [] as $item) {
                if (! $this->isVisible($item, $user)) {
                    continue;
                }

                $children[] = $item;
            }

            if ($children === []) {
                continue;
            }

            $section['children'] = $children;
            $sections[] = $section;
        }

        return $sections;
    }

    public function isVisible(array $item, ?User $user): bool
    {
        $routeName = (string) ($item['route'] ?? '');
        $permission = (string) ($item['permission'] ?? '');

        if ($routeName === '' || ! Route::has($routeName) || $user === null) {
            return false;
        }

        // Opt-in for entries every signed-in user may open (the PCNS inbox).
        // Everything else still requires a named permission.
        if (! empty($item['auth_only'])) {
            return true;
        }

        if ($permission === '') {
            return false;
        }

        return $this->accessControl->userCan($user, $permission);
    }

    public function isActive(array $item): bool
    {
        $patterns = $item['active'] ?? ($item['route'] ?? []);

        foreach ((array) $patterns as $pattern) {
            if (is_string($pattern) && $pattern !== '' && request()->routeIs($pattern)) {
                return true;
            }
        }

        return false;
    }

    public function url(array $item): ?string
    {
        $routeName = (string) ($item['route'] ?? '');

        return $routeName !== '' && Route::has($routeName) ? route($routeName) : null;
    }

    public function firstUrl(?User $user): string
    {
        foreach ($this->tree($user) as $section) {
            foreach ($section['children'] as $item) {
                $url = $this->url($item);

                if ($url !== null) {
                    return $url;
                }
            }
        }

        return url('/login');
    }

    /**
     * Flat list used by the command palette.
     *
     * @return array<int, array{label: string, section: string, url: string, icon: string, description: string}>
     */
    public function flat(?User $user): array
    {
        $items = [];

        foreach ($this->tree($user) as $section) {
            foreach ($section['children'] as $item) {
                $url = $this->url($item);

                if ($url === null) {
                    continue;
                }

                $items[] = [
                    'label' => (string) ($item['label'] ?? ''),
                    'section' => (string) ($section['label'] ?? ''),
                    'url' => $url,
                    'icon' => (string) ($item['icon'] ?? 'arrow-right'),
                    'description' => (string) ($item['description'] ?? ''),
                ];
            }
        }

        return $items;
    }

    /**
     * @return array{section: ?string, label: ?string, url: ?string}
     */
    public function currentTrail(?User $user): array
    {
        foreach ($this->tree($user) as $section) {
            foreach ($section['children'] as $item) {
                if ($this->isActive($item)) {
                    return [
                        'section' => (string) ($section['label'] ?? ''),
                        'label' => (string) ($item['label'] ?? ''),
                        'url' => $this->url($item),
                    ];
                }
            }
        }

        return ['section' => null, 'label' => null, 'url' => null];
    }
}
