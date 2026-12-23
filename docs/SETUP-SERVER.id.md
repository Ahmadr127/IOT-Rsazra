# Panduan setup server (Ubuntu)

English: [SETUP-SERVER.md](SETUP-SERVER.md)

Panduan ini memasang sistem RS Azra IoT di server Linux (Ubuntu), langkah demi langkah.
Diasumsikan repositori berada di `/var/www/html/IOT-Rsazra`.

Nilai yang ditulis seperti `YOUR_...` adalah placeholder. Ganti dengan nilai Anda sendiri.
Jangan pernah menaruh password atau token asli di git.

---

## 0. Apa yang berjalan di mana

```
ESP32 boards ──MQTT 1883──▶ Mosquitto (broker) ──▶ php artisan mqtt:listen ──▶ PostgreSQL
                                                                                 │
Browser ──HTTP 8001──▶ php artisan serve (website) ◀───────────────────────────────┘
```

Server hanya menjalankan tiga hal sebagai service:

| Proses | Perintah | Tugas |
|---|---|---|
| Broker | Mosquitto | Menerima MQTT dari papan (port 1883) |
| Website | `php artisan serve --host=0.0.0.0 --port=8001` | Halaman web |
| Listener | `php artisan mqtt:listen` | Menerima data sensor, menentukan NORMAL / ALARM / OFFLINE, membuat ringkasan per jam |

