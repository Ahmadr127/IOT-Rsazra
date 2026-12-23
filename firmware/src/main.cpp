#include <Arduino.h>

// RS Azra IoT | ESP32 sensor node (generic firmware)
// Board : ESP32 DevKit
// Lib   : OneWire, DallasTemperature, DHTNEW, MQTT (256dpi), WiFiManager, ArduinoJson
//
// One firmware for every board. A new board has no device ID or token:
//   1. It joins Wi-Fi (secrets.ini default, or the AZRA-SETUP portal).
//   2. It logs into the broker with the shared "lobby" account, using a
//      random claim ID as its MQTT client ID, and announces itself on
//      rsazra/lobby/hello/<claim> (MAC, firmware, the sensors it found: DS18B20
//      probes on the One-Wire bus and AM2301/DHT22 sensors on GPIO25/26/27).
//   3. An admin adopts it on the website. The server answers on
//      rsazra/lobby/reply/<claim> with the device ID and token; the board
//      saves them and restarts as that device.
//   4. As a device it receives its sensor setup on rsazra/devices/<id>/config
//      and publishes raw readings on /reading. The website decides
//      NORMAL / ALARM / SENSOR_FAULT.
// "reset" on /cmd (website: "Lepas perangkat", or "Hapus" while online)
// forgets the device login and returns the board to the lobby. Holding BOOT
// for 10 s wipes everything, Wi-Fi included.
//
// Login check (2.4.1): a device deleted on the website while the board was
// offline has no broker login any more. When the broker refuses the device
// login AUTH_REJECTS_BEFORE_CHECK times in a row, the board logs into the
// lobby (same claim) and asks on rsazra/lobby/hello/<claim> with
// {"mac","fw","code","device_id"}. Only when the website answers
// {"forget":"<device id>"} on rsazra/lobby/reply/<claim> (the device is gone
// or belongs to another board now) does it forget the login and come back
// as a new board; Wi-Fi and server stay. No answer (e.g. the device is only
// disabled) = keep the login and ask again after LOGIN_CHECK_INTERVAL_MS.
//
// USB serial (115200 baud), one line per message, used by the USB agent:
//   AZRA?                   -> AZRA:{"mac":..,"fw":..,"configured":..,"adopted":..,
//                                    "device_id":..,"code":..,"wifi_ssid":..}
//   AZRA-SET:{"wifi_ssid":..,"wifi_pass":..,"mqtt_host":..,"mqtt_port":..,
//             "lobby_pass":..}
//                           -> AZRA-OK:{same as AZRA?} and a restart, or
//                              AZRA-ERR:<reason>
// Both work at any time: in the setup portal, during the BOOT window and
// while running. The generic build holds no Wi-Fi or lobby password; the
// agent sends them with AZRA-SET after flashing.
//
// SIMS (2.5.0): the board sends its readings to SIMS by itself.
//   The website sends the SIMS setup (not retained, so the password is not
//   kept by the broker) on rsazra/devices/<id>/sims:
//     {"v":crc,"on":true,"url":"http://host:port","user":..,"pass":..,
//      "titik":1,"lokasi":48,"pagi":"09:00","sore":"15:00",
//      "map":[{"k":"s1","p":1},{"k":"s2","p":2}]}     or {"v":crc,"on":false}
//   The board keeps it in NVS and reports the version in /info ("sims"); the
//   website sends it again when the version differs.
//   Clock: NTP (WIB). If NTP is blocked, the Date header of the SIMS server.
//   At the "pagi" and "sore" times: POST {url}/api/login {username,password,
//   device_name} when it has no token or the token expires within a day
//   (token kept in NVS), then POST {url}/api/data-suhu {tanggal,waktu,
//   titik_pantau_id,lokasi_id,readings:[{parameter_suhu_id,nilai}]} with the
//   latest value of each mapped sensor. 401 = log in again and retry once.
//   A failed send is retried after 1, 2, 5, 10 and 15 min, at most until 2 h
//   after the slot time. {"cmd":"sims_test","slot":"pagi"|"sore"} on /cmd sends
//   now to that slot of today (2.5.2; without "slot": pagi before the
//   afternoon time, else sore) without touching the schedule.
//   Every attempt is reported in /info "sims":{"v","on","clock","last":{
//   "at","slot","date","ok","code","msg","test","try"}}. No secret is logged.
//
// Sensor detection (2.4.0), so the website can fill in the sensors itself:
//   - DS18B20 (One-Wire): every probe on the One-Wire pin (default GPIO4),
//     found by its ROM address.
//   - AM2301 / DHT21 / DHT22 (one data wire, temperature + humidity): looked
//     for on GPIO25, GPIO26 and GPIO27 only (DHT_PROBE_PINS). Wiring of the
//     AM2301: red = VCC 3.3 V, black = GND, yellow = DATA to one of those
//     pins, with a 4.7 kOhm pull-up from DATA to 3.3 V (10 kOhm also works;
//     the internal pull-up alone is only enough for a short cable).
//     A pin that the website's setup uses for something else (digital or
//     analog sensor, One-Wire) is not probed. Probing briefly pulls the pin
//     low (about 1 ms), so leave GPIO25-27 free for DHT sensors.
//     Detected at boot (a failed pin is tried once more 2 s later, the
//     sensor needs about 2 s after power-up) and again with every
//     announcement (30 s). Analog and digital sensors cannot be detected;
//     they are added by hand on the website.

#include <OneWire.h>
#include <DallasTemperature.h>
#include <dhtnew.h>
#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <ESPmDNS.h>
#include <time.h>
#include <sys/time.h>
#include <MQTT.h>
#include <Preferences.h>
#include <WiFiManager.h>
#include <ArduinoJson.h>
#include <atomic>
#include <esp_mac.h>
#include <esp_system.h>
#include <esp_timer.h>

#ifndef IOT_WIFI_SSID
#define IOT_WIFI_SSID ""
#endif
#ifndef IOT_WIFI_PASSWORD
#define IOT_WIFI_PASSWORD ""
#endif
#ifndef IOT_MQTT_HOST
#define IOT_MQTT_HOST ""
#endif
#ifndef IOT_MQTT_PORT
#define IOT_MQTT_PORT 1883
#endif
#ifndef IOT_LOBBY_PASSWORD
#define IOT_LOBBY_PASSWORD ""
#endif

// ================= CONFIG =================
#define FW_VERSION "2.5.2"

#define DEVICE_TOPIC_PREFIX "rsazra/devices"
#define LOBBY_TOPIC_PREFIX  "rsazra/lobby"
#define LOBBY_USERNAME      "lobby"

#define DEFAULT_ONEWIRE_PIN 4
#define DEFAULT_INTERVAL_MS 2000UL
#define MAX_CHANNELS        8
#define MAX_PROBES          10
#define READ_ATTEMPTS       3      // DS18B20 request+read retries per interval
#define ANALOG_SAMPLES      16
#define ANNOUNCE_INTERVAL_MS 30000UL  // lobby hello / device info refresh

// AM2301/DHT21/DHT22: pins searched for a sensor (never a boot strapping pin
// 0/2/5/12/15, flash pin 6-11, input-only pin 34-39 or the One-Wire default 4).
static const uint8_t DHT_PROBE_PINS[] = {25, 26, 27};
#define MAX_DHT_PORTS     8
#define DHT_STALE_MS      10000UL  // a DHT value older than this counts as unreadable
#define DHT_FOUND_MS      70000UL  // found = read OK now, or at the previous scan
#define DHT_BOOT_WAIT_MS  2000UL   // sensor start-up time after power-on
#define DHT_RETRY_MS      2100UL   // the sensor needs >= 2 s between reads
#define DHT_MODEL         "AM2301/DHT22"  // same wire format; cannot be told apart

#define MQTT_RECONNECT_MS 5000UL
#define AUTH_REJECTS_BEFORE_CHECK 3        // refused device logins in a row before asking
#define LOGIN_CHECK_WAIT_MS 20000UL        // wait this long in the lobby for the answer
#define LOGIN_CHECK_INTERVAL_MS 300000UL   // ask again at most every 5 min
#define MQTT_TIMEOUT_MS   4000
#define MQTT_BUFFER       2048   // /info with probes, DHT and the SIMS report

#define SETUP_AP_NAME "AZRA-SETUP"
#define SETUP_BUTTON_PIN 0             // BOOT button on the DevKit
#define SETUP_BUTTON_WINDOW_MS 3000UL  // press BOOT within this time after power-on
#define SETUP_PORTAL_TIMEOUT_S 300     // portal closes after 5 min without input
#define FACTORY_RESET_HOLD_MS 10000UL  // hold BOOT this long while running

#define NETWORK_TASK_STACK 8192
#define NETWORK_TASK_PRIORITY 1

// ================= STORED SETTINGS =================
// NVS namespace "azra". Keys device_id / token are the same as in firmware
// 1.x, so a board that was set up with the old firmware stays adopted.
struct NetConfig {
  char wifiSsid[33];
  char wifiPass[65];
  char mqttHost[64];
  uint16_t mqttPort;
  char lobbyPass[65]; // shared lobby account password (from AZRA-SET or the build)
  char claim[33];     // random, hex; MQTT client ID (lobby and device)
  char deviceId[41];  // empty until adopted
  char token[65];
};

NetConfig net = {};
Preferences prefs;
char macText[18] = "";

void copyText(char *dst, size_t size, const char *src) {
  snprintf(dst, size, "%s", src ? src : "");
}

void makeClaim() {
  uint8_t bytes[16];
  esp_fill_random(bytes, sizeof(bytes));
  for (size_t i = 0; i < sizeof(bytes); i++) snprintf(net.claim + i * 2, 3, "%02x", bytes[i]);
}

void loadNetConfig() {
  prefs.begin("azra", true);
  copyText(net.wifiSsid, sizeof(net.wifiSsid), prefs.getString("wifi_ssid", IOT_WIFI_SSID).c_str());
  copyText(net.wifiPass, sizeof(net.wifiPass), prefs.getString("wifi_pass", IOT_WIFI_PASSWORD).c_str());
  copyText(net.mqttHost, sizeof(net.mqttHost), prefs.getString("mqtt_host", IOT_MQTT_HOST).c_str());
  net.mqttPort = prefs.getUShort("mqtt_port", IOT_MQTT_PORT);
  copyText(net.lobbyPass, sizeof(net.lobbyPass), prefs.getString("lobby_pass", IOT_LOBBY_PASSWORD).c_str());
  copyText(net.claim, sizeof(net.claim), prefs.getString("claim", "").c_str());
  copyText(net.deviceId, sizeof(net.deviceId), prefs.getString("device_id", "").c_str());
  copyText(net.token, sizeof(net.token), prefs.getString("token", "").c_str());
  prefs.end();

  if (strlen(net.claim) != 32) {
    makeClaim();
    prefs.begin("azra", false);
    prefs.putString("claim", net.claim);
    prefs.end();
  }
}

