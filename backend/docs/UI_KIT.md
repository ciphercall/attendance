# UI Kit — ZKTeco redesign

This is the shared design system for the 2026 UI rebuild. Every page uses these components; do not add
new CSS classes or edit `resources/css/app.css`, `resources/views/components/**`, `routes/web.php` or
`config/navigation.php` from a page task. If something is missing, report it instead of inventing it.

## Page skeleton

```blade
<div class="app-page">
    <x-ui.page-header eyebrow="Attendance" title="Attendance Requests" description="…">
        <x-slot:actions>
            <x-ui.button variant="secondary" size="sm" icon="download" wire:click="exportCsv">Export</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.card title="Filters" icon="filter"> … </x-ui.card>

    <div class="ui-kpi-grid"> <x-ui.stat-card … /> </div>
</div>
```

- `.app-page` is a vertical flex stack with 1.35rem gaps. Do **not** wrap content in `.zk-teco-page`
  or `.app-page--flat` any more.
- Keep `zk-fade-in` only on the page root if you want the entrance animation.

## Components (all under `resources/views/components/ui`)

| Component | Props | Notes |
|---|---|---|
| `x-ui.page-header` | `eyebrow`, `title`, `description`, `back`, `backLabel` + `actions` slot | Replaces `x-zkteco.page-header` / `x-reports.page-heading`. |
| `x-ui.breadcrumbs` | `items` (array of `label`/`url`) | Use only when the page has a parent. |
| `x-ui.card` | `title`, `subtitle`, `icon`, `bodyClass`, `footerClass`, `actions` slot, `header` slot, `footer` slot | Body padding is `1.1rem`; pass `body-class="p-0"` for tables. |
| `x-ui.stat-card` | `label`, `value`, `meta`, `icon`, `accent` (`brand/emerald/violet/amber/rose/cyan`), `trend` | Icon is a name from the registry. |
| `x-ui.data-table` | `columns` (int), `isEmpty`, `loading`, `emptyTitle`, `emptyDescription`, `emptyIcon`, `head` slot, `footer` slot, default slot = rows | Renders the table shell + empty row + optional footer. |
| `x-ui.empty-state` | `icon`, `title`, `description`, `action` slot | |
| `x-ui.badge` | `variant` (`success/warning/danger/info/brand/neutral`), `dot` | For status labels. |
| `x-ui.button` | `variant` (`primary/secondary/outline/ghost/danger/success`), `size` (`xs/sm/md`), `href`, `icon`, `iconRight`, `type` | `wire:click` and `href` both supported. |
| `x-ui.action-menu` | `align` (`left/right`), `label` | Row ⋯ menu. Wrap items in `x-ui.action-menu-item`. |
| `x-ui.action-menu-item` | `href`, `icon`, `danger`, `wireClick` | |
| `x-ui.modal` | `title`, `subtitle`, `maxWidth`, `close` (Livewire method) + `footer` slot | Render inside `@if ($show…Modal)`. `close` adds the X button and ESC handler. |
| `x-ui.drawer` | `title`, `subtitle`, `close` (default `closeDrawer`), `wide` + `footer` slot | Right slide-over for record details. |
| `x-ui.field` | `label`, `for`, `hint`, `error` | Wrap inputs. |
| `x-ui.input`, `x-ui.select`, `x-ui.textarea` | native attributes; `select` also takes `options` / `placeholder` | Use `wire:model` exactly as the old markup did. |
| `x-ui.checkbox`, `x-ui.switch` | `name`, `label` / `on`, `click`, `label` | |
| `x-ui.avatar` | `name`, `size` (`sm/md/lg`) | Initials. |
| `x-ui.progress` | `value`, `max`, `label` | |
| `x-ui.skeleton` | `class` | Loading placeholders. |
| `x-ui.icon` | `name`, `class` | Registry below. |
| `x-ui.punch-location` | `lat`, `lng`, `address`, `coords`, `label` | **Use this for every address/coordinate cell.** It normalises junk addresses and powers the hover map card. |
| `x-ui.erp-status` | `status`, `subject` | One replacement for the repeated ERP warning ladders. |
| `x-ui.copy-button` | `value`, `label` | Copy-to-clipboard. |
| `x-ui.map-toolbar` | `title`, `subtitle`, `actions` slot | Put above a map. |
| `x-ui.toast` | — | Already rendered once in the layout; dispatch `$this->dispatch('toast', type: 'success', message: '…')` from Livewire actions. |

