# IoT RS Azra — Pemantauan Suhu Ruang Server

Sistem pemantauan suhu (dan sensor lain) untuk ruang server RS Azra. Papan ESP32 membaca sensor lalu mengirim nilainya ke server lewat MQTT. Website Laravel ini yang menentukan kondisi tiap perangkat (NORMAL / ALARM / SENSOR_FAULT) berdasarkan batas yang diatur per perangkat, menyimpan riwayat, dan memperbarui dashboard secara langsung.

Repositori ini berisi tiga bagian sekaligus:

- **Website** (Laravel) — di root repositori
- **Firmware ESP32** (PlatformIO) — folder `firmware/`
- **USB agent** (Python) — folder `usb-agent/`, untuk fitur "Pasang via USB"

## Arsitektur

```
ESP32 + sensor
   │  MQTT (port 1883)
   ▼
Mosquitto (broker, di PC server)
   │
   ▼
php artisan mqtt:listen  ──►  PostgreSQL
   │
   ▼
Website (port 8001): GET /live tiap 3 detik  ──►  Dashboard di browser
```

- Papan hanya membaca sensor dan mengirim angka mentah ke topik `rsazra/devices/<id>/reading`. Semua keputusan (alarm, gangguan sensor, offline) dibuat di server.
- Papan baru masuk ke "lobby" broker dulu (`rsazra/lobby/...`), lalu didaftarkan dari website. Setelah didaftarkan, papan mendapat akun broker sendiri.
- Tidak ada WebSocket/Reverb dan tidak ada port tambahan: halaman yang terbuka menanyakan perubahan terbaru ke `GET /live` (JSON kecil) lewat port website biasa, tiap 3 detik (15 detik kalau tab tidak terlihat). `mqtt:listen` mencatat setiap perubahan di tabel `live_updates`.
- Halaman **Pasang via USB** memasang papan langsung dari browser admin (Chrome/Edge, Web Serial) di PC tempat papan dicolok, tanpa program tambahan.
- `php artisan usb:watch` adalah cara lain: USB agent di PC website yang memasang firmware dan mengatur papan yang dicolok ke PC itu.

## Struktur folder

```
app/, config/, database/, resources/, routes/, tests/   Website Laravel
firmware/                Proyek PlatformIO untuk ESP32
  src/main.cpp           Kode firmware
  platformio.ini         Konfigurasi build (env esp32dev dan generic)
  secrets.ini            Wi-Fi / server / password lobby lokal (TIDAK di-commit)
  tools/build-generic.ps1  Build firmware generik untuk "Pasang via USB"
  legacy/                Firmware lama (arsip, tidak dipakai)
usb-agent/               Program agent USB (Python)
  azra_agent.py          Agent utama
  build-exe.ps1          Build agent jadi .exe untuk PC lain
  tests/                 Unit test agent
```

## Kebutuhan

- **Laragon** (PHP 8.3+ dan PostgreSQL), Composer
- **Node.js** dan npm
- **Mosquitto** (broker MQTT) dengan plugin dynamic-security
- **PlatformIO** (untuk build firmware) — esptool bawaan PlatformIO juga dipakai USB agent
- **Python 3.10+** (untuk USB agent)

## Setup pertama kali

1. Salin `.env.example` jadi `.env`, lalu isi koneksi database, akun admin Mosquitto (`MQTT_*`), dan `MQTT_LOBBY_PASSWORD`.
2. Buat database `iot_management` dan database terpisah `iot_management_test` untuk test.
3. Pasang dependensi dan build tampilan:

   ```sh
   composer install
   npm install
   npm run build
   php artisan key:generate
   php artisan migrate
   ```

4. Siapkan akun dan hak akses di broker (sekali, ulangi kalau broker di-reset):

   ```sh
   php artisan mqtt:setup
   ```

5. Buat akun Admin pertama (password diminta lewat prompt tersembunyi), atau daftar lewat `/register` saat tabel user masih kosong:

   ```sh
   php artisan iot:bootstrap-admin admin
   ```

   Cara lain untuk database **baru**: isi `SEED_ADMIN_PASSWORD` di `.env` (atau biarkan kosong untuk prompt), lalu jalankan `php artisan migrate --seed` (atau `php artisan db:seed` setelah migrate). Seeder dilewati kalau sudah ada akun Admin. Jangan jalankan di database live tanpa backup. Hapus lagi `SEED_ADMIN_PASSWORD` dari `.env` setelah selesai.

6. Siapkan USB agent (sekali):

   ```sh
   cd usb-agent
   python -m venv .venv
   .venv\Scripts\python.exe -m pip install -r requirements.txt
   ```

## Menjalankan

### Cara cepat: satu jendela

Double-click `start.bat` di root repositori, atau jalankan:

```sh
composer dev
```

Ketiga proses (`web`, `mqtt`, `usb`) berjalan di satu jendela, dengan awalan nama berwarna di setiap baris.

- Sebelum mulai, skrip memeriksa Laragon, PostgreSQL (port `DB_PORT` di `.env`, sekarang 5433) dan broker MQTT. Kalau ada yang mati, muncul peringatan dan pertanyaan "Tetap lanjut?".
- Kalau port website (8001) sudah dipakai, skrip berhenti: berarti server sudah berjalan di jendela lain.
- **Ctrl+C** menghentikan semuanya. Di `start.bat`, jawab `Y` kalau muncul "Terminate batch job".
- `mqtt:listen` **restart otomatis** kalau ada file berubah di `app/`, `config/`, `routes/`, `bootstrap/`, `database/` atau `.env`. Untuk restart manual, ketik `rs` lalu Enter.
- `mqtt:listen` juga dijalankan lagi otomatis kalau berhenti karena error.
- Pilihan tambahan: `--port=8002` (port website lain), `--no-usb` (tanpa `usb:watch`), `--vite` (ikut jalankan `npm run dev`), `--yes` (tanpa pertanyaan). Contoh: `start.bat --no-usb` atau `composer dev -- --vite`.

