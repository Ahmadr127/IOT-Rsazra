{{-- NORMAL / ALARM / SENSOR_FAULT badge. identifier: let live-refresh read and replace it. --}}
@props(['state', 'identifier' => null])
<span class="status status-{{ strtolower($state) }}" @if ($identifier) data-live="{{ $identifier }}" data-field="state" @endif>{{ $state }}</span>
