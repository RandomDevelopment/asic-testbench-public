<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ASIC Testbench</title>
    @livewireStyles
    <style>
        body { font: 1rem/1.5 system-ui, sans-serif; margin: 0 auto; max-width: 75rem; padding: 1rem; color: #18212b; }
        nav { display: flex; flex-wrap: wrap; gap: 1rem; padding-block: 1rem; border-block: 1px solid #ccd2d8; }
        a { color: #174b7a; } a:focus-visible, button:focus-visible, input:focus-visible { outline: 3px solid #18212b; outline-offset: 3px; }
        main { padding-block: 1rem; } label { display: block; } input, button, select { font: inherit; padding: .5rem; max-width: 100%; box-sizing: border-box; }
        .slots { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 18rem), 1fr)); gap: 1rem; }
        .state { border: 1px solid #ccd2d8; padding: .25rem .5rem; display: inline-block; }
        [wire\:loading] { display: none; }
    </style>
</head>
<body>
<a href="#main">Skip to content</a>
<header><h1>ASIC Testbench</h1>
<nav aria-label="Application">
@foreach (['bench' => 'Bench', 'inventory' => 'Inventory', 'workflows' => 'Workflows', 'profiles' => 'Profiles', 'reports' => 'Reports', 'printers' => 'Printers', 'appliance' => 'Appliance status', 'administration' => 'Administration'] as $path => $label)
    <a href="/{{ $path }}" @if(request()->is($path)) aria-current="page" @endif>{{ $label }}</a>
@endforeach
</nav>
@auth<form method="post" action="/logout">@csrf<button type="submit">Log out</button></form>@endauth
</header>
@unless(request()->routeIs('profiles'))
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
@if($errors->any())<div role="alert"><p>Please correct the following errors.</p><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@endunless
<main id="main">{{ $slot }}</main>
@livewireScripts
</body>
</html>
