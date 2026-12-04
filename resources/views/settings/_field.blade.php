<div>
    <label for="{{ $key }}" class="label">{{ $label }}</label>
    <div class="relative mt-1">
        <input id="{{ $key }}" name="{{ $key }}" type="{{ $type }}" step="{{ $step }}" value="{{ $value }}" class="field font-mono tabular-nums {{ $unit ? 'pr-14' : '' }}" required>
        @if ($unit)<span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs text-zinc-500">{{ $unit }}</span>@endif
    </div>
    @if ($hint)<p class="hint">{{ $hint }}</p>@endif
    @if ($errors->has($key))<p class="mt-1 text-xs text-red-600">{{ $errors->first($key) }}</p>@endif
</div>
