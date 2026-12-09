{{-- ONLINE / OFFLINE / NONAKTIF / ? badge. live: let live-refresh read and replace it.
     "?" (status-unknown) means the server itself is not receiving data. --}}
@props(['device', 'live' => false])
@php $state = $device->connectionState(); @endphp
<span class="status status-{{ $state }}" @if ($state === 'unknown') title="Server penerima data (mqtt:listen / broker) tidak berjalan" @endif @if ($live) data-live="{{ $device->identifier }}" data-field="online" @endif>{{ ['online' => 'ONLINE', 'offline' => 'OFFLINE', 'disabled' => 'NONAKTIF', 'unknown' => 'TIDAK DIKETAHUI'][$state] }}</span>
