@props(['url', 'size' => 176, 'compact' => false])
@php($normalized = is_string($url) ? \App\Application\ApplianceAddress::normalizeUrl($url) : null)
@if($normalized !== null)
<figure class="appliance-qr{{ $compact ? ' appliance-qr-compact' : '' }}">
    <img src="{{ \App\Domain\QrCode::svgDataUri($normalized) }}" alt="QR code for appliance web address {{ $normalized }}" width="{{ $size }}" height="{{ $size }}">
    <figcaption>Scan to open <code>{{ $normalized }}</code> on another device.</figcaption>
</figure>
@endif
