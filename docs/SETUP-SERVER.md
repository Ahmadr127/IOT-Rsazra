# Server setup guide (Ubuntu)

Bahasa Indonesia: [SETUP-SERVER.id.md](SETUP-SERVER.id.md)

This guide installs the RS Azra IoT system on a Linux (Ubuntu) server, step by step.
It assumes the repository lives in `/var/www/html/IOT-Rsazra`.

Values written like `YOUR_...` are placeholders. Replace them with your own values.
Never put real passwords or tokens in git.

---

## 0. What runs where

```
ESP32 boards ──MQTT 1883──▶ Mosquitto (broker) ──▶ php artisan mqtt:listen ──▶ PostgreSQL
                                                                                 │
Browser ──HTTP 8001──▶ php artisan serve (website) ◀───────────────────────────────┘
```

The server runs only three things as services:

| Process | Command | Job |
|---|---|---|
| Broker | Mosquitto | Receives MQTT from the boards (port 1883) |
| Website | `php artisan serve --host=0.0.0.0 --port=8001` | The web pages |
| Listener | `php artisan mqtt:listen` | Receives sensor data, decides NORMAL / ALARM / OFFLINE, builds hourly summaries |

*Pasang via USB* needs no extra process: the admin's own browser (Chrome or Edge) flashes the board that is plugged into that PC, see [section 10](#10-first-flash-of-a-new-board). `php artisan usb:watch` is for development only. It runs on the developer laptop, not on the server.

Ports to open in the firewall: **8001** (website) and **1883** (MQTT for the boards).

---

## 1. Prerequisites

Tested target: **Ubuntu 24.04**. Ubuntu 22.04 ships PHP 8.1, which is too old (the app needs PHP **8.3+**); there you need the `ppa:ondrej/php` PPA first.

### 1.1 Base tools, PHP, Composer, PostgreSQL

```bash
sudo apt update
sudo apt install -y git unzip curl \
  php8.3-cli php8.3-pgsql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-bcmath php8.3-intl \
  composer postgresql
php -v          # must say 8.3 or newer
composer -V
```

### 1.2 Node.js (only for building the CSS/JS)

Node 20 or newer is recommended (Vite 6). One way, using NodeSource:

```bash
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
sudo apt install -y nodejs
node -v
```

### 1.3 Mosquitto 2.x with the dynamic-security plugin

The project was developed on Mosquitto **2.1** and also runs on Ubuntu's own 2.0.x package (the production server uses 2.0.22). The official Mosquitto PPA gives the newer version:

```bash
sudo add-apt-repository -y ppa:mosquitto-dev/mosquitto-ppa
sudo apt update
sudo apt install -y mosquitto mosquitto-clients
mosquitto -h | head -1          # shows the version
```

Find the dynamic-security plugin file (you need its path below):

```bash
dpkg -L mosquitto | grep dynamic_security
# usually: /usr/lib/x86_64-linux-gnu/mosquitto_dynamic_security.so
```

Create the broker **admin** account. The website uses it to listen to all devices and to create one login per board. It will ask you for a password: choose a long random one and write it down, it goes into `.env` as `MQTT_PASSWORD`.

```bash
sudo mosquitto_ctrl dynsec init /var/lib/mosquitto/dynamic-security.json YOUR_BROKER_ADMIN_USER
sudo chown mosquitto:mosquitto /var/lib/mosquitto/dynamic-security.json
sudo chmod 600 /var/lib/mosquitto/dynamic-security.json
```

The file must belong to the `mosquitto` user. If Mosquitto cannot read it, it starts with a new generated config instead (random admin password in `dynamic-security.json.pw`) and every login is refused.

