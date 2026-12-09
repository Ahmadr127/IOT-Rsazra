{{-- "Atur grafik": one dialog per page, for admins only. A button opens it with
     the device's data:
       <button type="button" data-chart-settings="{{ json_encode($device->chartSettingsPayload()) }}"
               onclick="window.dispatchEvent(new CustomEvent('open-chart-settings', { detail: this }))">
     Saving (or "Kembalikan bawaan") sends the settings to the server, puts the
     saved settings back on that button and fires "chart-settings:saved" on
     document ({ device, settings }), so the page redraws its charts without
     a reload. The server checks the permission again (charts.manage). --}}
<script>
    window.chartSettingsForm = () => ({
        trigger: null,
        device: '',
        name: '',
        url: '',
        sensors: [],
        windows: [15, 30, 60],
        form: { window: 30, y_mode: 'auto', y_min: '', y_max: '', show_limits: true, hidden: [], colors: {} },
        errors: [],
        busy: false,

        open(trigger) {
            const data = JSON.parse(trigger.dataset.chartSettings);
            const s = data.settings;
            this.trigger = trigger;
            this.device = data.device;
            this.name = data.name;
            this.url = data.url;
            this.sensors = data.sensors;
            this.windows = data.windows;
            this.form = {
                window: s.window,
                y_mode: s.y_mode,
                y_min: s.y_min ?? '',
                y_max: s.y_max ?? '',
                show_limits: s.show_limits,
                hidden: [...s.hidden],
                colors: { ...s.colors },
            };
            this.errors = [];
            this.$dispatch('open-modal', 'chart-settings');
        },

        isShown(key) { return !this.form.hidden.includes(key); },
        toggle(key) {
            this.form.hidden = this.isShown(key) ? [...this.form.hidden, key] : this.form.hidden.filter(k => k !== key);
        },

        save() {
            if (this.form.y_mode === 'fixed') {
                const min = parseFloat(this.form.y_min), max = parseFloat(this.form.y_max);
                if (!Number.isFinite(min) || !Number.isFinite(max)) { this.errors = ['Isi nilai minimum dan maksimum sumbu Y.']; return; }
                if (min >= max) { this.errors = ['Nilai maksimum sumbu Y harus lebih besar dari minimum.']; return; }
            }
            const body = { ...this.form, y_min: this.form.y_mode === 'fixed' ? this.form.y_min : null, y_max: this.form.y_mode === 'fixed' ? this.form.y_max : null };
            this.send('PUT', body);
        },

        reset() { this.send('DELETE', null); },

        async send(method, body) {
            this.busy = true;
            this.errors = [];
            try {
                const response = await fetch(this.url, {
                    method,
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    },
                    body: body === null ? undefined : JSON.stringify(body),
                    signal: AbortSignal.timeout(10000),
                });
                const json = await response.json().catch(() => ({}));
                if (response.status === 422) { this.errors = Object.values(json.errors ?? {}).flat(); return; }
                if (response.status === 403) { this.errors = ['Hanya admin yang dapat mengubah pengaturan grafik.']; return; }
                if (response.status === 419) { this.errors = ['Sesi berakhir. Muat ulang halaman lalu coba lagi.']; return; }
                if (!response.ok) { this.errors = ['Gagal menyimpan (kode ' + response.status + ').']; return; }
                const payload = JSON.parse(this.trigger.dataset.chartSettings);
                payload.settings = json.settings;
                this.trigger.dataset.chartSettings = JSON.stringify(payload);
                document.dispatchEvent(new CustomEvent('chart-settings:saved', { detail: { device: this.device, settings: json.settings } }));
                this.$dispatch('close-modal', 'chart-settings');
            } catch (error) {
                this.errors = ['Server tidak dapat dihubungi. Coba lagi.'];
            } finally {
                this.busy = false;
            }
        },
    });
</script>

