@props(['name', 'label', 'type' => 'text'])
<label for="{{ $name }}">{{ $label }}</label>
<input id="{{ $name }}" name="{{ $name }}" type="{{ $type }}" {{ $attributes }} aria-describedby="{{ $name }}-error" @error($name) aria-invalid="true" @enderror>
<span id="{{ $name }}-error">@error($name){{ $message }}@enderror</span>
