@props(['id' => 'target-firmware', 'selected' => null, 'defaultLabel' => null])
<label for="{{ $id }}">Target firmware</label>
<select id="{{ $id }}" {{ $attributes }}>
    @if($defaultLabel !== null)<option value="">Use saved preference ({{ $defaultLabel }})</option>@endif
    @foreach(\App\Domain\FirmwareTarget::options() as $value => $label)
        <option value="{{ $value }}" @selected($selected === $value)>{{ $label }}</option>
    @endforeach
</select>
