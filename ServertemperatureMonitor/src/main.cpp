#include <Arduino.h>

// RS Azra - Monitoring AC Server | ESP32 sensor node
// Board : ESP32 DevKit
// Lib   : OneWire, DallasTemperature, MQTT (256dpi), WiFiManager
//
// "Dumb sensor, smart server": this device only reads the INLET and OUTLET
// DS18B20 sensors and publishes the readings over MQTT. The website decides
// NORMAL / ALARM / SENSOR_FAULT from the rules on its Settings page.
// The previous version with the on-device state machine and Helpdesk
// integration is kept in legacy/main_with_state_machine.cpp.txt.
//
// Connection settings (Wi-Fi, device ID, token, server) are entered in the
// AZRA-SETUP portal and saved in flash; secrets.ini only gives optional
// first-boot defaults.

#include <OneWire.h>
#include <DallasTemperature.h>
#include <WiFi.h>
#include <MQTT.h>
#include <Preferences.h>
#include <WiFiManager.h>
#include <atomic>

#ifndef IOT_WIFI_SSID
#define IOT_WIFI_SSID ""
#endif
#ifndef IOT_WIFI_PASSWORD
#define IOT_WIFI_PASSWORD ""
#endif
#ifndef IOT_REGISTRY_TOKEN
#define IOT_REGISTRY_TOKEN ""
#endif
#ifndef IOT_MQTT_HOST
#define IOT_MQTT_HOST ""
#endif
#ifndef IOT_MQTT_PORT
#define IOT_MQTT_PORT 1883
#endif

// ================= CONFIG =================
#define ONE_WIRE_PIN 4
#define DEFAULT_DEVICE_ID "AC-SERVER-01"

// TODO: konfirmasi mapping lewat tes korek api (panasin satu probe, lihat yang naik)
DeviceAddress ADDR_INLET  = {0x28, 0xB6, 0x41, 0xDC, 0x00, 0x00, 0x00, 0x9C};
DeviceAddress ADDR_OUTLET = {0x28, 0x29, 0x80, 0xD8, 0x00, 0x00, 0x00, 0xE8};

#define READ_INTERVAL_MS  2000UL  // one reading published every interval
#define READ_ATTEMPTS     3       // full request+read retries per interval

#define MQTT_TOPIC_PREFIX "rsazra/devices"
#define MQTT_RECONNECT_MS 5000UL
#define MQTT_TIMEOUT_MS   4000

#define SETUP_AP_NAME "AZRA-SETUP"
#define SETUP_BUTTON_PIN 0             // BOOT button on the DevKit
#define SETUP_BUTTON_WINDOW_MS 3000UL  // press BOOT within this time after power-on
#define SETUP_PORTAL_TIMEOUT_S 300     // portal closes after 5 min without input

#define NETWORK_TASK_STACK 8192
#define NETWORK_TASK_PRIORITY 1

// ================= CONNECTION SETTINGS =================
struct NetConfig {
  char wifiSsid[33];
  char wifiPass[65];
  char deviceId[41];
  char token[65];
  char mqttHost[64];
  uint16_t mqttPort;
};

NetConfig net = {};
Preferences prefs;

void copyText(char *dst, size_t size, const char *src) {
  snprintf(dst, size, "%s", src ? src : "");
}

void loadConfig() {
  prefs.begin("azra", true);
  copyText(net.wifiSsid, sizeof(net.wifiSsid), prefs.getString("wifi_ssid", IOT_WIFI_SSID).c_str());
  copyText(net.wifiPass, sizeof(net.wifiPass), prefs.getString("wifi_pass", IOT_WIFI_PASSWORD).c_str());
  copyText(net.deviceId, sizeof(net.deviceId), prefs.getString("device_id", DEFAULT_DEVICE_ID).c_str());
  copyText(net.token, sizeof(net.token), prefs.getString("token", IOT_REGISTRY_TOKEN).c_str());
  copyText(net.mqttHost, sizeof(net.mqttHost), prefs.getString("mqtt_host", IOT_MQTT_HOST).c_str());
  net.mqttPort = prefs.getUShort("mqtt_port", IOT_MQTT_PORT);
  prefs.end();
}

