@props([
    'lat' => null,
    'lng' => null,
    'address' => null,
    'coords' => null,
    'label' => 'Location',
    'deviceType' => null,
    'source' => null,
])

@php
    $normalizer = app(\App\Services\Geo\AddressNormalizer::class);
    $cleanAddress = $normalizer->clean($address);
    $coordText = filled($coords) ? $coords : $normalizer->formatCoords($lat, $lng);
    $hasCoords = is_numeric($lat) && is_numeric($lng)
        && ! ((float) $lat === 0.0 && (float) $lng === 0.0);

    // A punch from the mobile app that captured nothing is a different fact from a
    // terminal punch, which has no GPS hardware at all.
    $appSources = ['android', 'mobile', 'ios', 'app', 'self_punch', 'android_daily_span'];
    $isAppPunch = in_array(strtolower(trim((string) $deviceType)), $appSources, true)
        || in_array(strtolower(trim((string) $source)), $appSources, true);

    $missingText = $isAppPunch ? 'GPS not captured (app)' : 'No GPS';
    $text = $cleanAddress ?: ($coordText ?: $missingText);
@endphp

@if ($hasCoords)
    <button
        type="button"
        class="punch-location-anchor"
        data-location-popup
        data-lat="{{ $lat }}"
        data-lng="{{ $lng }}"
        data-address="{{ $cleanAddress }}"
        data-coords="{{ $coordText }}"
        data-label="{{ $label }}"
        title="Show {{ strtolower($label) }} on the map"
    >
        <x-ui.icon name="map-pin" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
        <span class="punch-location-text">{{ $text }}</span>
    </button>
@else
    <span class="punch-location-anchor is-plain" title="{{ $text }}">
        <x-ui.icon name="map-pin" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
        <span class="punch-location-text">{{ $text }}</span>
    </span>
@endif
