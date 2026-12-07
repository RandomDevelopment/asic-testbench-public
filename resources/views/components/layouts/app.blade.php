<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? "ASIC Testbench" }} | ASIC Testbench</title>
    @livewireStyles
    <style>
        body { font: 1rem/1.5 system-ui, sans-serif; margin: 0 auto; max-width: 75rem; padding: 1rem; color: #18212b; overflow-wrap: anywhere; min-height: 100vh; box-sizing: border-box; display: flex; flex-direction: column; }
        nav { display: flex; flex-wrap: wrap; gap: 1rem; padding-block: 1rem; border-block: 1px solid #ccd2d8; }
        a { color: #174b7a; } a:focus-visible, button:focus-visible, input:focus-visible { outline: 3px solid #18212b; outline-offset: 3px; }
        .skip-link:not(:focus) { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
        main { padding-block: 1rem; flex: 1; } label { display: block; } input, button, select { font: inherit; padding: .5rem; max-width: 100%; box-sizing: border-box; }
        footer { border-top: 1px solid #ccd2d8; padding-top: 1rem; font-size: .875rem; display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: .75rem 1.5rem; }
        pre { white-space: pre-wrap; overflow-wrap: anywhere; }
        .slots { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 18rem), 1fr)); gap: 1rem; }
        .state { border: 1px solid #ccd2d8; padding: .25rem .5rem; display: inline-block; }
        #expired-session { position: sticky; top: 0; z-index: 1; background: Canvas; border: 1px solid #ccd2d8; padding: .5rem; }
        .setup-panel { max-width: 43rem; }
        .setup-panel form > button, .setup-panel form > label, .setup-panel details { margin-top: .75rem; }
        .setup-panel dt { font-weight: 600; }
        .setup-panel dd { margin: 0 0 .5rem; }
        .bench-actions { display: flex; flex-wrap: wrap; align-items: end; gap: .75rem; }
        .bench-run { border-top: 1px solid #ccd2d8; padding: .75rem 0; }
        .appliance-qr { margin: 0; padding: .625rem; width: fit-content; max-width: 100%; box-sizing: border-box; border: 1px solid #ccd2d8; border-radius: .5rem; background: #fff; }
        .appliance-qr img { display: block; width: min(11rem, 100%); height: auto; background: #fff; image-rendering: pixelated; }
        .appliance-qr-compact img { width: min(10rem, 100%); }
        .appliance-qr figcaption { margin-top: .375rem; max-width: 14rem; font-size: .8125rem; line-height: 1.35; color: #465b6f; }
        .appliance-device-qr { max-width: 100%; }
        .appliance-device-qr summary { cursor: pointer; font-weight: 600; color: #174b7a; }
        .appliance-device-qr .appliance-qr { margin-top: .5rem; }
        .timezone-picker { position: relative; }
        #timezone-hint { display: block; margin-top: .375rem; color: #465b6f; font-size: .875rem; }
        .timezone-results { position: absolute; z-index: 2; inset-inline: 0; margin-block: .25rem; }
        .timezone-results ul, .timezone-empty:not(:empty) { border: 1px solid #c6d3df; border-radius: .5rem; background: #fff; }
        .timezone-results ul { list-style: none; padding: 0; margin: 0; max-height: 14rem; overflow-y: auto; }
        .timezone-results li { display: grid; align-content: center; min-height: 2.75rem; padding: .375rem .75rem; cursor: pointer; }
        .timezone-results li:hover, .timezone-results [aria-selected="true"] { background: #e9f1f7; }
        .timezone-results small { color: #465b6f; }
        .timezone-empty:not(:empty) { padding: .5rem .75rem; }
        [x-cloak] { display: none !important; }
        [wire\:loading] { display: none; }
    </style>
    @stack('styles')
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>
<div id="expired-session" hidden>
    <span role="alert">This page's session has expired. Copy any unsaved changes before reloading.</span>
    <button type="button">Reload page</button>
</div>
<header><h1>ASIC Testbench</h1>
@auth
@unless(request()->routeIs('operator-setup', 'operator-setup.post-update'))
    <nav aria-label="Application">
        <a href="{{ route('bench') }}" @if(request()->routeIs('bench', 'observe')) aria-current="page" @endif>Bench</a>
        <a href="{{ auth()->user()->administrator ? route('operator-settings') : route('firmware-planning') }}" @if(request()->routeIs('operator-settings', 'firmware-planning', 'observation-diagnostics.*')) aria-current="page" @endif>Settings</a>
    </nav>
@endunless
@unless(auth()->user()->appliance_local)
    <form method="post" action="/logout">@csrf<button type="submit">Log out</button></form>
@endunless
@endauth
</header>
@unless(request()->routeIs('observe', 'bench', 'bench.replay', 'profiles', 'inventory', 'firmware-catalog', 'firmware-planning', 'administration', 'reports', 'printers', 'appliance'))<x-feedback />@endunless
<main id="main">{{ $slot }}</main>
<footer><span>Build <code title="{{ config('app.revision') }}">{{ substr(config('app.revision'), 0, 12) }}</code></span>@auth @unless(request()->routeIs('operator-setup', 'operator-setup.post-update')) @php($footerApplianceAddress = app(\App\Application\ApplianceAddress::class)->resolve(request())) @if($footerApplianceAddress['url'] !== null)<details class="appliance-device-qr"><summary>Open on another device</summary><x-appliance-address-qr :url="$footerApplianceAddress['url']" :size="160" compact /></details>@endif @endunless @endauth</footer>
<script>
    document.addEventListener('livewire:init', () => {
        const notice = document.getElementById('expired-session');
        notice.querySelector('button').addEventListener('click', () => window.location.reload());

        Livewire.interceptRequest(({ onError }) => {
            onError(({ response, preventDefault }) => {
                if (response.status !== 419) return;
                preventDefault();
                notice.hidden = false;
            });
        });

        Livewire.interceptAction(({ action }) => {
            if (!notice.hidden) action.cancel();
        });
    });
</script>
@livewireScripts
</body>
</html>