void saveConnection() {
  prefs.begin("azra", false);
  prefs.putString("wifi_ssid", net.wifiSsid);
  prefs.putString("wifi_pass", net.wifiPass);
  prefs.putString("mqtt_host", net.mqttHost);
  prefs.putUShort("mqtt_port", net.mqttPort);
  prefs.putString("lobby_pass", net.lobbyPass);
  prefs.end();
}

void saveAdoption(const char *deviceId, const char *token) {
  prefs.begin("azra", false);
  prefs.putString("device_id", deviceId);
  prefs.putString("token", token);
  prefs.remove("config");
  prefs.end();
}

// Back to the lobby with a new claim ID (made on the next boot); Wi-Fi and
// server stay.
void forgetAdoption() {
  prefs.begin("azra", false);
  prefs.remove("device_id");
  prefs.remove("token");
  prefs.remove("config");
  prefs.remove("claim");
  // SIMS account and token belong to the device, not to the board.
  prefs.remove("sims");
  prefs.remove("sims_tok");
  prefs.remove("sims_exp");
  prefs.remove("sims_dp");
  prefs.remove("sims_ds");
  prefs.end();
}

void factoryReset() {
  prefs.begin("azra", false);
  prefs.clear();
  prefs.end();
}

bool isAdopted() { return net.deviceId[0] != '\0' && net.token[0] != '\0'; }
bool hasConnection() { return net.wifiSsid[0] != '\0' && net.mqttHost[0] != '\0'; }

// Last 4 characters of the claim, shown on the website next to the board.
const char *claimCode() { return net.claim + 28; }

// ================= USB SERIAL (agent) =================
// Lines from the USB agent (see the header). A single 'f' typed in a serial
// monitor still toggles the simulated sensor fault.
bool simulateFault = false;
char serialLine[512];
size_t serialLen = 0;
bool serialOverflow = false;

String serialHello() {
  JsonDocument doc;
  doc["mac"] = macText;
  doc["fw"] = FW_VERSION;
  doc["configured"] = hasConnection();
  doc["adopted"] = isAdopted();
  doc["device_id"] = net.deviceId;
  doc["code"] = claimCode();
  doc["wifi_ssid"] = net.wifiSsid;
  String out;
  serializeJson(doc, out);
  return out;
}

// Validates and stores Wi-Fi, server and lobby password. Empty error = saved.
String applySerialSettings(const char *json) {
  JsonDocument doc;
  if (deserializeJson(doc, json)) return "JSON tidak valid";
  const char *ssid = doc["wifi_ssid"] | "";
  const char *pass = doc["wifi_pass"] | "";
  const char *host = doc["mqtt_host"] | "";
  const char *lobby = doc["lobby_pass"] | "";
  long port = doc["mqtt_port"] | 1883L;
  if (ssid[0] == '\0' || strlen(ssid) >= sizeof(net.wifiSsid)) return "wifi_ssid kosong atau terlalu panjang";
  if (strlen(pass) >= sizeof(net.wifiPass)) return "wifi_pass terlalu panjang";
  if (host[0] == '\0' || strlen(host) >= sizeof(net.mqttHost)) return "mqtt_host kosong atau terlalu panjang";
  if (port < 1 || port > 65535) return "mqtt_port tidak valid";
  if (strlen(lobby) >= sizeof(net.lobbyPass)) return "lobby_pass terlalu panjang";
  copyText(net.wifiSsid, sizeof(net.wifiSsid), ssid);
  copyText(net.wifiPass, sizeof(net.wifiPass), pass);
  copyText(net.mqttHost, sizeof(net.mqttHost), host);
  net.mqttPort = (uint16_t)port;
  // An empty lobby_pass keeps the stored one (adopted boards do not need it).
  if (lobby[0] != '\0') copyText(net.lobbyPass, sizeof(net.lobbyPass), lobby);
  saveConnection();
  return "";
}

void handleSerialLine(const char *line) {
  if (strcmp(line, "AZRA?") == 0) {
    Serial.printf("\nAZRA:%s\n", serialHello().c_str());
  } else if (strncmp(line, "AZRA-SET:", 9) == 0) {
    String error = applySerialSettings(line + 9);
    if (error.length() > 0) {
      Serial.printf("\nAZRA-ERR:%s\n", error.c_str());
      return;
    }
    Serial.printf("\nAZRA-OK:%s\n", serialHello().c_str());
    Serial.printf("[USB] Pengaturan tersimpan: Wi-Fi '%s', server %s:%u. Restart...\n",
                  net.wifiSsid, net.mqttHost, net.mqttPort);
    Serial.flush();
    delay(300);
    ESP.restart();
  }
}

void handleSerialInput() {
  while (Serial.available()) {
    char c = Serial.read();
    if (c == '\r') continue;
    if (c == '\n') {
      serialLine[serialLen] = '\0';
      if (!serialOverflow && serialLen > 0) handleSerialLine(serialLine);
      serialLen = 0;
      serialOverflow = false;
      continue;
    }
    if (serialLen == 0 && (c == 'f' || c == 'F')) {
      simulateFault = !simulateFault;
      Serial.printf("[SIM] Simulasi sensor fault (kanal pertama) %s\n", simulateFault ? "ON" : "OFF");
      continue;
    }
    if (serialLen < sizeof(serialLine) - 1) serialLine[serialLen++] = c;
    else serialOverflow = true;
  }
}

bool setupButtonPressedAtBoot() {
  pinMode(SETUP_BUTTON_PIN, INPUT_PULLUP);
  Serial.printf("[SETUP] Tekan tombol BOOT dalam %lu detik untuk masuk mode setup...\n",
                (unsigned long)(SETUP_BUTTON_WINDOW_MS / 1000));
  uint32_t start = millis();
  while (millis() - start < SETUP_BUTTON_WINDOW_MS) {
    if (digitalRead(SETUP_BUTTON_PIN) == LOW) return true;
    handleSerialInput();
    delay(20);
  }
  return false;
}

// "AZRA-SETUP" Wi-Fi with a form for Wi-Fi and server address only. Device
// ID and token come from the website when the board is adopted.
void runSetupPortal() {
  bool submitted = false;
  char portText[6];
  snprintf(portText, sizeof(portText), "%u", net.mqttPort);
  WiFiManager wm;
  WiFiManagerParameter pHeader("<p><b>Server RS Azra IoT</b><br>Setelah tersambung, perangkat muncul di website "
                               "pada \"Perangkat baru menunggu\" untuk diadopsi.</p>");
  WiFiManagerParameter pHost("mqtt_host", "Alamat server", net.mqttHost, sizeof(net.mqttHost) - 1);
  WiFiManagerParameter pPort("mqtt_port", "Port", portText, 5);
  wm.addParameter(&pHeader);
  wm.addParameter(&pHost);
  wm.addParameter(&pPort);
  wm.setTitle("RS Azra IoT");
  wm.setConfigPortalTimeout(SETUP_PORTAL_TIMEOUT_S);
  wm.setBreakAfterConfig(true);  // save our fields even if the Wi-Fi test fails
  wm.setSaveConfigCallback([&submitted]() { submitted = true; });
  wm.setSaveParamsCallback([&submitted]() { submitted = true; });

  Serial.printf("[SETUP] Mode setup: sambungkan HP ke Wi-Fi '%s', lalu buka http://192.168.4.1\n", SETUP_AP_NAME);
  Serial.println("[SETUP] Atau pasang lewat website (Pasang perangkat baru via USB).");
  // Non-blocking, so the USB agent's AZRA-SET is heard while the portal runs.
  wm.setConfigPortalBlocking(false);
  wm.startConfigPortal(SETUP_AP_NAME);
  while (wm.getConfigPortalActive() && !submitted) {
    wm.process();
    handleSerialInput();
    delay(10);
  }
  if (wm.getConfigPortalActive()) wm.stopConfigPortal();
  WiFi.disconnect(true);
  WiFi.mode(WIFI_OFF);

  if (!submitted) {
    Serial.println("[SETUP] Waktu habis tanpa isian; pengaturan tidak diubah.");
    return;
  }

  if (wm.getWiFiSSID().length() > 0) {
    copyText(net.wifiSsid, sizeof(net.wifiSsid), wm.getWiFiSSID().c_str());
    copyText(net.wifiPass, sizeof(net.wifiPass), wm.getWiFiPass().c_str());
  }
  if (strlen(pHost.getValue()) > 0) copyText(net.mqttHost, sizeof(net.mqttHost), pHost.getValue());
  int port = atoi(pPort.getValue());
  if (port > 0 && port <= 65535) net.mqttPort = port;
  saveConnection();
  Serial.printf("[SETUP] Tersimpan: Wi-Fi '%s', server %s:%u\n", net.wifiSsid, net.mqttHost, net.mqttPort);
}

// ================= SENSOR SETUP (from the website) =================
// Sent retained on <prefix>/<id>/config, for example:
// {"v":3,"interval_ms":2000,"onewire_pin":4,"channels":[
//   {"key":"in","type":"ds18b20","rom":"28B641DC0000009C"},
//   {"key":"p1","type":"analog","pin":34,"divider":1.5,"v_min":0.5,"v_max":4.5,"min":0,"max":10},
//   {"key":"s3","type":"digital","pin":27,"pull":"up","active_low":false},
//   {"key":"s4","type":"dht","pin":25,"measure":"temperature"},
//   {"key":"s5","type":"dht","pin":25,"measure":"humidity"}]}
// Readings only carry the channel key; the server knows type and unit.
// A digital channel reads 1 when active, 0 when not. One AM2301/DHT22 gives
// two channels on the same pin: temperature (C) and humidity (%RH).
enum ChannelType : uint8_t { CH_DS18B20, CH_ANALOG, CH_DIGITAL, CH_DHT };

struct Channel {
  char key[13];
  ChannelType type;
  DeviceAddress rom;  // CH_DS18B20
  uint8_t pin;        // CH_ANALOG: GPIO32..39 (ADC1; ADC2 does not work with Wi-Fi); CH_DIGITAL: input pin
  uint8_t pullMode;   // CH_DIGITAL: INPUT, INPUT_PULLUP or INPUT_PULLDOWN
  bool activeLow;     // CH_DIGITAL: active when the pin reads LOW
  bool humidity;      // CH_DHT: humidity (true) or temperature (false)
  float divider;      // sensor volts = pin volts * divider
  float vMin, vMax;   // sensor output range in volts
  float outMin, outMax;  // value at vMin / vMax
};

struct SensorConfig {
  uint32_t version;
  uint32_t intervalMs;
  uint8_t oneWirePin;
  uint8_t count;
  Channel channels[MAX_CHANNELS];
};

SensorConfig cfg = {0, DEFAULT_INTERVAL_MS, DEFAULT_ONEWIRE_PIN, 0, {}};

