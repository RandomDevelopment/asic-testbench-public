<x-layouts.app title="First-run setup">
<h2>Create your administrator</h2>
<p>Development release. Enter the unique setup code shown on this appliance's console. Use this on a trusted local network.</p>
<form method="post" action="/setup">
    @csrf
    <x-field name="setup_code" label="Console setup code" type="password" autocomplete="off" required />
    <x-field name="name" label="Your name" autocomplete="name" required />
    <x-field name="email" label="Email" type="email" autocomplete="username" required />
    <x-field name="password" label="New password, at least 16 characters" type="password" autocomplete="new-password" required />
    <x-field name="password_confirmation" label="Confirm password" type="password" autocomplete="new-password" required />
    <button type="submit">Create administrator</button>
</form>
</x-layouts.app>