Existing components still work and were restyled: `x-zkteco.panel-card`, `x-zkteco.data-panel`,
`x-zkteco.stat-card`, `x-zkteco.status-chip`, `x-zkteco.pager`, `x-zkteco.sortable-th`,
`x-zkteco.page-nav`, `x-zkteco.master-nav`, `x-zkteco.date-range-picker`,
`x-zkteco.typable-combobox`, `x-reports.*`.

## Icon names

`dashboard chart activity trending-up trending-down calendar calendar-days clock users user user-plus
user-check check check-circle x x-circle alert-triangle alert-circle info search filter download upload
printer plus minus edit trash eye eye-off refresh bolt flag phone mail building database server settings
sliders shield key lock logout menu sun moon monitor command more-horizontal more-vertical chevron-down
chevron-up chevron-left chevron-right arrow-left arrow-right arrow-up-right external-link copy file-text
clipboard list grid layers map map-pin navigation crosshairs maximize minimize target wifi offline
sparkles inbox folder camera image fingerprint cpu hard-drive scan-face home compass route store truck
wheat briefcase badge-check play pause rotate-ccw send credit-card receipt package help`

## Rules

1. **Never change behaviour.** Keep every `wire:model`, `wire:model.live`/`.defer`/`.debounce`,
   `wire:click`, `wire:submit`, `wire:poll`, `wire:ignore`, `wire:key`, public property name, method
   name, route name, permission gate and filter semantic exactly as it was. This is a visual rebuild.
2. **Keep print.** Report pages keep `x-reports.print-header`, `print:hidden` regions,
   `x-reports.print-signatures`, the `.report-page` root class and all table content. Grid/print
   documents are not part of this pass.
3. **Keep maps.** Do not rename map element ids (`geoTrackingMap`, `locationHistoryMap`,
   `marketVisitsMap`, `dealerVisitsMap`, `farmVisitsMap`), do not remove `wire:ignore`, and keep the
   `x-init`/`wire:key` payload contract. The JS already adds dark map styles and marker hover.
4. **Page tabs:** keep `x-zkteco.page-nav` / `x-zkteco.master-nav`.
5. **No inline `<svg>`** for icons — use `x-ui.icon`. No hard-coded hex colours, no `dark:` utilities
   unless unavoidable; the CSS variables already handle both themes.
6. **Detail UX:** for read-only report rows, use a per-row Alpine drawer/modal (no Livewire round trip)
   with the row data already rendered. For CRUD entities (users, requests, devices, masters), add
   `public ?int $viewingId`/`public bool $show…` state + `open…/close…` methods to the page class and a
   `x-ui.drawer`.
7. **Address cells:** always `<x-ui.punch-location :lat="…" :lng="…" :address="…" :coords="…" label="…" />`.
   Never print a raw address or Plus Code.
8. **Map toolbar:** buttons may call `window.reportMaps.fit('<mapId>')` and
   `window.reportMaps.toggleFullscreen('<mapId>')`. `layouts/app.blade.php` sets
   `window.zktecoGoogleMapsKey` and `window.zktecoGoogleMapsMapId` for every page, so a
   `<x-ui.punch-location>` (or any `[data-location-popup]`) anchor renders its hover map without
   per-view setup. Maps need billing enabled on the Cloud project and a Map ID (`GOOGLE_MAPS_MAP_ID`)
   for Advanced Markers; when Google rejects the key the card falls back to the address plus an
   "Open in Google Maps" link.
9. **Actions feedback:** after a successful Livewire action, dispatch a toast:
   `$this->dispatch('toast', type: 'success', message: 'Saved.');` (keep any existing flash/session behaviour).
10. **Tables:** prefer `x-ui.data-table`; row actions go in `x-ui.action-menu`. Keep `wire:key` on rows.
11. **Empty/loading:** show `x-ui.skeleton` blocks while `wire:loading` for tables and cards.
12. **Mobile:** every grid must collapse to one column; filter bars stack; tables scroll horizontally.
13. **Standalone pages:** `auth/*` and `errors/minimal` render without Livewire, and Alpine ships only
    inside Livewire's bundle, so `x-data`, `x-show`, `x-text`, `@click` and `:attr` do nothing there,
    while `x-cloak` either does nothing or (where a `[x-cloak]{display:none}` rule is present) hides
    the element for ever. Never use them outside the two layouts: a `x-show` spinner stays visible on
    load. Use plain markup plus a small inline vanilla script — see `auth/login.blade.php`.