bool parseRom(const char *hex, DeviceAddress out) {
  if (!hex || strlen(hex) != 16) return false;
  for (int i = 0; i < 8; i++) {
    char byteText[3] = {hex[i * 2], hex[i * 2 + 1], 0};
    char *end = nullptr;
    out[i] = (uint8_t)strtoul(byteText, &end, 16);
    if (*end != '\0') return false;
  }
  return true;
}

void romText(const DeviceAddress rom, char *out) {
  for (int i = 0; i < 8; i++) snprintf(out + i * 2, 3, "%02X", rom[i]);
}

bool validOneWirePin(int pin) {
  static const uint8_t allowed[] = {4, 13, 14, 16, 17, 18, 19, 21, 22, 23, 25, 26, 27, 32, 33};
  for (uint8_t p : allowed) if (p == pin) return true;
  return false;
}

// Parses a config message; leaves `out` untouched when it is not valid.
bool parseConfig(const char *json, SensorConfig &out, String &error) {
  JsonDocument doc;
  if (deserializeJson(doc, json)) { error = "JSON tidak valid"; return false; }

  SensorConfig next = {};
  next.version = doc["v"] | 0;
  next.intervalMs = constrain((uint32_t)(doc["interval_ms"] | DEFAULT_INTERVAL_MS), 1000UL, 60000UL);
  next.oneWirePin = doc["onewire_pin"] | DEFAULT_ONEWIRE_PIN;
  if (!validOneWirePin(next.oneWirePin)) { error = "pin OneWire tidak didukung"; return false; }

  for (JsonObjectConst c : doc["channels"].as<JsonArrayConst>()) {
    if (next.count >= MAX_CHANNELS) { error = "terlalu banyak kanal"; return false; }
    Channel &ch = next.channels[next.count];
    const char *key = c["key"] | "";
    const char *type = c["type"] | "";
    if (key[0] == '\0' || strlen(key) >= sizeof(ch.key)) { error = "kunci kanal tidak valid"; return false; }
    copyText(ch.key, sizeof(ch.key), key);

    if (strcmp(type, "ds18b20") == 0) {
      ch.type = CH_DS18B20;
      if (!parseRom(c["rom"] | "", ch.rom)) { error = String("ROM tidak valid pada ") + key; return false; }
    } else if (strcmp(type, "analog") == 0) {
      ch.type = CH_ANALOG;
      ch.pin = c["pin"] | 0;
      ch.divider = c["divider"] | 1.0f;
      ch.vMin = c["v_min"] | 0.5f;
      ch.vMax = c["v_max"] | 4.5f;
      ch.outMin = c["min"] | 0.0f;
      ch.outMax = c["max"] | 10.0f;
      if (ch.pin < 32 || ch.pin > 39) { error = String("pin analog harus GPIO32-39 pada ") + key; return false; }
      if (ch.divider <= 0 || ch.vMax <= ch.vMin || ch.outMax == ch.outMin) { error = String("rentang tidak valid pada ") + key; return false; }
    } else if (strcmp(type, "digital") == 0) {
      ch.type = CH_DIGITAL;
      ch.pin = c["pin"] | 0;
      const char *pull = c["pull"] | "none";
      ch.pullMode = strcmp(pull, "up") == 0 ? INPUT_PULLUP : (strcmp(pull, "down") == 0 ? INPUT_PULLDOWN : INPUT);
      ch.activeLow = c["active_low"] | false;
      bool inputOnly = ch.pin >= 34 && ch.pin <= 39;
      if (!validOneWirePin(ch.pin) && !(inputOnly && ch.pin != 37 && ch.pin != 38)) { error = String("pin digital tidak didukung pada ") + key; return false; }
      if (inputOnly && ch.pullMode != INPUT) { error = String("GPIO34-39 tidak punya pull internal pada ") + key; return false; }
      // The OneWire pin is always driven (probe scan for the website), so it cannot be an input.
      if (ch.pin == next.oneWirePin) { error = String("pin digital sama dengan pin OneWire pada ") + key; return false; }
    } else if (strcmp(type, "dht") == 0) {
      ch.type = CH_DHT;
      ch.pin = c["pin"] | 0;
      const char *measure = c["measure"] | "";
      if (strcmp(measure, "temperature") != 0 && strcmp(measure, "humidity") != 0) { error = String("measure DHT tidak valid pada ") + key; return false; }
      ch.humidity = strcmp(measure, "humidity") == 0;
      if (!validOneWirePin(ch.pin)) { error = String("pin DHT tidak didukung pada ") + key; return false; }
      if (ch.pin == next.oneWirePin) { error = String("pin DHT sama dengan pin OneWire pada ") + key; return false; }
    } else {
      error = String("jenis sensor tidak dikenal: ") + type;
      return false;
    }
    next.count++;
  }

  // A DHT pin cannot also be an analog or digital input.
  for (uint8_t i = 0; i < next.count; i++) {
    if (next.channels[i].type != CH_DHT) continue;
    for (uint8_t j = 0; j < next.count; j++) {
      const Channel &o = next.channels[j];
      if ((o.type == CH_ANALOG || o.type == CH_DIGITAL) && o.pin == next.channels[i].pin) {
        error = String("pin DHT dipakai sensor lain pada ") + next.channels[i].key;
        return false;
      }
    }
  }

  out = next;
  return true;
}

// ================= SENSORS =================
OneWire oneWire;
DallasTemperature sensors(&oneWire);

bool validTemp(float t) {
  return t != DEVICE_DISCONNECTED_C && t != 85.0f && t >= -20.0f && t <= 100.0f;
}

// ---- AM2301 / DHT21 / DHT22 ----
// One port per pin, shared by the temperature and humidity channels of a
// sensor and by the detection scan. The sensor may only be read every 2 s;
// a read asked for sooner returns the last result.
struct DhtPort {
  uint8_t pin;
  DHTNEW *sensor;
  bool ok;        // the last read succeeded
  bool okBefore;  // the read before it succeeded
  float t, h;
  uint32_t okAt;  // millis() of the last good read
};

DhtPort dhtPorts[MAX_DHT_PORTS];
uint8_t dhtPortCount = 0;

DhtPort *dhtPort(uint8_t pin) {
  for (uint8_t i = 0; i < dhtPortCount; i++) if (dhtPorts[i].pin == pin) return &dhtPorts[i];
  if (dhtPortCount >= MAX_DHT_PORTS) return nullptr;
  DhtPort &p = dhtPorts[dhtPortCount++];
  p = {};
  p.pin = pin;
  p.sensor = new DHTNEW(pin);
  p.sensor->setType(22);  // AM2301/DHT21/DHT22 format; skips the slow DHT11 attempt
  pinMode(pin, INPUT_PULLUP);
  return &p;
}

// True when the port has a fresh, plausible reading.
bool readDht(DhtPort &p) {
  int rv = p.sensor->read();
  if (rv == DHTLIB_WAITING_FOR_READ) return p.ok && millis() - p.okAt < DHT_STALE_MS;
  pinMode(p.pin, INPUT_PULLUP);  // idle: released, held high by the pull-up
  float t = p.sensor->getTemperature();
  float h = p.sensor->getHumidity();
  p.okBefore = p.ok;
  p.ok = rv == DHTLIB_OK && t >= -40.0f && t <= 80.0f && h >= 0.0f && h <= 100.0f;
  if (p.ok) {
    p.t = t;
    p.h = h;
    p.okAt = millis();
  }
  return p.ok;
}

bool dhtFound(const DhtPort &p) {
  return (p.ok || p.okBefore) && p.okAt != 0 && millis() - p.okAt < DHT_FOUND_MS;
}

// A candidate pin is probed unless the current setup uses it for another sensor.
bool dhtProbeAllowed(uint8_t pin) {
  if (pin == cfg.oneWirePin) return false;
  for (uint8_t i = 0; i < cfg.count; i++) {
    const Channel &ch = cfg.channels[i];
    if ((ch.type == CH_ANALOG || ch.type == CH_DIGITAL) && ch.pin == pin) return false;
  }
  return true;
}

// At boot: try every candidate pin, and once more after 2 s for those that
// did not answer (the sensor may still be starting up).
void bootDhtProbe() {
  while (millis() < DHT_BOOT_WAIT_MS) delay(10);
  bool anyFailed = false;
  for (uint8_t pin : DHT_PROBE_PINS) {
    if (!dhtProbeAllowed(pin)) continue;
    DhtPort *p = dhtPort(pin);
    if (p && !readDht(*p)) anyFailed = true;
  }
  if (anyFailed) {
    uint32_t start = millis();
    while (millis() - start < DHT_RETRY_MS) { handleSerialInput(); delay(10); }
    for (uint8_t pin : DHT_PROBE_PINS) {
      if (!dhtProbeAllowed(pin)) continue;
      DhtPort *p = dhtPort(pin);
      if (p && !p->ok) readDht(*p);
    }
  }
  for (uint8_t pin : DHT_PROBE_PINS) {
    DhtPort *p = dhtProbeAllowed(pin) ? dhtPort(pin) : nullptr;
    if (p && p->ok) Serial.printf("[SENSOR] %s terdeteksi di GPIO%u: %.1f C, %.1f %%RH\n", DHT_MODEL, pin, p->t, p->h);
  }
}

void applyConfig() {
  oneWire.begin(cfg.oneWirePin);
  sensors.begin();
  for (uint8_t i = 0; i < cfg.count; i++) {
    const Channel &ch = cfg.channels[i];
    char rom[17];
    if (ch.type == CH_DS18B20) {
      sensors.setResolution(ch.rom, 12);
      romText(ch.rom, rom);
      Serial.printf("[SENSOR] %s: DS18B20 %s %s\n", ch.key, rom, sensors.isConnected(ch.rom) ? "terhubung" : "TIDAK TERHUBUNG");
    } else if (ch.type == CH_DIGITAL) {
      pinMode(ch.pin, ch.pullMode);
      Serial.printf("[SENSOR] %s: digital GPIO%u, aktif %s\n", ch.key, ch.pin, ch.activeLow ? "LOW" : "HIGH");
    } else if (ch.type == CH_DHT) {
      if (!dhtPort(ch.pin)) Serial.printf("[SENSOR] %s: terlalu banyak pin DHT\n", ch.key);
      Serial.printf("[SENSOR] %s: %s GPIO%u, %s\n", ch.key, DHT_MODEL, ch.pin, ch.humidity ? "kelembapan" : "suhu");
    } else {
      analogSetPinAttenuation(ch.pin, ADC_11db);
      Serial.printf("[SENSOR] %s: analog GPIO%u, %.2f-%.2f V -> %.2f-%.2f\n",
                    ch.key, ch.pin, ch.vMin, ch.vMax, ch.outMin, ch.outMax);
    }
  }
  if (cfg.count == 0) Serial.println("[SENSOR] Belum ada sensor yang diatur dari website.");
}

