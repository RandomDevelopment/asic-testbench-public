<x-layouts.app title="Log in">
<h2>Log in</h2>
@unless(\App\Models\User::query()->exists())<p><a href="/setup">Create the first administrator</a> using the setup code supplied by the installation owner.</p>@endunless
<form method="post" action="/login">
    @csrf
    <x-field name="email" label="Email" type="email" autocomplete="username" required />
    <x-field name="password" label="Password" type="password" autocomplete="current-password" required />
    <button type="submit">Log in</button>
</form>
<p>Account recovery requires authorized local console access.</p>
</x-layouts.app>