void saveConfig() {
  prefs.begin("azra", false);
  prefs.putString("wifi_ssid", net.wifiSsid);
  prefs.putString("wifi_pass", net.wifiPass);
  prefs.putString("device_id", net.deviceId);
  prefs.putString("token", net.token);
  prefs.putString("mqtt_host", net.mqttHost);
  prefs.putUShort("mqtt_port", net.mqttPort);
  prefs.end();
}

bool isConfigured() {
  return net.wifiSsid[0] != '\0' && net.token[0] != '\0' && net.mqttHost[0] != '\0';
}

bool setupButtonPressedAtBoot() {
  pinMode(SETUP_BUTTON_PIN, INPUT_PULLUP);
  Serial.printf("[SETUP] Tekan tombol BOOT dalam %lu detik untuk masuk mode setup...\n",
                (unsigned long)(SETUP_BUTTON_WINDOW_MS / 1000));
  uint32_t start = millis();
  while (millis() - start < SETUP_BUTTON_WINDOW_MS) {
    if (digitalRead(SETUP_BUTTON_PIN) == LOW) return true;
    delay(20);
  }
  return false;
}

// Opens the "AZRA-SETUP" Wi-Fi network with a form for Wi-Fi, device ID,
// token and server address. Blocks until saved or timed out; on a timeout
// with nothing submitted the stored settings are left as they were.
void runSetupPortal() {
  bool submitted = false;
  char portText[6];
  snprintf(portText, sizeof(portText), "%u", net.mqttPort);
  WiFiManager wm;
  WiFiManagerParameter pHeader("<p><b>Server RS Azra IoT</b><br>Salin nilai dari halaman perangkat di website.</p>");
  WiFiManagerParameter pDevice("device_id", "ID perangkat", net.deviceId, sizeof(net.deviceId) - 1);
  WiFiManagerParameter pToken("token", "Token (kosongkan bila tidak diganti)", "", sizeof(net.token) - 1, "type='password'");
  WiFiManagerParameter pHost("mqtt_host", "Alamat server", net.mqttHost, sizeof(net.mqttHost) - 1);
  WiFiManagerParameter pPort("mqtt_port", "Port", portText, 5);
  wm.addParameter(&pHeader);
  wm.addParameter(&pDevice);
  wm.addParameter(&pToken);
  wm.addParameter(&pHost);
  wm.addParameter(&pPort);
  wm.setTitle("RS Azra IoT");
  wm.setConfigPortalTimeout(SETUP_PORTAL_TIMEOUT_S);
  wm.setBreakAfterConfig(true);  // save our fields even if the Wi-Fi test fails
  wm.setSaveConfigCallback([&submitted]() { submitted = true; });
  wm.setSaveParamsCallback([&submitted]() { submitted = true; });

  Serial.printf("[SETUP] Mode setup: sambungkan HP ke Wi-Fi '%s', lalu buka http://192.168.4.1\n", SETUP_AP_NAME);
  wm.startConfigPortal(SETUP_AP_NAME);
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
  if (strlen(pDevice.getValue()) > 0) copyText(net.deviceId, sizeof(net.deviceId), pDevice.getValue());
  if (strlen(pToken.getValue()) > 0) copyText(net.token, sizeof(net.token), pToken.getValue());
  if (strlen(pHost.getValue()) > 0) copyText(net.mqttHost, sizeof(net.mqttHost), pHost.getValue());
  int port = atoi(pPort.getValue());
  if (port > 0 && port <= 65535) net.mqttPort = port;
  saveConfig();
  Serial.printf("[SETUP] Tersimpan: Wi-Fi '%s', perangkat %s, server %s:%u (token disembunyikan)\n",
                net.wifiSsid, net.deviceId, net.mqttHost, net.mqttPort);
}

// ================= SENSORS =================
OneWire oneWire(ONE_WIRE_PIN);
DallasTemperature sensors(&oneWire);

struct Reading {
  float inlet;
  float outlet;
  bool inletValid;
  bool outletValid;
};

// Software-only fault test from the serial monitor: f = toggle, i/o = pick sensor.
bool simulateFault = false;
uint8_t simulatedSensor = 1;  // 1 = INLET, 2 = OUTLET

bool validTemp(float t) {
  return t != DEVICE_DISCONNECTED_C && t != 85.0f && t >= -20.0f && t <= 100.0f;
}