void loadStoredConfig() {
  prefs.begin("azra", true);
  String json = prefs.getString("config", "");
  prefs.end();
  String error;
  if (json.length() > 0 && !parseConfig(json.c_str(), cfg, error)) {
    Serial.printf("[SENSOR] Pengaturan tersimpan tidak valid (%s); diabaikan.\n", error.c_str());
  }
}

float readAnalog(const Channel &ch) {
  uint32_t total = 0;
  for (int i = 0; i < ANALOG_SAMPLES; i++) total += analogReadMilliVolts(ch.pin);
  float volts = (total / (float)ANALOG_SAMPLES) / 1000.0f * ch.divider;
  // A transducer never outputs much below v_min: ~0 V means a broken wire.
  const float margin = 0.25f;
  if (volts < ch.vMin - margin || volts > ch.vMax + margin) return NAN;
  float value = ch.outMin + (volts - ch.vMin) * (ch.outMax - ch.outMin) / (ch.vMax - ch.vMin);
  float lo = min(ch.outMin, ch.outMax), hi = max(ch.outMin, ch.outMax);
  return constrain(value, lo, hi);
}

// 1 = active, 0 = not. Majority of 5 reads, so contact bounce is ignored.
float readDigital(const Channel &ch) {
  uint8_t high = 0;
  for (int i = 0; i < 5; i++) {
    if (digitalRead(ch.pin) == HIGH) high++;
    delay(2);
  }
  bool isHigh = high >= 3;
  return (isHigh != ch.activeLow) ? 1.0f : 0.0f;
}

// One value per channel; NAN = could not be read.
void readChannels(float *values) {
  bool anyTemp = false;
  for (uint8_t i = 0; i < cfg.count; i++) {
    values[i] = NAN;
    if (cfg.channels[i].type == CH_DS18B20) anyTemp = true;
  }

  // Retry the full request+read, not just the scratchpad.
  for (uint8_t attempt = 0; anyTemp && attempt < READ_ATTEMPTS; attempt++) {
    sensors.requestTemperatures();
    bool missing = false;
    for (uint8_t i = 0; i < cfg.count; i++) {
      const Channel &ch = cfg.channels[i];
      if (ch.type != CH_DS18B20 || !isnan(values[i])) continue;
      float t = sensors.getTempC(ch.rom);
      if (validTemp(t)) values[i] = t;
      else missing = true;
    }
    if (!missing) break;
    delay(100);
  }

  for (uint8_t i = 0; i < cfg.count; i++) {
    const Channel &ch = cfg.channels[i];
    if (ch.type == CH_ANALOG) values[i] = readAnalog(ch);
    else if (ch.type == CH_DIGITAL) values[i] = readDigital(ch);
    else if (ch.type == CH_DHT) {
      // Temperature and humidity share one read (the second gets the cached result).
      DhtPort *p = dhtPort(ch.pin);
      if (p && readDht(*p)) values[i] = ch.humidity ? p->h : p->t;
    }
  }
  if (simulateFault && cfg.count > 0) values[0] = NAN;
}

// Why this boot happened, for the website's "why was it offline" (2.3.0):
// a board that restarted after an outage lost power (or crashed); one that
// kept running only lost its connection.
const char* bootReasonText() {
  switch (esp_reset_reason()) {
    case ESP_RST_POWERON:  return "power_on";
    case ESP_RST_BROWNOUT: return "brownout";
    case ESP_RST_PANIC:    return "panic";
    case ESP_RST_INT_WDT:
    case ESP_RST_TASK_WDT:
    case ESP_RST_WDT:      return "watchdog";
    case ESP_RST_SW:       return "software";
    case ESP_RST_EXT:      return "external";
    default:               return "other";
  }
}

// {"mac":..,"fw":..,"code":..,"cfg":v,"onewire_pin":4,"probes":[{"rom":..,"t":..}],
//  "dht":[{"pin":25,"model":"AM2301/DHT22","t":..,"h":..}],"dht_scan":[25,26,27],
//  "boot":"power_on","uptime":s,"rssi":dBm,"ssid":..}
// Sent as the lobby hello and as the device /info (on every connect and every
// 30 s), so the website can fill in the sensors by itself: the DS18B20 probes
// on the bus and the DHT sensors found (with live values), and why the board
// was last offline. "dht_scan" lists the candidate pins that were searched
// (2.4.0; older firmware sends no "dht" at all).
void addSimsStatus(JsonDocument &doc);  // SIMS section below

String buildAnnouncement() {
  JsonDocument doc;
  doc["mac"] = macText;
  doc["fw"] = FW_VERSION;
  doc["code"] = claimCode();
  doc["cfg"] = cfg.version;
  doc["onewire_pin"] = cfg.oneWirePin;
  doc["boot"] = bootReasonText();
  doc["uptime"] = (uint32_t)(esp_timer_get_time() / 1000000ULL);  // no 49-day millis() wrap
  if (WiFi.status() == WL_CONNECTED) {
    doc["rssi"] = WiFi.RSSI();
    doc["ssid"] = WiFi.SSID();
  }
  JsonArray probes = doc["probes"].to<JsonArray>();

  oneWire.reset_search();
  sensors.begin();  // re-scan the bus: probes may have been plugged in since boot
  uint8_t found = min<uint8_t>(sensors.getDeviceCount(), MAX_PROBES);
  if (found > 0) sensors.requestTemperatures();
  for (uint8_t i = 0; i < found; i++) {
    DeviceAddress rom;
    if (!sensors.getAddress(rom, i)) continue;
    char hex[17];
    romText(rom, hex);
    JsonObject p = probes.add<JsonObject>();
    p["rom"] = hex;
    float t = sensors.getTempC(rom);
    if (validTemp(t)) p["t"] = serialized(String(t, 2));
    else p["t"] = nullptr;
  }
  // sensors.begin() above resets resolutions; restore them.
  for (uint8_t i = 0; i < cfg.count; i++) {
    if (cfg.channels[i].type == CH_DS18B20) sensors.setResolution(cfg.channels[i].rom, 12);
  }

  // DHT: the candidate pins, plus pins the setup already reads as DHT.
  JsonArray dht = doc["dht"].to<JsonArray>();
  JsonArray scanned = doc["dht_scan"].to<JsonArray>();
  uint8_t pins[MAX_DHT_PORTS];
  uint8_t pinCount = 0;
  for (uint8_t pin : DHT_PROBE_PINS) {
    if (dhtProbeAllowed(pin)) {
      pins[pinCount++] = pin;
      scanned.add(pin);
    }
  }
  for (uint8_t i = 0; i < cfg.count && pinCount < MAX_DHT_PORTS; i++) {
    if (cfg.channels[i].type != CH_DHT) continue;
    bool listed = false;
    for (uint8_t j = 0; j < pinCount; j++) listed = listed || pins[j] == cfg.channels[i].pin;
    if (!listed) pins[pinCount++] = cfg.channels[i].pin;
  }
  for (uint8_t i = 0; i < pinCount; i++) {
    DhtPort *p = dhtPort(pins[i]);
    if (!p) continue;
    readDht(*p);
    if (!dhtFound(*p)) continue;
    JsonObject d = dht.add<JsonObject>();
    d["pin"] = p->pin;
    d["model"] = DHT_MODEL;
    if (p->ok) {
      d["t"] = serialized(String(p->t, 1));
      d["h"] = serialized(String(p->h, 1));
    } else {
      d["t"] = nullptr;
      d["h"] = nullptr;
    }
  }

  if (isAdopted()) addSimsStatus(doc);

  String out;
  serializeJson(doc, out);
  return out;
}

// ================= HAND-OVER BETWEEN TASKS =================
// The loop task reads sensors; the network task owns Wi-Fi and MQTT. Each
// outgoing message is a single slot that the newest one overwrites.
SemaphoreHandle_t slotLock;
String outReading, outAnnouncement, inConfig, inSims;
bool hasOutReading = false, hasOutAnnouncement = false, hasInConfig = false, hasInSims = false;
enum SimsTest : uint8_t { SIMS_TEST_NONE, SIMS_TEST_AUTO, SIMS_TEST_PAGI, SIMS_TEST_SORE };
std::atomic<uint8_t> simsTestRequested(SIMS_TEST_NONE);  // manual send to SIMS from the website
std::atomic<bool> simsAnnounce(false);       // SIMS state changed: send /info now

// Latest value of every channel, for SIMS (written by the loop task).
struct LatestValue {
  char key[13];
  float value;    // NAN = unreadable
  uint32_t at;    // millis()
};
LatestValue latestValues[MAX_CHANNELS];
uint8_t latestCount = 0;

void putSlot(String &slot, bool &flag, const String &value) {
  xSemaphoreTake(slotLock, portMAX_DELAY);
  slot = value;
  flag = true;
  xSemaphoreGive(slotLock);
}

bool takeSlot(String &slot, bool &flag, String &value) {
  xSemaphoreTake(slotLock, portMAX_DELAY);
  bool had = flag;
  if (had) {
    value = slot;
    slot = String();
    flag = false;
  }
  xSemaphoreGive(slotLock);
  return had;
}

// ================= MQTT =================
WiFiClient mqttNet;
MQTTClient mqtt(MQTT_BUFFER);
std::atomic<bool> mqttUp(false);
std::atomic<bool> restartRequested(false);

// Login check (see the header). Network task only.
uint8_t authRejects = 0;        // device logins refused in a row
bool checkingLogin = false;     // logged into the lobby to ask about our login
uint32_t loginCheckStarted = 0;
uint32_t lastLoginCheck = 0;
bool loginCheckedBefore = false;

char topicReading[96], topicStatus[96], topicCmd[96], topicConfig[96], topicInfo[96], topicSims[96];
char topicHello[96], topicReply[96];

void buildTopics() {
  snprintf(topicReading, sizeof(topicReading), "%s/%s/reading", DEVICE_TOPIC_PREFIX, net.deviceId);
  snprintf(topicStatus, sizeof(topicStatus), "%s/%s/status", DEVICE_TOPIC_PREFIX, net.deviceId);
  snprintf(topicCmd, sizeof(topicCmd), "%s/%s/cmd", DEVICE_TOPIC_PREFIX, net.deviceId);
  snprintf(topicConfig, sizeof(topicConfig), "%s/%s/config", DEVICE_TOPIC_PREFIX, net.deviceId);
  snprintf(topicInfo, sizeof(topicInfo), "%s/%s/info", DEVICE_TOPIC_PREFIX, net.deviceId);
  snprintf(topicSims, sizeof(topicSims), "%s/%s/sims", DEVICE_TOPIC_PREFIX, net.deviceId);
  snprintf(topicHello, sizeof(topicHello), "%s/hello/%s", LOBBY_TOPIC_PREFIX, net.claim);
  snprintf(topicReply, sizeof(topicReply), "%s/reply/%s", LOBBY_TOPIC_PREFIX, net.claim);
}

