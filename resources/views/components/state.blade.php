@props(['value'])
@php($labels = ['unknown' => 'Unknown', 'blocked' => 'Blocked', 'failed' => 'Failed', 'active' => 'Active', 'completed' => 'Completed'])
<span class="state" role="status">{{ $labels[$value] ?? 'Unknown' }}</span>
