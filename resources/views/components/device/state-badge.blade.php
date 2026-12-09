{{-- NORMAL / ALARM / SENSOR_FAULT badge for an event. The current room condition of
     a device uses x-device.condition, which also handles offline devices. --}}
@props(['state'])
<span class="status status-{{ strtolower($state) }}">{{ $state }}</span>