// Runs inside mqtt.loop(): it must not publish, so it only records what to do.
void onMqttMessage(String &topic, String &payload) {
  if (payload.length() == 0) return;  // a cleared retained message

  if (topic == topicReply) {
    JsonDocument doc;
    const char *id = nullptr, *token = nullptr;
    if (!deserializeJson(doc, payload)) {
      id = doc["id"] | "";
      token = doc["token"] | "";
    }
    if (checkingLogin) {
      // Only an answer about our own login counts here.
      const char *forget = doc["forget"] | "";
      if (isAdopted() && strcmp(forget, net.deviceId) == 0) {
        Serial.printf("[MQTT] Perangkat %s sudah dihapus/dipindah di website: login dihapus, kembali ke mode adopsi sebagai papan baru.\n", net.deviceId);
        forgetAdoption();
        restartRequested = true;
      }
      return;
    }
    if (!id || !token || id[0] == '\0' || token[0] == '\0' || strlen(id) >= sizeof(net.deviceId) || strlen(token) >= sizeof(net.token)) {
      Serial.println("[ADOPSI] Balasan server tidak valid; diabaikan.");
      return;
    }
    saveAdoption(id, token);
    Serial.printf("[ADOPSI] Diadopsi sebagai %s. Restart...\n", id);
    restartRequested = true;
  } else if (topic == topicConfig) {
    putSlot(inConfig, hasInConfig, payload);
  } else if (topic == topicSims) {
    putSlot(inSims, hasInSims, payload);
  } else if (topic == topicCmd) {
    JsonDocument doc;
    if (deserializeJson(doc, payload)) return;
    const char *cmd = doc["cmd"] | "";
    if (strcmp(cmd, "reset") == 0) {
      Serial.println("[CMD] Perangkat dilepas dari website: login dihapus, kembali ke mode adopsi.");
      forgetAdoption();
      restartRequested = true;
    } else if (strcmp(cmd, "reboot") == 0) {
      Serial.println("[CMD] Restart diminta dari website.");
      restartRequested = true;
    } else if (strcmp(cmd, "sims_test") == 0) {
      const char *slot = doc["slot"] | "";
      uint8_t request = SIMS_TEST_AUTO;
      if (strcmp(slot, "pagi") == 0) request = SIMS_TEST_PAGI;
      else if (strcmp(slot, "sore") == 0) request = SIMS_TEST_SORE;
      else if (slot[0] != '\0') {
        Serial.println("[SIMS] Slot dari website tidak dikenal; diabaikan.");
        return;
      }
      Serial.printf("[SIMS] Kirim manual diminta dari website (slot %s).\n", slot[0] ? slot : "otomatis");
      simsTestRequested = request;
    }
  }
}

// Plain-language reason for the last failed connect (lwmqtt error/return codes).
const char* mqttFailureReason() {
  switch (mqtt.returnCode()) {
    case LWMQTT_BAD_USERNAME_OR_PASSWORD: return isAdopted() ? "token ditolak (perangkat dilepas di website?)" : "kata sandi lobby salah";
    case LWMQTT_NOT_AUTHORIZED:           return "tidak diizinkan (perangkat dinonaktifkan di website?)";
    case LWMQTT_IDENTIFIER_REJECTED:      return "ID ditolak";
    case LWMQTT_SERVER_UNAVAILABLE:       return "server tidak tersedia";
    default: break;
  }
  switch (mqtt.lastError()) {
    case LWMQTT_NETWORK_FAILED_CONNECT:   return "server tidak terjangkau (alamat salah, server mati, firewall, atau jaringan memblokir antar-perangkat)";
    case LWMQTT_NETWORK_TIMEOUT:
    case LWMQTT_MISSING_OR_WRONG_PACKET:  return "tidak ada jawaban MQTT dari alamat itu";
    case LWMQTT_NETWORK_FAILED_READ:
    case LWMQTT_NETWORK_FAILED_WRITE:     return "koneksi terputus";
    default:                              return "tidak diketahui";
  }
}

// A "name.local" server address (e.g. the laptop's own name) is resolved with
// ESPmDNS. The network stack's built-in .local lookup is not enough: it asks
// from a random port and only takes a unicast answer, but Windows answers by
// multicast to port 5353 only, so the board never learned the laptop's IP and
// could not reach the broker. The address is looked up again after a failed
// connect, because the laptop's IP changes with the network.
IPAddress mqttLocalIp;  // INADDR_NONE until a .local server was found

bool mqttHostIsLocal() {
  size_t len = strlen(net.mqttHost);
  return len > 6 && strcasecmp(net.mqttHost + len - 6, ".local") == 0;
}

void resolveLocalMqttHost() {
  static bool mdnsStarted = false;
  if (!mdnsStarted) {
    char name[16];
    snprintf(name, sizeof(name), "azra-%s", claimCode());
    mdnsStarted = MDNS.begin(name);
    if (!mdnsStarted) Serial.println("[MQTT] mDNS tidak bisa dimulai");
  }
  char host[sizeof(net.mqttHost)];
  strlcpy(host, net.mqttHost, sizeof(host));
  host[strlen(host) - 6] = '\0';  // queryHost wants the name without ".local"
  IPAddress ip = mdnsStarted ? MDNS.queryHost(host, 2000) : INADDR_NONE;
  if (ip == INADDR_NONE) {
    // Fall back to the network stack's own lookup (works on some networks).
    Serial.printf("[MQTT] %s tidak ditemukan lewat mDNS (server mati atau beda jaringan?)\n", net.mqttHost);
    mqtt.setHost(net.mqttHost, net.mqttPort);
    return;
  }
  Serial.printf("[MQTT] %s = %s\n", net.mqttHost, ip.toString().c_str());
  mqttLocalIp = ip;
  // As text: MQTTClient::setHost(IPAddress) keeps the old host name, and
  // connect() prefers the name, so the IP would never be used.
  mqtt.setHost(ip.toString().c_str(), net.mqttPort);
}

// Connects (or reconnects) as the device, or as a lobby guest before adoption.
bool ensureMqtt() {
  static bool started = false;
  static uint32_t lastAttempt = 0;
  if (mqtt.connected()) return true;
  if (started && millis() - lastAttempt < MQTT_RECONNECT_MS) return false;
  lastAttempt = millis();

  if (!started) {
    mqtt.begin(net.mqttHost, net.mqttPort, mqttNet);
    mqtt.setKeepAlive(15);
    mqtt.setTimeout(MQTT_TIMEOUT_MS);
    mqtt.onMessage(onMqttMessage);
    started = true;
  }
  if (mqttHostIsLocal() && mqttLocalIp == INADDR_NONE) resolveLocalMqttHost();

  // The lobby may not publish to the device's /status, and the broker
  // refuses a login whose Last Will it may not publish.
  bool asDevice = isAdopted() && !checkingLogin;
  if (asDevice) mqtt.setWill(topicStatus, "offline", true, 1);
  else mqtt.clearWill();

  // The MQTT client ID is always the secret claim ID, never the device ID:
  // the broker drops a connection when another one uses the same client ID,
  // so a guessable ID would let anyone with the lobby password knock a
  // device offline.
  bool ok = asDevice
      ? mqtt.connect(net.claim, net.deviceId, net.token)
      : mqtt.connect(net.claim, LOBBY_USERNAME, net.lobbyPass);
  if (!ok) {
    Serial.printf("[MQTT] Gagal terhubung ke %s:%u%s: %s (error=%d, return code=%d)\n",
                  net.mqttHost, net.mqttPort, checkingLogin ? " (lobby, cek login)" : "", mqttFailureReason(),
                  (int)mqtt.lastError(), (int)mqtt.returnCode());
    if (mqtt.lastError() == LWMQTT_NETWORK_FAILED_CONNECT) mqttLocalIp = INADDR_NONE;  // look it up again
    if (checkingLogin) {
      checkingLogin = false;  // the lobby cannot be reached either: keep the login
      authRejects = 0;
    } else if (asDevice) {
      lwmqtt_return_code_t rc = mqtt.returnCode();
      bool refused = rc == LWMQTT_BAD_USERNAME_OR_PASSWORD || rc == LWMQTT_NOT_AUTHORIZED;
      authRejects = refused ? authRejects + 1 : 0;
      if (authRejects >= AUTH_REJECTS_BEFORE_CHECK && net.lobbyPass[0] != '\0'
          && (!loginCheckedBefore || millis() - lastLoginCheck >= LOGIN_CHECK_INTERVAL_MS)) {
        Serial.println("[MQTT] Login perangkat terus ditolak; tanya website lewat lobby apakah perangkat ini masih ada.");
        checkingLogin = true;
        loginCheckedBefore = true;
        lastLoginCheck = millis();
        lastAttempt = millis() - MQTT_RECONNECT_MS;  // go to the lobby right away
      }
    }
    return false;
  }
  authRejects = 0;

  if (checkingLogin) {
    mqtt.subscribe(topicReply, 1);
    JsonDocument doc;
    doc["mac"] = macText;
    doc["fw"] = FW_VERSION;
    doc["code"] = claimCode();
    doc["device_id"] = net.deviceId;
    String out;
    serializeJson(doc, out);
    mqtt.publish(topicHello, out, false, 1);
    loginCheckStarted = millis();
    Serial.printf("[MQTT] Di lobby: menunggu jawaban website tentang %s...\n", net.deviceId);
  } else if (isAdopted()) {
    mqtt.publish(topicStatus, "online", true, 1);
    mqtt.subscribe(topicCmd, 1);
    mqtt.subscribe(topicConfig, 1);
    mqtt.subscribe(topicSims, 1);
    Serial.printf("[MQTT] Terhubung ke %s:%u sebagai %s\n", net.mqttHost, net.mqttPort, net.deviceId);
  } else {
    mqtt.subscribe(topicReply, 1);
    Serial.printf("[MQTT] Terhubung ke lobby %s:%u. Menunggu adopsi di website (kode %s, MAC %s)\n",
                  net.mqttHost, net.mqttPort, claimCode(), macText);
  }
  return true;
}

const char* wifiStatusName(wl_status_t status) {
  switch (status) {
    case WL_IDLE_STATUS:     return "IDLE";
    case WL_NO_SSID_AVAIL:   return "NO_SSID_AVAILABLE";
    case WL_CONNECT_FAILED:  return "CONNECT_FAILED";
    case WL_CONNECTION_LOST: return "CONNECTION_LOST";
    case WL_DISCONNECTED:    return "DISCONNECTED";
    case WL_CONNECTED:       return "CONNECTED";
    default:                 return "UNKNOWN";
  }
}

