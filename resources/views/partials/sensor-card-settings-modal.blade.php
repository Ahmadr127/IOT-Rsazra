{{-- "Atur tampilan kartu": one dialog per page (layouts/app, admins only),
     opened by the gear button on a gauge or chart card (components/sensor/widget):
       <button data-card-settings="{...}" onclick="window.dispatchEvent(new CustomEvent('open-card-settings', { detail: this }))">
     Sets that card's own look: its scale (Otomatis from the ALARM limits, or
     Tetap with min/max) and, for a small chart, the dashed ALARM lines. Not
     the ALARM limits themselves, not the Riwayat "Atur grafik" settings.
     After saving, the cards are drawn anew by the server through
     live-refresh (window.liveRefreshNow), without reloading the page. The
     server checks the permission again (charts.manage). --}}
<script>
    window.cardSettingsForm = () => ({
        label: '',
        name: '',
        display: '',
        unit: '',
        auto: [null, null],
        url: '',
        form: { y_mode: 'auto', y_min: '', y_max: '', show_limits: true },
        errors: [],
        busy: false,

        open(trigger) {
            const data = JSON.parse(trigger.dataset.cardSettings);
            const s = data.settings;
            this.label = data.label;
            this.name = data.name;
            this.display = data.display;
            this.unit = data.unit ?? '';
            this.auto = data.auto ?? [null, null];
            this.url = data.url;
            this.form = { y_mode: s.y_mode, y_min: s.y_min ?? '', y_max: s.y_max ?? '', show_limits: s.show_limits };
            this.errors = [];
            this.$dispatch('open-modal', 'card-settings');
        },

        autoText() {
            const [a, b] = this.auto;
            if (a === null || b === null) return '';
            const n = (v) => String(Number(Number(v).toFixed(3)));
            return n(a) + ' – ' + n(b) + (this.unit ? ' ' + this.unit : '');
        },

        save() {
            if (this.form.y_mode === 'fixed') {
                const min = parseFloat(this.form.y_min), max = parseFloat(this.form.y_max);
                if (!Number.isFinite(min) || !Number.isFinite(max)) { this.errors = ['Isi nilai minimum dan maksimum skala.']; return; }
                if (min >= max) { this.errors = ['Nilai maksimum skala harus lebih besar dari minimum.']; return; }
            }
            const fixed = this.form.y_mode === 'fixed';
            this.send('PUT', {
                y_mode: this.form.y_mode,
                y_min: fixed ? this.form.y_min : null,
                y_max: fixed ? this.form.y_max : null,
                show_limits: !!this.form.show_limits,
            });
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
                if (response.status === 403) { this.errors = ['Hanya admin yang dapat mengubah tampilan kartu.']; return; }
                if (response.status === 404) { this.errors = ['Sensor ini sudah tidak ada atau tampilannya tidak bisa diatur. Muat ulang halaman.']; return; }
                if (response.status === 419) { this.errors = ['Sesi berakhir. Muat ulang halaman lalu coba lagi.']; return; }
                if (!response.ok) { this.errors = ['Gagal menyimpan (kode ' + response.status + ').']; return; }
                this.$dispatch('close-modal', 'card-settings');
                // Draw the card anew from the server, without a full reload.
                if (window.liveRefreshNow) window.liveRefreshNow();
                else window.location.reload();
            } catch (error) {
                this.errors = ['Server tidak dapat dihubungi. Coba lagi.'];
            } finally {
                this.busy = false;
            }
        },
    });
</script>

<div x-data="cardSettingsForm()" @open-card-settings.window="open($event.detail)">
    <x-modal name="card-settings" maxWidth="md" focusable>
        <form @submit.prevent="save()" class="divide-y divide-zinc-200">
            <div class="px-5 py-3">
                <h2 class="text-base font-semibold text-zinc-900">Atur tampilan kartu — <span x-text="label"></span></h2>
                <p class="text-xs text-zinc-500" x-text="name"></p>
            </div>

            <div class="space-y-5 px-5 py-4">
                <template x-if="errors.length">
                    <div class="notice-err"><template x-for="e in errors"><p x-text="e"></p></template></div>
                </template>

                <div>
                    <p class="label" x-text="display === 'gauge' ? 'Skala gauge' : 'Skala grafik (sumbu Y)'"></p>
                    <div class="mt-1.5 flex flex-wrap items-center gap-4 text-sm text-zinc-700">
                        <label class="inline-flex items-center gap-1.5"><input type="radio" value="auto" x-model="form.y_mode" class="text-azra-500 focus:ring-azra-500"> Otomatis</label>
                        <label class="inline-flex items-center gap-1.5"><input type="radio" value="fixed" x-model="form.y_mode" class="text-azra-500 focus:ring-azra-500"> Tetap</label>
                    </div>
                    <p class="hint" x-show="form.y_mode === 'auto'">
                        Mengikuti batas ALARM sensor<span x-show="autoText()">: <span class="font-mono" x-text="autoText()"></span></span><span x-show="display === 'chart'">, sama untuk semua kartu jenis sensor ini dan melebar bila ada nilai di luarnya</span>.
                    </p>
                    <div x-show="form.y_mode === 'fixed'" class="mt-2 grid grid-cols-2 gap-3">
                        <label class="text-xs text-zinc-500">Minimum<input type="number" step="any" x-model="form.y_min" class="field mt-1"></label>
                        <label class="text-xs text-zinc-500">Maksimum<input type="number" step="any" x-model="form.y_max" class="field mt-1"></label>
                    </div>
                    <p class="hint" x-show="form.y_mode === 'fixed' && display === 'gauge'">Zona warna tetap mengikuti batas ALARM.</p>
                    <p class="hint" x-show="form.y_mode === 'fixed' && display === 'chart'">Nilai di luar rentang ini terpotong di tepi grafik.</p>
                </div>

                <label x-show="display === 'chart'" class="flex items-center gap-2 text-sm text-zinc-700">
                    <input type="checkbox" x-model="form.show_limits" class="rounded border-zinc-300 text-azra-500 focus:ring-azra-500">
                    Garis batas ALARM
                </label>

                <p class="text-xs text-zinc-500">Hanya mengubah tampilan kartu ini. Batas ALARM diatur di jenis sensor atau di pengaturan perangkat.</p>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 bg-zinc-50 px-5 py-3">
                <button type="button" class="btn-secondary" @click="reset()" :disabled="busy">Kembalikan bawaan</button>
                <div class="flex gap-2">
                    <button type="button" class="btn-secondary" @click="$dispatch('close-modal', 'card-settings')">Batal</button>
                    <button type="submit" class="btn-primary" :disabled="busy">Simpan</button>
                </div>
            </div>
        </form>
    </x-modal>
</div>
