<x-layouts.app title="First-run setup">
<h2>Create your administrator</h2>
<p>Development release. Enter the setup code supplied by the installation owner. Use this on a trusted local network.</p>
<form method="post" action="/setup">
    @csrf
    <x-field name="setup_code" label="Setup code from the installation owner" type="password" autocomplete="off" required />
    <x-field name="name" label="Your name" autocomplete="name" required />
    <x-field name="email" label="Email" type="email" autocomplete="username" required />
    <x-field name="password" label="New password, at least 16 characters" type="password" autocomplete="new-password" required />
    <x-field name="password_confirmation" label="Confirm password" type="password" autocomplete="new-password" required />
    <x-target-firmware name="target_firmware" :selected="old('target_firmware', \App\Domain\FirmwareTarget::DEFAULT->value)" required />
    <button type="submit">Create administrator</button>
</form>
</x-layouts.app>
