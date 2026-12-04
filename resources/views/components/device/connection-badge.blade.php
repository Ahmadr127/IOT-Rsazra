{{-- ONLINE / OFFLINE / NONAKTIF badge. live: let live-refresh read and replace it. --}}
@props(['device', 'live' => false])
@php $online = $device->isOnline(); @endphp
<span class="status {{ ! $device->is_enabled ? 'status-disabled' : ($online ? 'status-online' : 'status-offline') }}" @if ($live) data-live="{{ $device->identifier }}" data-field="online" @endif>{{ ! $device->is_enabled ? 'NONAKTIF' : ($online ? 'ONLINE' : 'OFFLINE') }}</span>
