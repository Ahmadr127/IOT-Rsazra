{{-- This PC's agent (php artisan usb:watch), then agents on other PCs; refreshed every 2 s by usb/index. --}}
<div id="usb-agents" class="space-y-4">
    @if ($local)
        @include('usb._agent', ['agent' => $local])
    @endif

    @foreach ($agents as $agent)
        @include('usb._agent')
    @endforeach
</div>
