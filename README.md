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
Laravel Reverb (WebSocket, port 8080)  ──►  Dashboard di browser
```

- Papan hanya membaca sensor dan mengirim angka mentah ke topik `rsazra/devices/<id>/reading`. Semua keputusan (alarm, gangguan sensor, offline) dibuat di server.
- Papan baru masuk ke "lobby" broker dulu (`rsazra/lobby/...`), lalu didaftarkan dari website. Setelah didaftarkan, papan mendapat akun broker sendiri.
- `php artisan usb:watch` menjalankan USB agent di PC ini supaya papan yang dicolok lewat USB bisa langsung dipasang firmware dan diatur dari website.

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

6. Siapkan USB agent (sekali):

   ```sh
   cd usb-agent
   python -m venv .venv
   .venv\Scripts\python.exe -m pip install -r requirements.txt
   ```

## Menjalankan (4 terminal)

Jalankan masing-masing di terminal sendiri, dari root repositori:

```sh
php artisan serve --host=0.0.0.0 --port=8000
php artisan reverb:start
php artisan mqtt:listen
php artisan usb:watch
```

- `--host=0.0.0.0` wajib supaya website bisa dibuka dari perangkat lain di jaringan yang sama.
- `mqtt:listen` berjalan terus; **restart setelah ada perubahan kode**.
- `usb:watch` otomatis memakai `usb-agent/.venv`. Kalau agent ada di tempat lain, isi `USB_AGENT_DIR` atau `USB_AGENT_COMMAND` di `.env`.

## Mendaftarkan perangkat baru

**Lewat "Pasang via USB" (disarankan):**

1. Pastikan `usb:watch` berjalan, lalu colok papan ESP32 ke PC server.
2. Buka halaman **Pasang via USB**. Papan muncul di daftar port.
3. Klik **Pasang**: firmware dipasang dan papan diberi Wi-Fi + alamat server sesuai **Pengaturan sistem**.
4. Papan menyala dan muncul di halaman **Perangkat** bagian "Perangkat baru menunggu".
5. Klik **Daftarkan**, isi nama perangkat dan sensornya, simpan.

**Lewat portal Wi-Fi:** kalau papan belum punya Wi-Fi, ia membuka hotspot `AZRA-SETUP` (alamat `192.168.4.1`). Isi Wi-Fi dan alamat server, lalu daftarkan dari halaman Perangkat seperti di atas.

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