<div x-data="chartSettingsForm()" @open-chart-settings.window="open($event.detail)">
    <x-modal name="chart-settings" maxWidth="lg" focusable>
        <form @submit.prevent="save()" class="divide-y divide-zinc-200">
            <div class="px-5 py-3">
                <h2 class="text-base font-semibold text-zinc-900">Atur grafik</h2>
                <p class="text-xs text-zinc-500" x-text="name"></p>
            </div>

            <div class="space-y-5 px-5 py-4">
                <template x-if="errors.length">
                    <div class="notice-err"><template x-for="e in errors"><p x-text="e"></p></template></div>
                </template>

                <div>
                    <p class="label">Rentang waktu Tren</p>
                    <div class="mt-1.5 inline-flex overflow-hidden rounded border border-zinc-300 text-sm">
                        <template x-for="w in windows" :key="w">
                            <button type="button" class="px-3 py-1" :class="form.window === w ? 'bg-azra-500 text-white' : 'bg-white text-zinc-600 hover:bg-azra-50'" @click="form.window = w" x-text="w + ' menit'"></button>
                        </template>
                    </div>
                    <p class="hint">Berlaku untuk grafik Tren di Dashboard.</p>
                </div>

                <div>
                    <p class="label">Sumbu Y</p>
                    <div class="mt-1.5 flex flex-wrap items-center gap-4 text-sm text-zinc-700">
                        <label class="inline-flex items-center gap-1.5"><input type="radio" value="auto" x-model="form.y_mode" class="text-azra-500 focus:ring-azra-500"> Otomatis</label>
                        <label class="inline-flex items-center gap-1.5"><input type="radio" value="fixed" x-model="form.y_mode" class="text-azra-500 focus:ring-azra-500"> Tetap</label>
                    </div>
                    <div x-show="form.y_mode === 'fixed'" class="mt-2 grid grid-cols-2 gap-3">
                        <label class="text-xs text-zinc-500">Minimum<input type="number" step="any" x-model="form.y_min" class="field mt-1"></label>
                        <label class="text-xs text-zinc-500">Maksimum<input type="number" step="any" x-model="form.y_max" class="field mt-1"></label>
                    </div>
                </div>

                <label class="flex items-center gap-2 text-sm text-zinc-700">
                    <input type="checkbox" x-model="form.show_limits" class="rounded border-zinc-300 text-azra-500 focus:ring-azra-500">
                    Tampilkan garis batas ALARM
                </label>

                <div>
                    <p class="label">Sensor yang ditampilkan</p>
                    <ul class="mt-1.5 divide-y divide-zinc-100 rounded border border-zinc-200">
                        <template x-for="sensor in sensors" :key="sensor.key">
                            <li class="flex items-center justify-between gap-3 px-3 py-1.5">
                                <label class="flex min-w-0 items-center gap-2 text-sm text-zinc-700">
                                    <input type="checkbox" :checked="isShown(sensor.key)" @change="toggle(sensor.key)" class="rounded border-zinc-300 text-azra-500 focus:ring-azra-500">
                                    <span class="truncate" x-text="sensor.label"></span>
                                </label>
                                <label class="flex items-center gap-1.5 text-xs text-zinc-500">Warna
                                    <input type="color" x-model="form.colors[sensor.key]" class="h-7 w-10 cursor-pointer rounded border border-zinc-300 bg-white p-0.5">
                                </label>
                            </li>
                        </template>
                    </ul>
                    <p class="hint">Sensor baru selalu tampil sampai disembunyikan di sini.</p>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 bg-zinc-50 px-5 py-3">
                <button type="button" class="btn-secondary" @click="reset()" :disabled="busy">Kembalikan bawaan</button>
                <div class="flex gap-2">
                    <button type="button" class="btn-secondary" @click="$dispatch('close-modal', 'chart-settings')">Batal</button>
                    <button type="submit" class="btn-primary" :disabled="busy">Simpan</button>
                </div>
            </div>
        </form>
    </x-modal>
</div>
