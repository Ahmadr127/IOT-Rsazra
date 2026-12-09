{{-- This PC's agent (php artisan usb:watch), then agents on other PCs; refreshed every 2 s by usb/index. --}}
<div id="usb-agents" class="space-y-4">
    @if ($local)
        @include('usb._agent', ['agent' => $local])
    @else
        <section class="panel">
            <div class="panel-head flex flex-wrap items-center gap-3">
                <h2 class="panel-title">{{ \App\Models\UsbAgent::LOCAL_NAME }}</h2>
                <span class="rounded bg-zinc-100 px-2 py-0.5 text-xs font-medium text-zinc-600">OFFLINE</span>
            </div>
            <p class="panel-body text-sm text-zinc-500">@include('usb._local_hint')</p>
        </section>
    @endif

    @foreach ($agents as $agent)
        @include('usb._agent')
    @endforeach
</div>