// Owns Wi-Fi and MQTT so sensor reading never waits on the network.
void networkWorker(void *parameter) {
  (void)parameter;
  bool wifiBeginRequested = false;
  bool wifiWasConnected = false;
  uint32_t lastWifiAttempt = 0;

  for (;;) {
    uint32_t now = millis();
    wl_status_t wifiStatus = WiFi.status();
    bool wifiConnected = wifiStatus == WL_CONNECTED;
    if (wifiConnected && !wifiWasConnected) {
      Serial.printf("[WiFi] Terhubung. IP=%s RSSI=%d dBm\n", WiFi.localIP().toString().c_str(), WiFi.RSSI());
    } else if (!wifiConnected && wifiWasConnected) {
      Serial.printf("[WiFi] Koneksi putus (%s)\n", wifiStatusName(wifiStatus));
    }
    wifiWasConnected = wifiConnected;

    if (!wifiConnected && (!wifiBeginRequested || now - lastWifiAttempt >= 10000UL)) {
      if (!wifiBeginRequested) {
        Serial.printf("[WiFi] Menghubungkan ke '%s' (kata sandi disembunyikan)\n", net.wifiSsid);
        WiFi.begin(net.wifiSsid, net.wifiPass);
      } else {
        Serial.printf("[WiFi] Belum terhubung (%s); mencoba lagi\n", wifiStatusName(wifiStatus));
        WiFi.reconnect();
      }
      wifiBeginRequested = true;
      lastWifiAttempt = now;
    }

    bool up = wifiConnected && ensureMqtt();
    if (up && checkingLogin) {
      // Only waiting for the website's answer (see onMqttMessage).
      mqtt.loop();
      if (!restartRequested && millis() - loginCheckStarted >= LOGIN_CHECK_WAIT_MS) {
        Serial.printf("[MQTT] Tidak ada jawaban: perangkat %s masih ada (mungkin dinonaktifkan). Login disimpan; coba lagi nanti.\n", net.deviceId);
        mqtt.disconnect();
        checkingLogin = false;
        authRejects = 0;
      }
      up = false;  // not logged in as the device: no readings, no /info
    } else if (up) {
      mqtt.loop();
      String message;
      if (takeSlot(outAnnouncement, hasOutAnnouncement, message)) {
        mqtt.publish(isAdopted() ? topicInfo : topicHello, message, isAdopted(), 1);
      }
      if (isAdopted() && takeSlot(outReading, hasOutReading, message)) {
        mqtt.publish(topicReading, message, false, 0);
      }
    }
    mqttUp = up;

    if (restartRequested) {
      if (mqtt.connected()) {
        // A clean disconnect skips the Last Will, so say "offline" ourselves.
        if (isAdopted() && !checkingLogin) mqtt.publish(topicStatus, "offline", true, 1);
        mqtt.disconnect();
      }
      delay(500);
      ESP.restart();
    }
    vTaskDelay(pdMS_TO_TICKS(50));
  }
}

// ================= SIMS (see the header) =================
#define SIMS_TZ               "WIB-7"          // POSIX: UTC+7, no DST
#define SIMS_TASK_STACK       12288            // HTTPClient + TLS handshake
#define SIMS_CATCHUP_MIN      120              // send at most 2 h after the slot time
#define SIMS_MAX_TRIES        6
#define SIMS_VALUE_MAX_AGE_MS 60000UL          // older sensor values are not sent
#define SIMS_HTTP_TIMEOUT_MS  10000
#define SIMS_RELOGIN_BEFORE_S (24UL * 3600UL)  // log in again when the token expires within a day
#define SIMS_DATE_RETRY_MS    600000UL         // clock from the SIMS Date header: at most every 10 min
static const uint16_t SIMS_RETRY_MIN[] = {1, 2, 5, 10, 15};

struct SimsMap {
  char key[13];
  uint32_t param;
};

struct SimsConfig {
  uint32_t v;
  bool on;
  char url[129];
  char user[65];
  char pass[129];
  uint32_t titik, lokasi;
  uint16_t pagiMin, soreMin;  // minutes after midnight, WIB
  uint8_t mapCount;
  SimsMap map[MAX_CHANNELS];
};

struct SimsResult {
  bool has;
  uint32_t at;     // epoch, 0 = clock not set
  char slot[5];    // "pagi" / "sore"
  char date[11];   // YYYY-MM-DD, empty = SIMS takes today
  bool ok;
  int code;        // HTTP status, 0 = not sent, < 0 = network error
  char msg[81];
  bool test;
  uint8_t tries;
};

SimsConfig sims = {};             // sims task only (copy for /info under simsLock)
SemaphoreHandle_t simsLock;
uint32_t simsReportedV = 0;       // under simsLock
bool simsReportedOn = false;      // under simsLock
SimsResult simsLast = {};         // under simsLock
char simsToken[129] = "";         // sims task only
uint32_t simsTokenExp = 0;        // epoch, 0 = unknown
Preferences simsPrefs;            // own handle: Preferences objects are not shared between tasks

bool clockSynced() { return time(nullptr) > 1700000000; }

// Stored by the loop task after every read.
void storeLatestValues(const float *values) {
  xSemaphoreTake(slotLock, portMAX_DELAY);
  latestCount = cfg.count;
  for (uint8_t i = 0; i < cfg.count; i++) {
    copyText(latestValues[i].key, sizeof(latestValues[i].key), cfg.channels[i].key);
    latestValues[i].value = values[i];
    latestValues[i].at = millis();
  }
  xSemaphoreGive(slotLock);
}

// "HH:MM" -> minutes after midnight, -1 when invalid.
int parseClock(const char *text) {
  int h, m;
  if (!text || sscanf(text, "%d:%d", &h, &m) != 2 || h < 0 || h > 23 || m < 0 || m > 59) return -1;
  return h * 60 + m;
}

int64_t daysFromCivil(int y, unsigned m, unsigned d) {
  y -= m <= 2;
  const int64_t era = (y >= 0 ? y : y - 399) / 400;
  const unsigned yoe = (unsigned)(y - era * 400);
  const unsigned doy = (153 * (m > 2 ? m - 3 : m + 9) + 2) / 5 + d - 1;
  const unsigned doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
  return era * 146097 + (int64_t)doe - 719468;
}

int64_t epochFromUtc(int y, int mo, int d, int h, int mi, int s) {
  return daysFromCivil(y, mo, d) * 86400 + h * 3600 + mi * 60 + s;
}

// "2027-01-14T14:03:00+07:00" (also "...Z" or with fractions) -> epoch, 0 when invalid.
uint32_t parseIsoTime(const char *text) {
  int y, mo, d, h, mi, s;
  if (!text || sscanf(text, "%d-%d-%dT%d:%d:%d", &y, &mo, &d, &h, &mi, &s) != 6) return 0;
  int64_t epoch = epochFromUtc(y, mo, d, h, mi, s);
  const char *tail = text + 19;
  while (*tail == '.' || (*tail >= '0' && *tail <= '9')) tail++;
  int oh = 0, om = 0;
  if ((*tail == '+' || *tail == '-') && sscanf(tail + 1, "%d:%d", &oh, &om) >= 1) {
    int64_t offset = oh * 3600 + om * 60;
    epoch += *tail == '+' ? -offset : offset;
  }
  return epoch > 0 ? (uint32_t)epoch : 0;
}

// "Mon, 15 Dec 2026 07:03:45 GMT" -> epoch, 0 when invalid.
uint32_t parseHttpDate(const String &text) {
  static const char *months = "JanFebMarAprMayJunJulAugSepOctNovDec";
  int d, y, h, mi, s;
  char mon[4] = "";
  if (sscanf(text.c_str(), "%*[^,], %d %3s %d %d:%d:%d", &d, mon, &y, &h, &mi, &s) != 6) return 0;
  const char *at = strstr(months, mon);
  if (!at || strlen(mon) != 3) return 0;
  return (uint32_t)epochFromUtc(y, (at - months) / 3 + 1, d, h, mi, s);
}

// Collects at most `limit` bytes of a response body (chunked or not), so a
// big error page cannot use up the memory.
class BoundedSink : public Stream {
 public:
  explicit BoundedSink(size_t limit) : limit_(limit) {}
  String text;
  size_t write(uint8_t c) override {
    if (text.length() < limit_) text += (char)c;
    return 1;
  }
  size_t write(const uint8_t *buffer, size_t size) override {
    for (size_t i = 0; i < size && text.length() < limit_; i++) text += (char)buffer[i];
    return size;
  }
  int available() override { return 0; }
  int read() override { return -1; }
  int peek() override { return -1; }

 private:
  size_t limit_;
};

// One request to SIMS. Returns the HTTP status or a negative HTTPClient error.
int simsHttp(const String &url, const String &body, const char *bearer, String &response, String *dateHeader = nullptr) {
  WiFiClient plain;
  WiFiClientSecure secure;
  bool tls = url.startsWith("https://");
  // No certificate check: SIMS runs on the hospital LAN, often with a
  // self-signed certificate. The token and password still travel encrypted.
  if (tls) secure.setInsecure();
  HTTPClient http;
  http.setConnectTimeout(SIMS_HTTP_TIMEOUT_MS);
  http.setTimeout(SIMS_HTTP_TIMEOUT_MS);
  http.setReuse(false);
  if (!http.begin(tls ? (WiFiClient &)secure : plain, url)) return HTTPC_ERROR_CONNECTION_REFUSED;
  http.addHeader("Accept", "application/json");
  if (bearer) http.addHeader("Authorization", String("Bearer ") + bearer);
  const char *headerKeys[] = {"Date"};
  if (dateHeader) http.collectHeaders(headerKeys, 1);
  int code;
  if (body.length() > 0) {
    http.addHeader("Content-Type", "application/json");
    code = http.POST(body);
  } else {
    code = http.sendRequest("HEAD");
  }
  if (code > 0) {
    if (body.length() > 0) {
      BoundedSink sink(1024);
      http.writeToStream(&sink);
      response = sink.text;
    }
    if (dateHeader) *dateHeader = http.header("Date");
  }
  http.end();
  return code;
}

// Short reason for a failed request: SIMS's own "message", else the status.
String simsReason(int code, const String &response) {
  if (code < 0) return String("jaringan: ") + HTTPClient::errorToString(code);
  JsonDocument doc;
  if (!deserializeJson(doc, response)) {
    const char *message = doc["message"] | "";
    if (message[0] != '\0') return String(message);
  }
  switch (code) {
    case 301: case 302: case 307: case 308: return "dialihkan (alamat SIMS salah?)";
    case 401: return "login ditolak";
    case 403: return "akun tidak punya akses";
    case 404: return "alamat API tidak ditemukan (alamat SIMS salah?)";
    case 419: case 422: return "data ditolak SIMS";
    case 429: return "terlalu sering, dibatasi SIMS";
    default:  return code >= 500 ? "kesalahan server SIMS" : "jawaban tidak dikenal";
  }
}

void simsForgetToken() {
  simsToken[0] = '\0';
  simsTokenExp = 0;
  simsPrefs.begin("azra", false);
  simsPrefs.remove("sims_tok");
  simsPrefs.remove("sims_exp");
  simsPrefs.end();
}