// Satu siklus baca: retry full request+read, bukan cuma baca ulang scratchpad.
Reading readSensors() {
  Reading r = {NAN, NAN, false, false};
  for (uint8_t i = 0; i < READ_ATTEMPTS && !(r.inletValid && r.outletValid); i++) {
    sensors.requestTemperatures();
    if (!r.inletValid)  { float t = sensors.getTempC(ADDR_INLET);  if (validTemp(t)) { r.inlet = t;  r.inletValid = true; } }
    if (!r.outletValid) { float t = sensors.getTempC(ADDR_OUTLET); if (validTemp(t)) { r.outlet = t; r.outletValid = true; } }
    if (!(r.inletValid && r.outletValid)) delay(100);
  }
  if (simulateFault) {
    if (simulatedSensor == 1) r.inletValid = false;
    else                      r.outletValid = false;
  }
  return r;
}

void handleSerialCommands() {
  while (Serial.available()) {
    char command = Serial.read();
    if (command == 'f' || command == 'F') {
      simulateFault = !simulateFault;
      Serial.printf("[SIM] Sensor fault simulation %s (%s)\n",
                    simulateFault ? "ON" : "OFF", simulatedSensor == 1 ? "INLET" : "OUTLET");
    } else if (command == 'i' || command == 'I') {
      simulatedSensor = 1;
      Serial.println("[SIM] Selected sensor: INLET");
    } else if (command == 'o' || command == 'O') {
      simulatedSensor = 2;
      Serial.println("[SIM] Selected sensor: OUTLET");
    }
  }
}

// Latest reading for the network task. Only the newest one matters, so it is
// a single slot that each reading overwrites, not a queue.
portMUX_TYPE readingMux = portMUX_INITIALIZER_UNLOCKED;
Reading pendingReading = {};
bool readingPending = false;

void publishReading(const Reading &r) {
  portENTER_CRITICAL(&readingMux);
  pendingReading = r;
  readingPending = true;
  portEXIT_CRITICAL(&readingMux);
}

bool takeReading(Reading &r) {
  bool available = false;
  portENTER_CRITICAL(&readingMux);
  if (readingPending) {
    r = pendingReading;
    readingPending = false;
    available = true;
  }
  portEXIT_CRITICAL(&readingMux);
  return available;
}

// ================= MQTT =================
// Topics: <prefix>/<device>/reading (QoS 0, every interval),
// /status ("online" retained; "offline" is the Last Will the broker publishes
// if the device disappears), /cmd (reserved for commands).
// The network task owns the MQTT client; other tasks read mqttUp instead.
WiFiClient mqttNet;
MQTTClient mqtt(256);
std::atomic<bool> mqttUp(false);

char topicReading[96], topicStatus[96], topicCmd[96];

void buildTopics() {
  snprintf(topicReading, sizeof(topicReading), "%s/%s/reading", MQTT_TOPIC_PREFIX, net.deviceId);
  snprintf(topicStatus, sizeof(topicStatus), "%s/%s/status", MQTT_TOPIC_PREFIX, net.deviceId);
  snprintf(topicCmd, sizeof(topicCmd), "%s/%s/cmd", MQTT_TOPIC_PREFIX, net.deviceId);
}

void onMqttMessage(String &topic, String &payload) {
  Serial.printf("[MQTT] Command received on %s: %s\n", topic.c_str(), payload.c_str());
}

// Plain-language reason for the last failed connect (lwmqtt error/return codes).
const char* mqttFailureReason() {
  switch (mqtt.returnCode()) {
    case LWMQTT_BAD_USERNAME_OR_PASSWORD: return "token salah (atur ulang lewat mode setup)";
    case LWMQTT_NOT_AUTHORIZED:           return "perangkat belum terdaftar di server atau dinonaktifkan";
    case LWMQTT_IDENTIFIER_REJECTED:      return "ID perangkat ditolak";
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

// A "name.local" server address needs no extra code: the ESP32 network stack
// resolves .local names with mDNS on every connect, so the server's IP may
// change (office Wi-Fi vs hotspot) without reconfiguring the device.

// Connects (or reconnects) to the broker. Returns true when connected.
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
    mqtt.setWill(topicStatus, "offline", true, 1);
    mqtt.onMessage(onMqttMessage);
    started = true;
  }

  if (!mqtt.connect(net.deviceId, net.deviceId, net.token)) {
    Serial.printf("[MQTT] Gagal terhubung ke %s:%u: %s (error=%d, return code=%d)\n",
                  net.mqttHost, net.mqttPort, mqttFailureReason(),
                  (int)mqtt.lastError(), (int)mqtt.returnCode());
    return false;
  }
  mqtt.publish(topicStatus, "online", true, 1);
  mqtt.subscribe(topicCmd, 1);
  Serial.printf("[MQTT] Terhubung ke %s:%u sebagai %s\n", net.mqttHost, net.mqttPort, net.deviceId);
  return true;
}