Keep it in `/var/lib/mosquitto/`, **not** in `/etc/mosquitto/`. Mosquitto saves every change (each board's login, the lobby password, roles) by writing a new file next to it and renaming it, so the folder itself must be writable by `mosquitto`. `/etc/mosquitto` is not: there the log shows `Error saving Dynamic security plugin config: File is not writable`, changes live only in memory, and every board login is lost when Mosquitto restarts.

Create `/etc/mosquitto/conf.d/iot-rsazra.conf`:

```
listener 1883 0.0.0.0
allow_anonymous false
plugin /usr/lib/x86_64-linux-gnu/mosquitto_dynamic_security.so
plugin_opt_config_file /var/lib/mosquitto/dynamic-security.json
```

(Use the plugin path that `dpkg -L` printed.)

Start it and test the admin login:

```bash
sudo systemctl enable --now mosquitto
sudo systemctl restart mosquitto
mosquitto_sub -h 127.0.0.1 -p 1883 -u YOUR_BROKER_ADMIN_USER -P 'YOUR_BROKER_ADMIN_PASSWORD' -t setup/check -W 3
```

`Timed out` = **good** (it logged in and waited 3 s). `not authorised` or `Connection refused` = something is wrong, see [Troubleshooting](#11-troubleshooting).

### 1.4 Firewall

```bash
sudo ufw allow 8001/tcp     # website
sudo ufw allow 1883/tcp     # MQTT for the ESP32 boards
```

---

## 2. Get the code

Pick the Linux user that will own the folder **and** run the services. The examples use `YOUR_USER` (see it with `whoami`). Using one user for everything avoids file-permission problems.

```bash
sudo mkdir -p /var/www/html
sudo chown YOUR_USER:YOUR_USER /var/www/html
cd /var/www/html
git clone https://github.com/Ahmadr127/IOT-Rsazra.git
cd IOT-Rsazra
```

Later updates: `git pull` (see [section 8](#8-updating-after-a-git-pull)).

---

## 3. Database

```bash
sudo -u postgres psql -c "CREATE USER YOUR_DB_USER WITH PASSWORD 'YOUR_DB_PASSWORD';"
sudo -u postgres psql -c "CREATE DATABASE iot_management OWNER YOUR_DB_USER;"
```

Do **not** run the test suite (`php artisan test`) on the server against this database. Tests use a separate database named `iot_management_test`.

---

## 4. The `.env` file

```bash
cp .env.example .env
nano .env
```

Fill in these values. Everything not listed can stay as it is in `.env.example`.

| Key | What to put |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` (true shows error details to visitors) |
| `APP_KEY` | Leave empty; filled by `php artisan key:generate` in step 5 |
| `APP_URL` | Address people type in the browser, e.g. `http://YOUR_SERVER_IP:8001` |
| `APP_DISPLAY_TIMEZONE` | `Asia/Jakarta` (fallback; each browser shows its own time zone) |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `5432` |
| `DB_DATABASE` | `iot_management` |
| `DB_USERNAME` / `DB_PASSWORD` | The user from step 3 |
| `DB_TIMEZONE` | Keep `UTC` |
| `MQTT_HOST` / `MQTT_PORT` | `127.0.0.1` / `1883` (Mosquitto runs on this same server) |
| `MQTT_USERNAME` / `MQTT_PASSWORD` | The broker **admin** account from step 1.3 |
| `MQTT_PUBLIC_HOST` | Address the **ESP32 boards** use to reach this server: its LAN IP (give the server a fixed IP). Only the starting value; can be changed later on the *Pengaturan sistem* page |
| `MQTT_LOBBY_PASSWORD` | Any long random password you choose. New boards use it to announce themselves. See note below |

Leave the `USB_AGENT_*` lines commented out on the server. They are only for `usb:watch` on the developer laptop.

**About `MQTT_LOBBY_PASSWORD`:**
- Every new board needs this password to appear on the website. How it gets onto a board is described in [section 10](#10-first-flash-of-a-new-board).
- Boards flashed with PlatformIO (the `esp32dev` environment) take it from `lobby_password` in `firmware/secrets.ini`. That value **must be the same** as `MQTT_LOBBY_PASSWORD`, or those boards never show up.
- If you change it later, run `php artisan mqtt:setup` again.

**About `SEED_ADMIN_USERNAME` / `SEED_ADMIN_PASSWORD`:** these lines are still in `.env.example`, but the current seeder does **not** read them (see step 5). You can delete them.

Protect the file: `chmod 600 .env`

---

## 5. Install and initialise the app

Run inside `/var/www/html/IOT-Rsazra`:

```bash
composer install --no-dev --optimize-autoloader
php artisan key:generate
npm ci
npm run build
php artisan migrate --force
php artisan db:seed --force
php artisan mqtt:setup
```

What each step does:

- `key:generate` fills `APP_KEY` in `.env`. Run it **once**. Running it again logs everybody out and makes saved encrypted values (e.g. the Wi-Fi password on *Pengaturan sistem*) unreadable.
- `npm run build` builds the CSS/JS into `public/build`.
- `migrate --force` creates the tables (also the sensor types).
- `db:seed --force` creates the first admin account with username `admin` and a **default password written in `database/seeders/DatabaseSeeder.php`**. It does nothing if an admin already exists.
- `mqtt:setup` needs Mosquitto running. It gives the website's broker account its permissions, creates the `lobby` account for new boards, and re-sends permissions and setups to existing devices. Safe to run again any time.

**Change the admin password right away.** Either log in and change it on the profile page, or set it from the terminal (asks for the new password twice):

```bash
php artisan iot:bootstrap-admin admin
```

This command also creates or resets an admin account if you are ever locked out.

---

## 6. Publish the firmware (once per firmware release)

The ready-made firmware file is committed in the repo under `firmware/releases/`. Publish it on the website:

```bash
php artisan firmware:publish "firmware/releases/azra-esp32-generic-2.5.1.bin" --fw=2.5.1
```

- Do this once now, and again **only when a new firmware .bin is added** to `firmware/releases/` (use the new file name and version).
- The command refuses a file that contains the lobby, broker or Wi-Fi password. Only "generic" builds are accepted.
- It copies the file to `storage/app/private/firmware/`. *Pasang via USB* downloads the firmware from here.

---

## 7. Run the services

Mosquitto is already a service (step 1.3). Create these two files, replacing `YOUR_USER`.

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

Enable and start:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now iot-web iot-mqtt
systemctl status mosquitto iot-web iot-mqtt
```

Logs: `journalctl -u iot-mqtt -f` (same for the others) and `storage/logs/laravel-*.log`.

Open `http://YOUR_SERVER_IP:8001` and log in.

> `php artisan serve` is fine for an internal network. For heavier use, nginx + php-fpm is the better long-term option; that setup is not covered here.

---

## 8. Updating after a `git pull`

```bash
cd /var/www/html/IOT-Rsazra
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
sudo systemctl restart iot-web iot-mqtt
```

- **Always restart `iot-mqtt` after any code change.** The listener keeps the old code in memory until restarted. A stale listener is the most common cause of "it doesn't work after the update" (for example a board not showing up for registration).
- If the pull added a new firmware file in `firmware/releases/`, publish it (step 6).
- Ask browsers to reload with **Ctrl+F5** after a CSS/JS change.

---

## 9. First use in the website

### 9.1 Pengaturan sistem

Open **Pengaturan sistem**:

- **Alamat server (broker MQTT)**: the address boards use to reach this server, i.e. the server's LAN IP (same idea as `MQTT_PUBLIC_HOST`). Port **1883**.
- **Wi-Fi untuk perangkat baru**: SSID and password of the Wi-Fi the boards will join. This Wi-Fi must be able to reach this server on port 1883. (Some office Wi-Fi networks block device-to-device traffic; then boards cannot reach the server.)

*Pasang via USB* writes these values into a board when it installs it. Changing them later does not change boards that are already installed. Boards flashed by hand get these values from the setup portal, the serial command or `secrets.ini` instead (section 10).

### 9.2 New boards

New boards are installed from a PC with a USB cable, see [section 10](#10-first-flash-of-a-new-board).

---

## 10. First flash of a new board

A new ESP32 board needs three things: the firmware, its connection settings (Wi-Fi, server address, port, lobby password), and registration on the website.

**Pasang via USB** does all three from the website. It needs the published firmware (section 6) and a filled-in *Pengaturan sistem* (9.1):

1. Connect at least one sensor to the board and plug the board into your PC. On that PC, open **Pasang via USB** in Chrome or Edge as an **admin** (the browser writes the Wi-Fi and lobby passwords to the board, so other roles cannot use it).
2. Once per PC, as long as the website runs on plain `http://`: browsers only open USB ports for addresses marked as secure. Open `chrome://flags/#unsafely-treat-insecure-origin-as-secure` (Edge: `edge://flags/...`), fill in the website address, e.g. `http://YOUR_SERVER_IP:8001`, choose **Enabled** and click **Relaunch**. The page shows these steps with the right address.
3. Click **Hubungkan ESP**, choose the port, fill in the name and location, and click **Pasang & daftarkan**. Keep the page open until it says the board is registered.

Sections 10.1 to 10.4 do the same by hand.

### 10.1 Flash the firmware (any PC with a USB cable)

**Option A: PlatformIO** (from the `firmware/` folder):

```bash
cd firmware
pio run -e esp32dev -t upload
```

- The `esp32dev` environment bakes in the values from `firmware/secrets.ini`: `wifi_ssid`, `wifi_password`, `mqtt_host`, `mqtt_port` and `lobby_password`. `lobby_password` **must equal** `MQTT_LOBBY_PASSWORD` on the server. With all of these filled in, the board connects by itself and you can skip 10.2.
- Settings stored on the board take priority over `secrets.ini`. If the board was used before, wipe it first: hold **BOOT** for 10 s while it runs.
- Do not use the `generic` environment for this: it contains no Wi-Fi, server or lobby password.

**Option B: esptool with the release file** (the same way *Pasang via USB* flashes). Needs esptool 5 (`pip install "esptool>=5"`):

```bash
esptool --chip esp32 --port YOUR_PORT --baud 460800 --before default-reset --after hard-reset write-flash 0x0 firmware/releases/azra-esp32-generic-2.5.1.bin
```

- `YOUR_PORT` is e.g. `COM5` on Windows or `/dev/ttyUSB0` on Linux.
- Add `--erase-all` after `write-flash` to wipe a board that was used before.
- This generic file contains **no** Wi-Fi, server or lobby password. Set them as in 10.2 or 10.3.

### 10.2 Wi-Fi and server: the AZRA-SETUP portal

The board opens a Wi-Fi access point named **AZRA-SETUP**:

- automatically, when it has no Wi-Fi or no server address stored (a freshly flashed generic board), or
- when you press **BOOT** within 3 s after the board starts. Press it after the board has started, not while plugging it in: BOOT held at power-on starts the chip's flash download mode instead.

Connect a phone to **AZRA-SETUP** and open `http://192.168.4.1`. The form asks for:

| Field | What to put |
|---|---|
| Wi-Fi (SSID) and password | The Wi-Fi the board will join (must reach the server on port 1883) |
| Alamat server | The server's LAN IP (same as `MQTT_PUBLIC_HOST`) |
| Port | `1883` |

The portal closes after 5 minutes without input. A board that is still not set up then restarts and opens the portal again.

**The portal does not ask for the lobby password.** A board flashed with the generic file (Option B) and set up only through the portal has no lobby password, so it cannot announce itself. Its serial log says `[ADOPSI] Kata sandi lobby belum ada`. Give it the lobby password with 10.3.

### 10.3 Lobby password (and all settings) over USB serial

Open a serial monitor at **115200** baud (for example `pio device monitor -b 115200` in `firmware/`) and send this as one line, ending with Enter:

```
AZRA-SET:{"wifi_ssid":"YOUR_WIFI","wifi_pass":"YOUR_WIFI_PASSWORD","mqtt_host":"YOUR_SERVER_IP","mqtt_port":1883,"lobby_pass":"YOUR_LOBBY_PASSWORD"}
```

- This is the same command *Pasang via USB* sends. It works any time: in the portal, during the BOOT window and while running.
- `wifi_ssid` and `mqtt_host` are required, so this one line also replaces 10.2.
- The board answers `AZRA-OK:...` and restarts, or `AZRA-ERR:<reason>`.
- `YOUR_LOBBY_PASSWORD` is the value of `MQTT_LOBBY_PASSWORD`.

### 10.4 Register it on the website

1. The board joins the Wi-Fi, logs into the broker's lobby and appears on **Perangkat** under **Perangkat baru menunggu**.
2. Click **Daftarkan** next to it, give it a name, check its sensors, then click **Daftarkan**.
3. The board restarts as a device. It has 60 s after it comes online to send a sensor value that stays steady for 10 s. Otherwise the registration is cancelled and it goes back to the waiting list.
4. Check the sensor limits on the device page.

---

## 11. Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| Changes don't show after `git pull`, or a board never appears for registration | Listener still running old code | `sudo systemctl restart iot-mqtt` (always after code changes) |
| Dashboard shows a yellow banner / status "TIDAK DIKETAHUI" | Listener or Mosquitto not running | `systemctl status iot-mqtt mosquitto` |
| `mosquitto_sub` or `mqtt:setup` says "not authorised" | Wrong admin password in `.env`, or Mosquitto cannot read the dynsec file | Check `.env`; `ls -l /var/lib/mosquitto/dynamic-security.json` must be owned by `mosquitto`; delete a leftover `dynamic-security.json.pw` and restart Mosquitto; `journalctl -u mosquitto` |
| Logins or registered boards stop working after Mosquitto restarts; log shows `Error saving Dynamic security plugin config` | dynsec file in a folder Mosquitto cannot write (for example `/etc/mosquitto`) | Move it to `/var/lib/mosquitto/dynamic-security.json` (owner `mosquitto`, mode 600), fix `plugin_opt_config_file`, restart Mosquitto, then `php artisan mqtt:setup` |
| "Connection refused" on port 1883 | Mosquitto not running or config error | `sudo systemctl restart mosquitto`, then `journalctl -u mosquitto -n 50` |
| Board never shows in *Perangkat baru menunggu* | No lobby password on the board, lobby password mismatch, wrong Wi-Fi or server address, or firewall | See [section 10](#10-first-flash-of-a-new-board): the serial log (115200 baud) shows the reason; `ufw status` (1883 open); restart `iot-mqtt` |
| `firmware:publish` says "Refused: the file contains the ..." | File was built with secrets inside | Use only the generic file from `firmware/releases/` |
| Website shows "500" / blank page | Error in the app | `tail -n 50 storage/logs/laravel-*.log`; check DB settings in `.env`; `php artisan optimize:clear` |
| Login fails for `admin` | Password changed/forgotten | `php artisan iot:bootstrap-admin admin` |
| CSS looks broken / page unstyled | Assets not built | `npm ci && npm run build`, then Ctrl+F5 |

---

## 12. Command reference

| Command | When |
|---|---|
| `php artisan migrate --force` | After every pull |
| `php artisan db:seed --force` | Once, on an empty database |
| `php artisan iot:bootstrap-admin <username>` | Set/reset an admin password |
| `php artisan iot:user-role <username> <admin\|operator\|viewer>` | Change a user's role |
| `php artisan mqtt:setup` | After installing Mosquitto, after changing `MQTT_LOBBY_PASSWORD`, or if the broker was reset |
| `php artisan mqtt:lobby` | Rarely by hand: checks that the broker accepts new boards and repairs that login. `mqtt:listen` runs it by itself on every connect and every 5 minutes |
| `php artisan firmware:publish "<file.bin>" --fw=<version>` | Once per firmware release |
| `php artisan mqtt:listen` | Runs as service `iot-mqtt` |
| `php artisan serve --host=0.0.0.0 --port=8001` | Runs as service `iot-web` |
| `php artisan usb:watch` | Development only, on the developer laptop |

Hourly summaries and cleanup of old readings run inside `mqtt:listen`. No cron job is needed.

---

## 13. Backups (recommended)

There is no automatic backup. A daily database dump is strongly recommended, for example:

```bash
pg_dump -Fc -h 127.0.0.1 -U YOUR_DB_USER iot_management > /path/to/backups/iot_management-$(date +%F).dump
```

Also keep a copy of `.env` and `/var/lib/mosquitto/dynamic-security.json` somewhere safe (they contain passwords; do not put them in git).