bool simsLogin(int &code, String &error) {
  JsonDocument doc;
  doc["username"] = sims.user;
  doc["password"] = sims.pass;
  doc["device_name"] = net.deviceId;
  String body, response;
  serializeJson(doc, body);
  code = simsHttp(String(sims.url) + "/api/login", body, nullptr, response);
  if (code != 200) {
    error = "login: " + simsReason(code, response);
    return false;
  }
  JsonDocument answer;
  const char *token = "";
  if (!deserializeJson(answer, response)) token = answer["token"] | "";
  if (token[0] == '\0' || strlen(token) >= sizeof(simsToken)) {
    error = "login: jawaban SIMS tidak dikenal";
    return false;
  }
  copyText(simsToken, sizeof(simsToken), token);
  simsTokenExp = parseIsoTime(answer["expires_at"] | "");
  simsPrefs.begin("azra", false);
  simsPrefs.putString("sims_tok", simsToken);
  simsPrefs.putULong("sims_exp", simsTokenExp);
  simsPrefs.end();
  Serial.println("[SIMS] Login berhasil (token disimpan, tidak ditampilkan).");
  return true;
}

bool simsTokenUsable() {
  if (simsToken[0] == '\0') return false;
  if (simsTokenExp == 0 || !clockSynced()) return true;  // unknown: SIMS answers 401 when it is not
  return (uint32_t)time(nullptr) + SIMS_RELOGIN_BEFORE_S < simsTokenExp;
}

void simsReport(const SimsResult &given) {
  SimsResult result = given;
  if (result.at == 0 && clockSynced()) result.at = (uint32_t)time(nullptr);
  xSemaphoreTake(simsLock, portMAX_DELAY);
  simsLast = result;
  xSemaphoreGive(simsLock);
  simsAnnounce = true;
  if (result.ok) {
    Serial.printf("[SIMS] Terkirim: %s %s%s\n", result.slot, result.date[0] ? result.date : "(hari ini)", result.test ? " (tes)" : "");
  } else {
    Serial.printf("[SIMS] Gagal (%d): %s\n", result.code, result.msg);
  }
}

// One send to SIMS. True when SIMS stored it.
bool simsSend(bool morning, bool test, uint8_t tries) {
  SimsResult result = {};
  result.has = true;
  result.test = test;
  result.tries = tries;
  copyText(result.slot, sizeof(result.slot), morning ? "pagi" : "sore");
  if (clockSynced()) {
    time_t now = time(nullptr);
    struct tm local;
    localtime_r(&now, &local);
    result.at = (uint32_t)now;
    strftime(result.date, sizeof(result.date), "%Y-%m-%d", &local);
  }

  JsonDocument doc;
  if (result.date[0]) doc["tanggal"] = result.date;
  doc["waktu"] = result.slot;
  doc["titik_pantau_id"] = sims.titik;
  doc["lokasi_id"] = sims.lokasi;
  JsonArray readings = doc["readings"].to<JsonArray>();
  uint8_t wanted = sims.mapCount;
  xSemaphoreTake(slotLock, portMAX_DELAY);
  for (uint8_t i = 0; i < sims.mapCount; i++) {
    for (uint8_t j = 0; j < latestCount; j++) {
      const LatestValue &lv = latestValues[j];
      if (strcmp(lv.key, sims.map[i].key) != 0) continue;
      if (!isnan(lv.value) && millis() - lv.at < SIMS_VALUE_MAX_AGE_MS) {
        JsonObject r = readings.add<JsonObject>();
        r["parameter_suhu_id"] = sims.map[i].param;
        r["nilai"] = serialized(String(lv.value, 1));
      }
      break;
    }
  }
  xSemaphoreGive(slotLock);

  if (readings.size() == 0) {
    copyText(result.msg, sizeof(result.msg), "tidak ada nilai sensor yang terbaca");
    simsReport(result);
    return false;
  }

  String body, response, error;
  serializeJson(doc, body);
  int code = 0;
  if (!simsTokenUsable() && !simsLogin(code, error)) {
    result.code = code;
    copyText(result.msg, sizeof(result.msg), error.c_str());
    simsReport(result);
    return false;
  }
  String url = String(sims.url) + "/api/data-suhu";
  code = simsHttp(url, body, simsToken, response);
  if (code == 401) {
    // Token expired or replaced: log in again and retry once.
    simsForgetToken();
    if (!simsLogin(code, error)) {
      result.code = code;
      copyText(result.msg, sizeof(result.msg), error.c_str());
      simsReport(result);
      return false;
    }
    code = simsHttp(url, body, simsToken, response);
  }

  result.code = code;
  result.ok = code == 200;
  if (!result.ok) {
    copyText(result.msg, sizeof(result.msg), simsReason(code, response).c_str());
  } else if (readings.size() < wanted) {
    snprintf(result.msg, sizeof(result.msg), "sebagian: %u dari %u sensor terbaca", (unsigned)readings.size(), (unsigned)wanted);
  }
  simsReport(result);
  return result.ok;
}

// Parses a /sims message; leaves `out` untouched when it is not valid.
bool parseSimsConfig(const char *json, SimsConfig &out, String &error) {
  JsonDocument doc;
  if (deserializeJson(doc, json)) { error = "JSON tidak valid"; return false; }
  SimsConfig next = {};
  next.v = doc["v"] | 0u;  // unsigned: "| 0" returns 0 for versions above INT32_MAX
  next.on = doc["on"] | false;
  if (!next.on) { out = next; return true; }

  const char *url = doc["url"] | "";
  const char *user = doc["user"] | "";
  const char *pass = doc["pass"] | "";
  if ((strncmp(url, "http://", 7) != 0 && strncmp(url, "https://", 8) != 0) || strlen(url) >= sizeof(next.url)) { error = "alamat SIMS tidak valid"; return false; }
  if (user[0] == '\0' || strlen(user) >= sizeof(next.user)) { error = "username SIMS tidak valid"; return false; }
  if (pass[0] == '\0' || strlen(pass) >= sizeof(next.pass)) { error = "kata sandi SIMS tidak valid"; return false; }
  copyText(next.url, sizeof(next.url), url);
  size_t len = strlen(next.url);
  while (len > 0 && next.url[len - 1] == '/') next.url[--len] = '\0';
  copyText(next.user, sizeof(next.user), user);
  copyText(next.pass, sizeof(next.pass), pass);
  next.titik = doc["titik"] | 0;
  next.lokasi = doc["lokasi"] | 0;
  if (next.titik == 0 || next.lokasi == 0) { error = "titik pantau / lokasi kosong"; return false; }
  int pagi = parseClock(doc["pagi"] | "");
  int sore = parseClock(doc["sore"] | "");
  if (pagi < 0 || sore <= pagi) { error = "jadwal tidak valid"; return false; }
  next.pagiMin = pagi;
  next.soreMin = sore;
  for (JsonObjectConst m : doc["map"].as<JsonArrayConst>()) {
    if (next.mapCount >= MAX_CHANNELS) break;
    const char *key = m["k"] | "";
    uint32_t param = m["p"] | 0;
    if (key[0] == '\0' || strlen(key) >= sizeof(next.map[0].key) || param == 0) continue;
    copyText(next.map[next.mapCount].key, sizeof(next.map[0].key), key);
    next.map[next.mapCount].param = param;
    next.mapCount++;
  }
  if (next.mapCount == 0) { error = "tidak ada sensor untuk SIMS"; return false; }
  out = next;
  return true;
}

void simsPublishState() {
  xSemaphoreTake(simsLock, portMAX_DELAY);
  simsReportedV = sims.v;
  simsReportedOn = sims.on;
  xSemaphoreGive(simsLock);
  simsAnnounce = true;
}

// /info "sims" (loop task).
void addSimsStatus(JsonDocument &doc) {
  JsonObject s = doc["sims"].to<JsonObject>();
  xSemaphoreTake(simsLock, portMAX_DELAY);
  s["v"] = simsReportedV;
  s["on"] = simsReportedOn;
  s["clock"] = clockSynced();
  if (simsLast.has) {
    JsonObject last = s["last"].to<JsonObject>();
    last["at"] = simsLast.at;
    last["slot"] = simsLast.slot;
    last["date"] = simsLast.date;
    last["ok"] = simsLast.ok;
    last["code"] = simsLast.code;
    last["msg"] = simsLast.msg;
    last["test"] = simsLast.test;
    last["try"] = simsLast.tries;
  }
  xSemaphoreGive(simsLock);
}

void loadSimsConfig() {
  simsPrefs.begin("azra", true);
  String json = simsPrefs.getString("sims", "");
  copyText(simsToken, sizeof(simsToken), simsPrefs.getString("sims_tok", "").c_str());
  simsTokenExp = simsPrefs.getULong("sims_exp", 0);
  simsPrefs.end();
  String error;
  if (json.length() > 0 && !parseSimsConfig(json.c_str(), sims, error)) {
    Serial.printf("[SIMS] Pengaturan tersimpan tidak valid (%s); diabaikan.\n", error.c_str());
  }
  simsReportedV = sims.v;
  simsReportedOn = sims.on;
  if (sims.on) {
    Serial.printf("[SIMS] Aktif: %s, user %s (kata sandi disembunyikan), pagi %02u:%02u, sore %02u:%02u\n",
                  sims.url, sims.user, sims.pagiMin / 60, sims.pagiMin % 60, sims.soreMin / 60, sims.soreMin % 60);
  }
}

// Schedule state (sims task). doneDate = YYYYMMDD of the last stored send.
uint32_t simsDoneDate[2] = {0, 0};
uint32_t simsTriesDate[2] = {0, 0};
uint8_t simsTries[2] = {0, 0};
uint32_t simsNextTryMs[2] = {0, 0};

void simsResetTries() {
  for (int i = 0; i < 2; i++) {
    simsTriesDate[i] = 0;
    simsTries[i] = 0;
    simsNextTryMs[i] = 0;
  }
}

void handleIncomingSims() {
  String json;
  if (!takeSlot(inSims, hasInSims, json)) return;
  SimsConfig next;
  String error;
  if (!parseSimsConfig(json.c_str(), next, error)) {
    Serial.printf("[SIMS] Pengaturan dari website ditolak: %s\n", error.c_str());
    return;
  }
  if (next.v == sims.v && next.v != 0) return;
  bool accountChanged = strcmp(next.url, sims.url) != 0 || strcmp(next.user, sims.user) != 0 || strcmp(next.pass, sims.pass) != 0;
  sims = next;
  simsPrefs.begin("azra", false);
  if (sims.on) simsPrefs.putString("sims", json);
  else simsPrefs.remove("sims");
  simsPrefs.end();
  if (accountChanged || !sims.on) simsForgetToken();
  simsResetTries();
  if (sims.on) {
    Serial.printf("[SIMS] Pengaturan baru: %s, user %s (kata sandi disembunyikan), pagi %02u:%02u, sore %02u:%02u\n",
                  sims.url, sims.user, sims.pagiMin / 60, sims.pagiMin % 60, sims.soreMin / 60, sims.soreMin % 60);
  } else {
    Serial.println("[SIMS] Pengiriman ke SIMS dimatikan dari website.");
  }
  simsPublishState();
}