void sendReading(const Reading &r) {
  char inlet[16], outlet[16], payload[96];
  if (r.inletValid) snprintf(inlet, sizeof(inlet), "%.2f", r.inlet);
  else snprintf(inlet, sizeof(inlet), "null");
  if (r.outletValid) snprintf(outlet, sizeof(outlet), "%.2f", r.outlet);
  else snprintf(outlet, sizeof(outlet), "null");
  snprintf(payload, sizeof(payload), "{\"temperature_in\":%s,\"temperature_out\":%s}", inlet, outlet);
  mqtt.publish(topicReading, payload, false, 0);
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
  WiFi.mode(WIFI_STA);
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
    if (up) {
      mqtt.loop();
      Reading r;
      if (takeReading(r)) sendReading(r);
    }
    mqttUp = up;
    vTaskDelay(pdMS_TO_TICKS(50));
  }
}

// ================= SETUP / LOOP =================
uint32_t lastRead = 0;

void setup() {
  Serial.begin(115200);
  delay(500);
  Serial.println("\n=== RS Azra AC Monitor (sensor node) ===");
  Serial.println("Serial: f=simulasi sensor fault, i=INLET, o=OUTLET");

  loadConfig();
  if (!isConfigured()) {
    Serial.println("[SETUP] Belum diatur (Wi-Fi, token, atau alamat server kosong).");
    runSetupPortal();
  } else if (setupButtonPressedAtBoot()) {
    runSetupPortal();
  }
  if (!isConfigured()) {
    // Portal timed out on an unconfigured device: restart to open it again.
    Serial.println("[SETUP] Masih belum diatur; restart untuk membuka mode setup lagi.");
    delay(1000);
    ESP.restart();
  }
  buildTopics();

  sensors.begin();
  sensors.setResolution(ADDR_INLET, 12);
  sensors.setResolution(ADDR_OUTLET, 12);
  Serial.printf("Sensor di bus: %u\n", sensors.getDeviceCount());
  Serial.printf("INLET  terdaftar: %s\n", sensors.isConnected(ADDR_INLET)  ? "YA" : "TIDAK");
  Serial.printf("OUTLET terdaftar: %s\n", sensors.isConnected(ADDR_OUTLET) ? "YA" : "TIDAK");
  Serial.printf("[MQTT] Perangkat %s, server %s:%u, topik %s/%s/... (token disembunyikan)\n",
                net.deviceId, net.mqttHost, net.mqttPort, MQTT_TOPIC_PREFIX, net.deviceId);

  xTaskCreatePinnedToCore(networkWorker, "iot-network", NETWORK_TASK_STACK,
                          nullptr, NETWORK_TASK_PRIORITY, nullptr, 0);
}

void loop() {
  handleSerialCommands();
  if (millis() - lastRead < READ_INTERVAL_MS) {
    delay(10);
    return;
  }
  lastRead = millis();

  Reading r = readSensors();
  publishReading(r);

  Serial.print("in=");
  if (r.inletValid) Serial.printf("%.2f", r.inlet); else Serial.print("INVALID");
  Serial.print(" out=");
  if (r.outletValid) Serial.printf("%.2f", r.outlet); else Serial.print("INVALID");
  Serial.print(" dT=");
  if (r.inletValid && r.outletValid) Serial.printf("%.2f", r.inlet - r.outlet); else Serial.print("INVALID");
  Serial.printf("  mqtt=%s\n", mqttUp ? "OK" : "-");
}