*Pasang via USB* tidak butuh proses tambahan: browser admin sendiri (Chrome atau Edge) yang mem-flash papan yang dicolok ke PC itu, lihat [bagian 10](#10-flash-pertama-papan-baru). `php artisan usb:watch` hanya untuk development. Perintah ini berjalan di laptop developer, bukan di server.

Port yang perlu dibuka di firewall: **8001** (website) dan **1883** (MQTT untuk papan).

---

## 1. Prasyarat

Target yang sudah diuji: **Ubuntu 24.04**. Ubuntu 22.04 membawa PHP 8.1, yang terlalu lama (aplikasi butuh PHP **8.3+**); di sana Anda perlu PPA `ppa:ondrej/php` terlebih dahulu.

### 1.1 Tool dasar, PHP, Composer, PostgreSQL

```bash
sudo apt update
sudo apt install -y git unzip curl \
  php8.3-cli php8.3-pgsql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-bcmath php8.3-intl \
  composer postgresql
php -v          # must say 8.3 or newer
composer -V
```

### 1.2 Node.js (hanya untuk build CSS/JS)

Disarankan Node 20 atau lebih baru (Vite 6). Salah satu caranya, lewat NodeSource:

```bash
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
sudo apt install -y nodejs
node -v
```

### 1.3 Mosquitto 2.x dengan plugin dynamic-security

Proyek ini dikembangkan dengan Mosquitto **2.1** dan juga berjalan dengan paket bawaan Ubuntu 2.0.x (server produksi memakai 2.0.22). PPA resmi Mosquitto memberi versi yang lebih baru:

```bash
sudo add-apt-repository -y ppa:mosquitto-dev/mosquitto-ppa
sudo apt update
sudo apt install -y mosquitto mosquitto-clients
mosquitto -h | head -1          # shows the version
```

Cari file plugin dynamic-security (path-nya dibutuhkan di bawah):

```bash
dpkg -L mosquitto | grep dynamic_security
# usually: /usr/lib/x86_64-linux-gnu/mosquitto_dynamic_security.so
```

Buat akun **admin** broker. Website memakainya untuk mendengarkan semua perangkat dan membuat satu login per papan. Perintah ini akan menanyakan password: pilih password acak yang panjang dan catat, password ini masuk ke `.env` sebagai `MQTT_PASSWORD`.

```bash
sudo mosquitto_ctrl dynsec init /var/lib/mosquitto/dynamic-security.json YOUR_BROKER_ADMIN_USER
sudo chown mosquitto:mosquitto /var/lib/mosquitto/dynamic-security.json
sudo chmod 600 /var/lib/mosquitto/dynamic-security.json
```

File ini harus dimiliki user `mosquitto`. Jika Mosquitto tidak bisa membacanya, Mosquitto justru mulai dengan config baru hasil generate (password admin acak di `dynamic-security.json.pw`) dan semua login ditolak.

Simpan di `/var/lib/mosquitto/`, **bukan** di `/etc/mosquitto/`. Mosquitto menyimpan setiap perubahan (login tiap papan, password lobby, role) dengan menulis file baru di sebelahnya lalu me-rename-nya, jadi foldernya sendiri harus bisa ditulis oleh `mosquitto`. `/etc/mosquitto` tidak bisa: log akan menampilkan `Error saving Dynamic security plugin config: File is not writable`, perubahan hanya ada di memori, dan semua login papan hilang saat Mosquitto restart.

Buat `/etc/mosquitto/conf.d/iot-rsazra.conf`:

```
listener 1883 0.0.0.0
allow_anonymous false
plugin /usr/lib/x86_64-linux-gnu/mosquitto_dynamic_security.so
plugin_opt_config_file /var/lib/mosquitto/dynamic-security.json
```

(Gunakan path plugin yang dicetak oleh `dpkg -L`.)

Jalankan dan uji login admin:

```bash
sudo systemctl enable --now mosquitto
sudo systemctl restart mosquitto
mosquitto_sub -h 127.0.0.1 -p 1883 -u YOUR_BROKER_ADMIN_USER -P 'YOUR_BROKER_ADMIN_PASSWORD' -t setup/check -W 3
```

`Timed out` = **bagus** (berhasil login dan menunggu 3 detik). `not authorised` atau `Connection refused` = ada yang salah, lihat [Troubleshooting](#11-troubleshooting).

### 1.4 Firewall

```bash
sudo ufw allow 8001/tcp     # website
sudo ufw allow 1883/tcp     # MQTT for the ESP32 boards
```

---

## 2. Ambil kode

Pilih user Linux yang akan memiliki folder **dan** menjalankan service. Contoh memakai `YOUR_USER` (lihat dengan `whoami`). Memakai satu user untuk semuanya menghindari masalah izin file.

```bash
sudo mkdir -p /var/www/html
sudo chown YOUR_USER:YOUR_USER /var/www/html
cd /var/www/html
git clone https://github.com/Ahmadr127/IOT-Rsazra.git
cd IOT-Rsazra
```

Update berikutnya: `git pull` (lihat [bagian 8](#8-update-setelah-git-pull)).

---

## 3. Database

```bash
sudo -u postgres psql -c "CREATE USER YOUR_DB_USER WITH PASSWORD 'YOUR_DB_PASSWORD';"
sudo -u postgres psql -c "CREATE DATABASE iot_management OWNER YOUR_DB_USER;"
```

**Jangan** menjalankan test suite (`php artisan test`) di server terhadap database ini. Test memakai database terpisah bernama `iot_management_test`.

---

## 4. File `.env`

```bash
cp .env.example .env
nano .env
```

Isi nilai-nilai berikut. Yang tidak tercantum boleh dibiarkan seperti di `.env.example`.

| Key | Isi dengan |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` (true menampilkan detail error ke pengunjung) |
| `APP_KEY` | Biarkan kosong; diisi oleh `php artisan key:generate` di langkah 5 |
| `APP_URL` | Alamat yang diketik orang di browser, mis. `http://YOUR_SERVER_IP:8001` |
| `APP_DISPLAY_TIMEZONE` | `Asia/Jakarta` (cadangan; tiap browser menampilkan zona waktunya sendiri) |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `5432` |
| `DB_DATABASE` | `iot_management` |
| `DB_USERNAME` / `DB_PASSWORD` | User dari langkah 3 |
| `DB_TIMEZONE` | Tetap `UTC` |
| `MQTT_HOST` / `MQTT_PORT` | `127.0.0.1` / `1883` (Mosquitto berjalan di server yang sama) |
| `MQTT_USERNAME` / `MQTT_PASSWORD` | Akun **admin** broker dari langkah 1.3 |
| `MQTT_PUBLIC_HOST` | Alamat yang dipakai **papan ESP32** untuk menjangkau server ini: IP LAN-nya (beri server IP tetap). Hanya nilai awal; bisa diubah nanti di halaman *Pengaturan sistem* |
| `MQTT_LOBBY_PASSWORD` | Password acak panjang pilihan Anda. Papan baru memakainya untuk memperkenalkan diri. Lihat catatan di bawah |

Biarkan baris `USB_AGENT_*` tetap dikomentari di server. Baris itu hanya untuk `usb:watch` di laptop developer.

**Tentang `MQTT_LOBBY_PASSWORD`:**
- Setiap papan baru butuh password ini agar muncul di website. Cara memasukkannya ke papan dijelaskan di [bagian 10](#10-flash-pertama-papan-baru).
- Papan yang di-flash dengan PlatformIO (environment `esp32dev`) mengambilnya dari `lobby_password` di `firmware/secrets.ini`. Nilai itu **harus sama** dengan `MQTT_LOBBY_PASSWORD`, kalau tidak papan tersebut tidak akan pernah muncul.
- Jika Anda mengubahnya nanti, jalankan `php artisan mqtt:setup` lagi.

**Tentang `SEED_ADMIN_USERNAME` / `SEED_ADMIN_PASSWORD`:** baris ini masih ada di `.env.example`, tetapi seeder saat ini **tidak** membacanya (lihat langkah 5). Boleh dihapus.

Lindungi file: `chmod 600 .env`

---

## 5. Instal dan inisialisasi aplikasi

Jalankan di dalam `/var/www/html/IOT-Rsazra`:

```bash
composer install --no-dev --optimize-autoloader
php artisan key:generate
npm ci
npm run build
php artisan migrate --force
php artisan db:seed --force
php artisan mqtt:setup
```

Fungsi tiap langkah:

- `key:generate` mengisi `APP_KEY` di `.env`. Jalankan **sekali saja**. Menjalankannya lagi membuat semua orang logout dan membuat nilai terenkripsi yang tersimpan (mis. password Wi-Fi di *Pengaturan sistem*) tidak terbaca.
- `npm run build` membangun CSS/JS ke `public/build`.
- `migrate --force` membuat tabel (termasuk jenis sensor).
- `db:seed --force` membuat akun admin pertama dengan username `admin` dan **password default yang tertulis di `database/seeders/DatabaseSeeder.php`**. Tidak melakukan apa-apa jika admin sudah ada.
- `mqtt:setup` butuh Mosquitto berjalan. Perintah ini memberi izin ke akun broker milik website, membuat akun `lobby` untuk papan baru, dan mengirim ulang izin serta pengaturan ke perangkat yang sudah ada. Aman dijalankan ulang kapan saja.

**Segera ganti password admin.** Login lalu ganti di halaman profil, atau atur dari terminal (menanyakan password baru dua kali):

```bash
php artisan iot:bootstrap-admin admin
```

Perintah ini juga membuat atau me-reset akun admin jika Anda terkunci.

---

## 6. Publish firmware (sekali per rilis firmware)

File firmware siap pakai sudah di-commit di repo pada `firmware/releases/`. Publish ke website:

```bash
php artisan firmware:publish "firmware/releases/azra-esp32-generic-2.5.2.bin" --fw=2.5.2
```

- Lakukan sekali sekarang, dan lagi **hanya ketika ada file .bin firmware baru** di `firmware/releases/` (pakai nama file dan versi yang baru).
- Perintah ini menolak file yang berisi password lobby, broker, atau Wi-Fi. Hanya build "generic" yang diterima.
- File disalin ke `storage/app/private/firmware/`. *Pasang via USB* mengunduh firmware dari sini.

---

## 7. Jalankan service

Mosquitto sudah menjadi service (langkah 1.3). Buat dua file berikut, ganti `YOUR_USER`.

`/etc/systemd/system/iot-web.service`

```ini
[Unit]
Description=IoT RS Azra website (port 8001)
After=network.target postgresql.service

[Service]
User=YOUR_USER
WorkingDirectory=/var/www/html/IOT-Rsazra
ExecStart=/usr/bin/php artisan serve --host=0.0.0.0 --port=8001
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

`/etc/systemd/system/iot-mqtt.service`

```ini
[Unit]
Description=IoT RS Azra MQTT listener
After=network.target postgresql.service mosquitto.service

[Service]
User=YOUR_USER
WorkingDirectory=/var/www/html/IOT-Rsazra
ExecStart=/usr/bin/php artisan mqtt:listen
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

Aktifkan dan jalankan:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now iot-web iot-mqtt
systemctl status mosquitto iot-web iot-mqtt
```

Log: `journalctl -u iot-mqtt -f` (sama untuk yang lain) dan `storage/logs/laravel-*.log`.

Buka `http://YOUR_SERVER_IP:8001` lalu login.

> `php artisan serve` cukup untuk jaringan internal. Untuk beban lebih berat, nginx + php-fpm adalah pilihan jangka panjang yang lebih baik; setup itu tidak dibahas di sini.

---

## 8. Update setelah `git pull`

```bash
cd /var/www/html/IOT-Rsazra
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
sudo systemctl restart iot-web iot-mqtt
```

- **Selalu restart `iot-mqtt` setelah perubahan kode apa pun.** Listener menyimpan kode lama di memori sampai di-restart. Listener yang basi adalah penyebab paling umum "tidak jalan setelah update" (misalnya papan tidak muncul untuk didaftarkan).
- Jika pull menambahkan file firmware baru di `firmware/releases/`, publish (langkah 6).
- Minta browser reload dengan **Ctrl+F5** setelah perubahan CSS/JS.

---

## 9. Pemakaian pertama di website

### 9.1 Pengaturan sistem

Buka **Pengaturan sistem**:

- **Alamat server (broker MQTT)**: alamat yang dipakai papan untuk menjangkau server ini, yaitu IP LAN server (sama konsepnya dengan `MQTT_PUBLIC_HOST`). Port **1883**.
- **Wi-Fi untuk perangkat baru**: SSID dan password Wi-Fi yang akan dipakai papan. Wi-Fi ini harus bisa menjangkau server di port 1883. (Sebagian Wi-Fi kantor memblokir lalu lintas antarperangkat; dalam kasus itu papan tidak bisa menjangkau server.)

*Pasang via USB* menulis nilai-nilai ini ke papan saat memasangnya. Mengubahnya nanti tidak mengubah papan yang sudah terpasang. Papan yang di-flash manual mendapat nilai ini dari portal setup, perintah serial, atau `secrets.ini` (bagian 10).

### 9.2 Papan baru

Papan baru dipasang dari PC dengan kabel USB, lihat [bagian 10](#10-flash-pertama-papan-baru).

---

## 10. Flash pertama papan baru

Papan ESP32 baru butuh tiga hal: firmware, pengaturan koneksinya (Wi-Fi, alamat server, port, password lobby), dan pendaftaran di website.

**Pasang via USB** mengerjakan ketiganya dari website. Syaratnya: firmware sudah dipublish (bagian 6) dan *Pengaturan sistem* sudah diisi (9.1):

1. Pasang minimal satu sensor ke papan, lalu colok papan ke PC Anda. Di PC itu, buka **Pasang via USB** di Chrome atau Edge sebagai **admin** (browser menulis password Wi-Fi dan lobby ke papan, jadi role lain tidak bisa memakainya).
2. Sekali per PC, selama website masih `http://` biasa: browser hanya membuka port USB untuk alamat yang ditandai aman. Buka `chrome://flags/#unsafely-treat-insecure-origin-as-secure` (Edge: `edge://flags/...`), isi alamat website, misalnya `http://YOUR_SERVER_IP:8001`, pilih **Enabled**, lalu klik **Relaunch**. Halamannya menampilkan langkah ini dengan alamat yang benar.
3. Klik **Hubungkan ESP**, pilih port-nya, isi nama dan lokasi, lalu klik **Pasang & daftarkan**. Biarkan halaman terbuka sampai papan terdaftar.

Bagian 10.1 sampai 10.4 mengerjakan hal yang sama secara manual.

### 10.1 Flash firmware (PC mana pun dengan kabel USB)

**Opsi A: PlatformIO** (dari folder `firmware/`):

```bash
cd firmware
pio run -e esp32dev -t upload
```

- Environment `esp32dev` menanamkan nilai dari `firmware/secrets.ini`: `wifi_ssid`, `wifi_password`, `mqtt_host`, `mqtt_port`, dan `lobby_password`. `lobby_password` **harus sama** dengan `MQTT_LOBBY_PASSWORD` di server. Jika semuanya terisi, papan tersambung sendiri dan Anda bisa melewati 10.2.
- Pengaturan yang tersimpan di papan lebih diutamakan daripada `secrets.ini`. Jika papan pernah dipakai, hapus dulu: tahan **BOOT** selama 10 detik saat papan berjalan.
- Jangan pakai environment `generic` untuk ini: isinya tanpa Wi-Fi, server, maupun password lobby.

**Opsi B: esptool dengan file rilis** (cara yang sama dengan *Pasang via USB*). Butuh esptool 5 (`pip install "esptool>=5"`):

```bash
esptool --chip esp32 --port YOUR_PORT --baud 460800 --before default-reset --after hard-reset write-flash 0x0 firmware/releases/azra-esp32-generic-2.5.2.bin
```

- `YOUR_PORT` misalnya `COM5` di Windows atau `/dev/ttyUSB0` di Linux.
- Tambahkan `--erase-all` setelah `write-flash` untuk menghapus papan yang pernah dipakai.
- File generic ini **tidak** berisi Wi-Fi, server, maupun password lobby. Atur lewat 10.2 atau 10.3.

### 10.2 Wi-Fi dan server: portal AZRA-SETUP

Papan membuka access point Wi-Fi bernama **AZRA-SETUP**:

- otomatis, saat belum ada Wi-Fi atau alamat server yang tersimpan (papan generic yang baru di-flash), atau
- saat Anda menekan **BOOT** dalam 3 detik setelah papan menyala. Tekan setelah papan menyala, bukan sambil mencolokkan: BOOT yang ditahan saat dinyalakan justru membuat chip masuk mode download flash.

Sambungkan HP ke **AZRA-SETUP** lalu buka `http://192.168.4.1`. Formulirnya meminta:

| Kolom | Isi dengan |
|---|---|
| Wi-Fi (SSID) dan password | Wi-Fi yang akan dipakai papan (harus bisa menjangkau server di port 1883) |
| Alamat server | IP LAN server (sama dengan `MQTT_PUBLIC_HOST`) |
| Port | `1883` |

Portal tertutup setelah 5 menit tanpa isian. Papan yang masih belum diatur lalu restart dan membuka portal lagi.

**Portal tidak menanyakan password lobby.** Papan yang di-flash dengan file generic (Opsi B) dan hanya diatur lewat portal tidak punya password lobby, sehingga tidak bisa memperkenalkan diri. Log serialnya menampilkan `[ADOPSI] Kata sandi lobby belum ada`. Berikan password lobby lewat 10.3.

### 10.3 Password lobby (dan semua pengaturan) lewat serial USB

Buka serial monitor di **115200** baud (misalnya `pio device monitor -b 115200` di `firmware/`) dan kirim ini sebagai satu baris, diakhiri Enter:

```
AZRA-SET:{"wifi_ssid":"YOUR_WIFI","wifi_pass":"YOUR_WIFI_PASSWORD","mqtt_host":"YOUR_SERVER_IP","mqtt_port":1883,"lobby_pass":"YOUR_LOBBY_PASSWORD"}
```

- Ini perintah yang sama dengan yang dikirim *Pasang via USB*. Berlaku kapan saja: di portal, selama jendela BOOT, dan saat berjalan.
- `wifi_ssid` dan `mqtt_host` wajib diisi, jadi satu baris ini juga menggantikan 10.2.
- Papan menjawab `AZRA-OK:...` lalu restart, atau `AZRA-ERR:<reason>`.
- `YOUR_LOBBY_PASSWORD` adalah nilai `MQTT_LOBBY_PASSWORD`.

### 10.4 Daftarkan di website

1. Papan tersambung ke Wi-Fi, login ke lobby broker, lalu muncul di **Perangkat** pada **Perangkat baru menunggu**.
2. Klik **Daftarkan** di sebelahnya, beri nama, periksa sensornya, lalu klik **Daftarkan**.
3. Papan restart sebagai perangkat. Papan punya waktu 60 detik setelah online untuk mengirim nilai sensor yang stabil selama 10 detik. Jika tidak, pendaftaran dibatalkan dan papan kembali ke daftar menunggu.
4. Periksa batas sensor di halaman perangkat.

---

## 11. Troubleshooting

| Gejala | Kemungkinan penyebab | Solusi |
|---|---|---|
| Perubahan tidak muncul setelah `git pull`, atau papan tidak pernah muncul untuk didaftarkan | Listener masih menjalankan kode lama | `sudo systemctl restart iot-mqtt` (selalu setelah perubahan kode) |
| Dashboard menampilkan banner kuning / status "TIDAK DIKETAHUI" | Listener atau Mosquitto tidak berjalan | `systemctl status iot-mqtt mosquitto` |
| `mosquitto_sub` atau `mqtt:setup` menampilkan "not authorised" | Password admin di `.env` salah, atau Mosquitto tidak bisa membaca file dynsec | Periksa `.env`; `ls -l /var/lib/mosquitto/dynamic-security.json` harus dimiliki `mosquitto`; hapus sisa `dynamic-security.json.pw` lalu restart Mosquitto; `journalctl -u mosquitto` |
| Login atau papan terdaftar berhenti berfungsi setelah Mosquitto restart; log menampilkan `Error saving Dynamic security plugin config` | File dynsec ada di folder yang tidak bisa ditulis Mosquitto (misalnya `/etc/mosquitto`) | Pindahkan ke `/var/lib/mosquitto/dynamic-security.json` (pemilik `mosquitto`, mode 600), perbaiki `plugin_opt_config_file`, restart Mosquitto, lalu `php artisan mqtt:setup` |
| "Connection refused" di port 1883 | Mosquitto tidak berjalan atau config error | `sudo systemctl restart mosquitto`, lalu `journalctl -u mosquitto -n 50` |
| Papan tidak pernah muncul di *Perangkat baru menunggu* | Papan tidak punya password lobby, password lobby tidak cocok, Wi-Fi atau alamat server salah, atau firewall | Lihat [bagian 10](#10-flash-pertama-papan-baru): log serial (115200 baud) menunjukkan penyebabnya; `ufw status` (1883 terbuka); restart `iot-mqtt` |
| `firmware:publish` menampilkan "Refused: the file contains the ..." | File di-build dengan secret di dalamnya | Pakai hanya file generic dari `firmware/releases/` |
| Website menampilkan "500" / halaman kosong | Error di aplikasi | `tail -n 50 storage/logs/laravel-*.log`; periksa pengaturan DB di `.env`; `php artisan optimize:clear` |
| Login gagal untuk `admin` | Password diubah/lupa | `php artisan iot:bootstrap-admin admin` |
| CSS rusak / halaman tanpa gaya | Aset belum di-build | `npm ci && npm run build`, lalu Ctrl+F5 |

---

## 12. Referensi perintah

| Perintah | Kapan |
|---|---|
| `php artisan migrate --force` | Setelah setiap pull |
| `php artisan db:seed --force` | Sekali, pada database kosong |
| `php artisan iot:bootstrap-admin <username>` | Mengatur/me-reset password admin |
| `php artisan iot:user-role <username> <admin\|operator\|viewer>` | Mengubah role user |
| `php artisan mqtt:setup` | Setelah memasang Mosquitto, setelah mengubah `MQTT_LOBBY_PASSWORD`, atau jika broker di-reset |
| `php artisan mqtt:lobby` | Jarang perlu dijalankan sendiri: memeriksa apakah broker menerima papan baru dan memperbaiki login itu. `mqtt:listen` menjalankannya otomatis setiap tersambung dan setiap 5 menit |
| `php artisan firmware:publish "<file.bin>" --fw=<version>` | Sekali per rilis firmware |
| `php artisan mqtt:listen` | Berjalan sebagai service `iot-mqtt` |
| `php artisan serve --host=0.0.0.0 --port=8001` | Berjalan sebagai service `iot-web` |
| `php artisan usb:watch` | Hanya development, di laptop developer |

Ringkasan per jam dan pembersihan data lama berjalan di dalam `mqtt:listen`. Tidak perlu cron job.

---

## 13. Backup (disarankan)

Tidak ada backup otomatis. Dump database harian sangat disarankan, misalnya:

```bash
pg_dump -Fc -h 127.0.0.1 -U YOUR_DB_USER iot_management > /path/to/backups/iot_management-$(date +%F).dump
```

Simpan juga salinan `.env` dan `/var/lib/mosquitto/dynamic-security.json` di tempat aman (berisi password; jangan masukkan ke git).