// No NTP answer (port 123 blocked on some networks): take the time from the
// SIMS server's Date header.
void simsClockFromServer() {
  static uint32_t lastTry = 0;
  static bool tried = false;
  if (tried && millis() - lastTry < SIMS_DATE_RETRY_MS) return;
  if (millis() < 60000UL) return;  // give NTP its chance first
  tried = true;
  lastTry = millis();
  String response, date;
  int code = simsHttp(String(sims.url) + "/", "", nullptr, response, &date);
  uint32_t epoch = code > 0 ? parseHttpDate(date) : 0;
  if (epoch == 0) {
    Serial.printf("[SIMS] Jam belum tersinkron (NTP diam, jam server SIMS tidak terbaca: %d)\n", code);
    return;
  }
  struct timeval tv = {(time_t)epoch, 0};
  settimeofday(&tv, nullptr);
  Serial.println("[SIMS] Jam disetel dari server SIMS.");
  simsAnnounce = true;
}

void simsCheckSchedule() {
  time_t now = time(nullptr);
  struct tm local;
  localtime_r(&now, &local);
  uint32_t today = (local.tm_year + 1900) * 10000 + (local.tm_mon + 1) * 100 + local.tm_mday;
  int nowMin = local.tm_hour * 60 + local.tm_min;

  for (int slot = 0; slot < 2; slot++) {
    int at = slot == 0 ? sims.pagiMin : sims.soreMin;
    int window = SIMS_CATCHUP_MIN;
    if (slot == 0) window = min(window, (int)sims.soreMin - (int)sims.pagiMin);
    if (nowMin < at || nowMin >= at + window || simsDoneDate[slot] == today) continue;
    if (simsTriesDate[slot] != today) {
      simsTriesDate[slot] = today;
      simsTries[slot] = 0;
      simsNextTryMs[slot] = 0;
    }
    if (simsTries[slot] >= SIMS_MAX_TRIES) continue;
    if (simsTries[slot] > 0 && (int32_t)(millis() - simsNextTryMs[slot]) < 0) continue;
    simsTries[slot]++;
    if (simsSend(slot == 0, false, simsTries[slot])) {
      simsDoneDate[slot] = today;
      simsPrefs.begin("azra", false);
      simsPrefs.putULong(slot == 0 ? "sims_dp" : "sims_ds", today);
      simsPrefs.end();
    } else if (simsTries[slot] < SIMS_MAX_TRIES) {
      simsNextTryMs[slot] = millis() + SIMS_RETRY_MIN[simsTries[slot] - 1] * 60000UL;
      Serial.printf("[SIMS] Dicoba lagi dalam %u menit.\n", SIMS_RETRY_MIN[simsTries[slot] - 1]);
    }
  }
}

// Own task: a slow SIMS server never holds up MQTT or the sensors.
void simsWorker(void *parameter) {
  (void)parameter;
  simsPrefs.begin("azra", true);
  simsDoneDate[0] = simsPrefs.getULong("sims_dp", 0);
  simsDoneDate[1] = simsPrefs.getULong("sims_ds", 0);
  simsPrefs.end();
  bool wasSynced = false;

  for (;;) {
    handleIncomingSims();
    bool wifi = WiFi.status() == WL_CONNECTED;
    bool synced = clockSynced();
    if (synced && !wasSynced) {
      time_t now = time(nullptr);
      struct tm local;
      localtime_r(&now, &local);
      char text[24];
      strftime(text, sizeof(text), "%Y-%m-%d %H:%M", &local);
      Serial.printf("[SIMS] Jam papan: %s WIB\n", text);
      simsAnnounce = true;
    }
    wasSynced = synced;

    uint8_t testRequest = simsTestRequested.exchange(SIMS_TEST_NONE);
    if (testRequest != SIMS_TEST_NONE) {
      if (!sims.on) {
        SimsResult result = {};
        result.has = true;
        result.test = true;
        copyText(result.msg, sizeof(result.msg), "SIMS tidak aktif di papan (pengaturan belum diterima?)");
        simsReport(result);
      } else {
        bool morning = testRequest != SIMS_TEST_SORE;
        if (testRequest == SIMS_TEST_AUTO && synced) {
          time_t now = time(nullptr);
          struct tm local;
          localtime_r(&now, &local);
          morning = local.tm_hour * 60 + local.tm_min < sims.soreMin;
        }
        simsSend(morning, true, 1);
      }
    }

    if (sims.on && wifi && isAdopted()) {
      if (!synced) simsClockFromServer();
      else simsCheckSchedule();
    }
    vTaskDelay(pdMS_TO_TICKS(1000));
  }
}

// ================= SETUP / LOOP =================
uint32_t lastRead = 0;
uint32_t lastAnnounce = 0;
bool announceNow = true;
bool lastMqttUp = false;
uint32_t bootPressedSince = 0;

void checkFactoryReset() {
  if (digitalRead(SETUP_BUTTON_PIN) != LOW) {
    bootPressedSince = 0;
    return;
  }
  if (bootPressedSince == 0) {
    bootPressedSince = millis();
    Serial.println("[RESET] Tombol BOOT ditekan; tahan 10 detik untuk menghapus semua pengaturan.");
  } else if (millis() - bootPressedSince >= FACTORY_RESET_HOLD_MS) {
    Serial.println("[RESET] Semua pengaturan dihapus (Wi-Fi, server, login perangkat). Restart...");
    factoryReset();
    delay(500);
    ESP.restart();
  }
}

// A config from the website: validate, store, apply, report back via /info.
void handleIncomingConfig() {
  String json;
  if (!takeSlot(inConfig, hasInConfig, json)) return;
  SensorConfig next;
  String error;
  if (!parseConfig(json.c_str(), next, error)) {
    Serial.printf("[SENSOR] Pengaturan dari website ditolak: %s\n", error.c_str());
    return;
  }
  if (next.version == cfg.version && next.version != 0) return;  // retained copy on reconnect
  cfg = next;
  prefs.begin("azra", false);
  prefs.putString("config", json);
  prefs.end();
  Serial.printf("[SENSOR] Pengaturan baru dari website (versi %lu)\n", (unsigned long)cfg.version);
  applyConfig();
  announceNow = true;
}

String buildReading(const float *values) {
  String out = "{\"r\":[";
  for (uint8_t i = 0; i < cfg.count; i++) {
    if (i) out += ',';
    out += "{\"k\":\"";
    out += cfg.channels[i].key;
    out += "\",\"v\":";
    out += isnan(values[i]) ? String("null") : String(values[i], 2);
    out += '}';
  }
  out += ']';
  if (WiFi.status() == WL_CONNECTED) {  // Wi-Fi signal, so a weak link shows on the website
    out += ",\"rssi\":";
    out += String(WiFi.RSSI());
  }
  out += '}';
  return out;
}

void setup() {
  Serial.setRxBufferSize(1024);
  Serial.begin(115200);
  delay(500);
  Serial.printf("\n=== RS Azra IoT sensor node %s ===\n", FW_VERSION);
  Serial.println("Serial: f=simulasi sensor fault");
  slotLock = xSemaphoreCreateMutex();
  simsLock = xSemaphoreCreateMutex();

  // MAC from eFuse (works before Wi-Fi starts; WiFi.macAddress() would
  // return zeros), needed early for the USB agent's AZRA? answer.
  uint8_t mac[6];
  esp_read_mac(mac, ESP_MAC_WIFI_STA);
  snprintf(macText, sizeof(macText), "%02X:%02X:%02X:%02X:%02X:%02X",
           mac[0], mac[1], mac[2], mac[3], mac[4], mac[5]);

  loadNetConfig();
  if (!hasConnection()) {
    Serial.println("[SETUP] Belum diatur (Wi-Fi atau alamat server kosong).");
    runSetupPortal();
  } else if (setupButtonPressedAtBoot()) {
    runSetupPortal();
  }
  if (!hasConnection()) {
    // Portal timed out on an unconfigured device: restart to open it again.
    Serial.println("[SETUP] Masih belum diatur; restart untuk membuka mode setup lagi.");
    delay(1000);
    ESP.restart();
  }
  pinMode(SETUP_BUTTON_PIN, INPUT_PULLUP);

  WiFi.mode(WIFI_STA);
  // Clock for the SIMS schedule (WIB). SNTP keeps retrying in the background.
  configTzTime(SIMS_TZ, "pool.ntp.org", "time.google.com", "id.pool.ntp.org");
  buildTopics();

  if (isAdopted()) {
    loadStoredConfig();
    Serial.printf("[INFO] Perangkat %s, MAC %s, server %s:%u (token disembunyikan)\n",
                  net.deviceId, macText, net.mqttHost, net.mqttPort);
  } else {
    if (net.lobbyPass[0] == '\0') {
      Serial.println("[ADOPSI] Kata sandi lobby belum ada; pasang ulang lewat website (USB) agar bisa masuk lobby.");
    }
    Serial.printf("[ADOPSI] Belum diadopsi. MAC %s, kode adopsi %s. Buka website > Perangkat baru menunggu.\n",
                  macText, claimCode());
  }
  applyConfig();
  bootDhtProbe();

  if (isAdopted()) loadSimsConfig();

  xTaskCreatePinnedToCore(networkWorker, "iot-network", NETWORK_TASK_STACK,
                          nullptr, NETWORK_TASK_PRIORITY, nullptr, 0);
  xTaskCreatePinnedToCore(simsWorker, "iot-sims", SIMS_TASK_STACK,
                          nullptr, NETWORK_TASK_PRIORITY, nullptr, 0);
}

void loop() {
  handleSerialInput();
  checkFactoryReset();
  handleIncomingConfig();

  // Announce on every (re)connect and then every ANNOUNCE_INTERVAL_MS.
  bool up = mqttUp;
  if (up && !lastMqttUp) announceNow = true;
  if (simsAnnounce.exchange(false)) announceNow = true;
  lastMqttUp = up;
  if (announceNow || millis() - lastAnnounce >= ANNOUNCE_INTERVAL_MS) {
    announceNow = false;
    lastAnnounce = millis();
    putSlot(outAnnouncement, hasOutAnnouncement, buildAnnouncement());
  }

  if (!isAdopted() || cfg.count == 0 || millis() - lastRead < cfg.intervalMs) {
    delay(10);
    return;
  }
  lastRead = millis();

  float values[MAX_CHANNELS];
  readChannels(values);
  storeLatestValues(values);
  putSlot(outReading, hasOutReading, buildReading(values));

  for (uint8_t i = 0; i < cfg.count; i++) {
    if (isnan(values[i])) Serial.printf("%s=INVALID ", cfg.channels[i].key);
    else Serial.printf("%s=%.2f ", cfg.channels[i].key, values[i]);
  }
  Serial.printf(" mqtt=%s\n", up ? "OK" : "-");
}