### Cara manual: 3 terminal

Perintah satu per satu tetap bisa dipakai. Jalankan masing-masing di terminal sendiri, dari root repositori:

```sh
php artisan serve --host=0.0.0.0 --port=8001
php artisan mqtt:listen
php artisan usb:watch
```

- `--host=0.0.0.0` wajib supaya website bisa dibuka dari perangkat lain di jaringan yang sama.
- Cara manual: `mqtt:listen` **harus di-restart sendiri setelah ada perubahan kode**.
- `usb:watch` otomatis memakai `usb-agent/.venv`. Kalau agent ada di tempat lain, isi `USB_AGENT_DIR` atau `USB_AGENT_COMMAND` di `.env`.

## Mendaftarkan perangkat baru

**Lewat "Pasang via USB" (disarankan):**

1. Pasang sensor ke papan ESP32, colok papan ke PC Anda, lalu buka halaman **Pasang via USB** di Chrome atau Edge di PC itu sebagai admin.
2. Klik **Hubungkan ESP** dan pilih port-nya. Kalau website dibuka lewat `http://` selain `localhost`, browser perlu satu pengaturan dulu (sekali per PC); halamannya menunjukkan langkahnya.
3. Isi nama dan lokasi, lalu klik **Pasang & daftarkan**: firmware ditulis, papan diberi Wi-Fi + alamat server sesuai **Pengaturan sistem**, lalu terdaftar otomatis.
4. Dengan **Pasang saja**, papan menunggu di halaman **Perangkat** bagian "Perangkat baru menunggu".
5. Klik **Daftarkan** di sana, isi nama perangkat, lalu **Daftarkan**. Sensor DS18B20 dan AM2301/DHT22 sudah terisi otomatis dari laporan papan (lihat di bawah); detail teknis ada di bagian **Lanjutan**.

**Lewat portal Wi-Fi:** kalau papan belum punya Wi-Fi, ia membuka hotspot `AZRA-SETUP` (alamat `192.168.4.1`). Isi Wi-Fi dan alamat server, lalu daftarkan dari halaman Perangkat seperti di atas.

### Deteksi sensor otomatis (firmware 2.4.0)

Papan melaporkan sendiri sensor yang terpasang (saat menyala dan tiap 30 detik), dan formulir mengisinya otomatis:

| Sensor | Pin | Kabel | Hasil di formulir |
| --- | --- | --- | --- |
| DS18B20 (One-Wire) | GPIO4 (pin One-Wire bawaan; bisa diubah di Lanjutan) | merah 3.3 V, hitam GND, kuning DATA, pull-up 4.7 kΩ DATA–3.3 V | "Suhu N" per sensor |
| AM2301 / DHT21 / DHT22 | dicari di **GPIO25, GPIO26, GPIO27** | merah 3.3 V, hitam GND, kuning DATA ke salah satu pin itu, pull-up 4.7 kΩ (10 kΩ juga bisa) DATA–3.3 V | "Suhu N" + "Kelembapan N" |

- Pin pencarian DHT sengaja sedikit dan aman: bukan pin strapping (0/2/5/12/15), bukan pin flash (6–11), bukan pin input-saja (34–39), bukan pin One-Wire. Pin yang sedang dipakai sensor analog/digital tidak diperiksa. Pencarian sebentar menarik pin ke LOW (±1 ms), jadi biarkan GPIO25–27 untuk sensor DHT.
- Sensor analog dan digital (on/off) tidak bisa dideteksi; tambahkan manual di **Lanjutan**.
- **Deteksi ulang** menunggu laporan berikutnya dari papan (paling lama ±30 detik). Sensor yang sudah diatur tetapi tidak dilaporkan lagi dihapus dari formulir (dengan catatan), sensor baru ditambahkan.
- Papan dengan firmware lebih lama dari 2.4.0 hanya melaporkan DS18B20.

## Build dan publish firmware

Firmware generik (tanpa Wi-Fi/password di dalamnya) dipakai oleh fitur "Pasang via USB":

```sh
powershell -ExecutionPolicy Bypass -File firmware\tools\build-generic.ps1
php artisan firmware:publish "firmware\.pio\build\generic\azra-esp32-generic.bin" --fw=<versi>
```

Untuk memperbarui papan yang sudah terdaftar tanpa menghapus pendaftarannya, upload langsung dari folder `firmware`:

```sh
cd firmware
pio run -t upload
```

## Test

```sh
php artisan test
usb-agent\.venv\Scripts\python.exe -m unittest discover -s usb-agent\tests
```

Test website selalu memakai database `iot_management_test` (diatur di `phpunit.xml`) dan menolak berjalan di database yang namanya tidak berakhiran `_test`, karena test mengosongkan database.

## Akun dan peran

Semua halaman butuh login. Peran: `admin`, `operator`, dan `viewer`. Admin bisa membuat akun dan mengubah peran di halaman **Pengguna**; Admin terakhir tidak bisa diturunkan. Ubah peran lewat terminal:

```sh
php artisan iot:user-role nama-user admin
```

## Catatan

- Laptop/PC server dan papan ESP32 harus berada di **jaringan Wi-Fi/hotspot yang sama**. Wi-Fi untuk papan baru diatur di **Pengaturan sistem**.
- Alamat broker boleh berupa nama `.local` (mDNS), jadi perubahan IP laptop tidak masalah.
- Jangan pernah commit `.env`, `firmware/secrets.ini`, file `agent*.json`, atau file backup database (`*.dump`).
- Tahan tombol BOOT 10 detik untuk reset pabrik papan.
