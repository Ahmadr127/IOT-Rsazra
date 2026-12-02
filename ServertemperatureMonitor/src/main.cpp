#include <Arduino.h>

// RS Azra - Monitoring AC Server | ESP32 IoT event integration
// Board : ESP32 DevKit
// Lib   : OneWire, DallasTemperature
// Isi   : alamat hardcode, handling sensor error, logika alarm + debounce,
//         heartbeat and asynchronous HTTP event delivery.

#include <OneWire.h>
#include <DallasTemperature.h>
#include <WiFi.h>
#include <HTTPClient.h>

#ifndef IOT_WIFI_SSID
#define IOT_WIFI_SSID ""
#endif
#ifndef IOT_WIFI_PASSWORD
#define IOT_WIFI_PASSWORD ""
#endif
#ifndef IOT_API_URL
#define IOT_API_URL ""
#endif
#ifndef IOT_API_KEY
#define IOT_API_KEY ""
#endif

// ================= CONFIG =================
#define ONE_WIRE_PIN 4

// Software-only sensor failure test. Set to 1 for one automatic timed simulation.
#define SIMULATE_SENSOR_FAULT 0
// Select the sensor to fail when simulation is enabled: 1 = INLET, 2 = OUTLET.
#define SIMULATED_SENSOR 1
// Wait after setup before starting the automatic simulation, then disable it
// after this duration. The normal sensor recovery logic runs on real readings.
#define SENSOR_FAULT_SIM_START_DELAY_MS 5000UL
#define SENSOR_FAULT_SIM_DURATION_MS    60000UL

// TODO: konfirmasi mapping lewat tes korek api (panasin satu probe, lihat yang naik)
DeviceAddress ADDR_INLET  = {0x28, 0xB6, 0x41, 0xDC, 0x00, 0x00, 0x00, 0x9C};
DeviceAddress ADDR_OUTLET = {0x28, 0x29, 0x80, 0xD8, 0x00, 0x00, 0x00, 0xE8};

// TODO: ambang ini PLACEHOLDER. Kalibrasi pakai data asli ruang server + konfirmasi ke pihak IT.
// Asumsi: INLET = udara balik/ruangan (hangat), OUTLET = udara keluar AC (dingin).
#define TEMP_HIGH_C     30.0f   // suhu ruangan di atas ini = abnormal
#define DELTA_MIN_C      3.0f   // selisih INLET - OUTLET di bawah ini = AC nggak mendinginkan

// Ubah ke 0 buat mode produksi
#define TEST_MODE 1

#if TEST_MODE
  #define SAMPLE_MS      2000UL
  #define CONFIRM_MS    20000UL   // 20 dtk abnormal terus -> ALARM
  #define CLEAR_MS      20000UL   // 20 dtk normal terus  -> RESOLVED
  #define HEARTBEAT_MS  15000UL
#else
  #define SAMPLE_MS      5000UL
  #define CONFIRM_MS   300000UL   // 5 menit
  #define CLEAR_MS     300000UL   // 5 menit
  #define HEARTBEAT_MS 600000UL   // 10 menit
#endif

#define FAULT_AFTER_BAD   5   // gagal berturut-turut sebelum dianggap SENSOR_FAULT
#define RECOVER_AFTER_OK  3   // sukses berturut-turut buat keluar dari SENSOR_FAULT
#define READ_ATTEMPTS     3   // retry per siklus sebelum dihitung bad

#define DEVICE_ID "AC-SERVER-01"
#define EVENT_QUEUE_CAPACITY 12
#define HTTP_RETRY_LIMIT 3
#define NETWORK_TASK_STACK 8192
#define NETWORK_TASK_PRIORITY 1

// ================= STATE =================
OneWire oneWire(ONE_WIRE_PIN);
DallasTemperature sensors(&oneWire);

enum State { ST_NORMAL, ST_ALARM, ST_SENSOR_FAULT };
State state = ST_NORMAL;

float tIn = NAN, tOut = NAN;
uint8_t badIn = 0, badOut = 0;      // gagal berturut-turut
uint8_t okStreak = 0;               // sukses berturut-turut (buat recovery)
bool latestOkIn = false, latestOkOut = false;
bool sensorFaultReported = false;
bool simulateSensorFault = false;
uint8_t simulatedSensor = SIMULATED_SENSOR;
uint32_t setupAt = 0;
uint32_t simulationStartedAt = 0;
bool automaticSimulationStarted = false;
uint32_t abnormalSince = 0, normalSince = 0;
uint32_t lastSample = 0, lastBeat = 0;

struct EventRecord {
  char type[20];
  char detail[80];
  char state[20];
  float inlet;
  float outlet;
  float delta;
  bool inletValid;
  bool outletValid;
  bool deltaValid;
};

EventRecord eventQueue[EVENT_QUEUE_CAPACITY];
uint8_t queueHead = 0, queueCount = 0;
portMUX_TYPE eventQueueMux = portMUX_INITIALIZER_UNLOCKED;

// ================= HELPERS =================
const char* stateName(State s) {
  switch (s) {
    case ST_NORMAL:       return "NORMAL";
    case ST_ALARM:        return "ALARM";
    default:              return "SENSOR_FAULT";
  }
}

void printTemperature(bool valid, float temperature) {
  if (valid) Serial.printf("%.2f", temperature);
  else       Serial.print("INVALID");
}

bool isHeartbeat(const EventRecord &event) {
  return strcmp(event.type, "HEARTBEAT") == 0;
}

bool enqueueEvent(const EventRecord &event) {
  bool accepted = false;
  bool droppedHeartbeat = false;
  portENTER_CRITICAL(&eventQueueMux);
  if (queueCount < EVENT_QUEUE_CAPACITY) {
    eventQueue[(queueHead + queueCount) % EVENT_QUEUE_CAPACITY] = event;
    ++queueCount;
    accepted = true;
  } else if (!isHeartbeat(event)) {
    // Evict the oldest heartbeat first; preserve transition/fault events.
    for (uint8_t i = 0; i < queueCount; ++i) {
      uint8_t index = (queueHead + i) % EVENT_QUEUE_CAPACITY;
      if (isHeartbeat(eventQueue[index])) {
        for (uint8_t j = i; j + 1 < queueCount; ++j) {
          eventQueue[(queueHead + j) % EVENT_QUEUE_CAPACITY] =
              eventQueue[(queueHead + j + 1) % EVENT_QUEUE_CAPACITY];
        }
        --queueCount;
        droppedHeartbeat = true;
        break;
      }
    }
    if (queueCount < EVENT_QUEUE_CAPACITY) {
      eventQueue[(queueHead + queueCount) % EVENT_QUEUE_CAPACITY] = event;
      ++queueCount;
      accepted = true;
    }
  }
  portEXIT_CRITICAL(&eventQueueMux);

  if (droppedHeartbeat) Serial.println("[QUEUE] Dropped oldest HEARTBEAT to retain important event");
  if (!accepted) Serial.printf("[QUEUE] REJECTED %s: queue full of important events\n", event.type);
  return accepted;
}

bool dequeueEvent(EventRecord &event) {
  bool available = false;
  portENTER_CRITICAL(&eventQueueMux);
  if (queueCount > 0) {
    event = eventQueue[queueHead];
    queueHead = (queueHead + 1) % EVENT_QUEUE_CAPACITY;
    --queueCount;
    available = true;
  }
  portEXIT_CRITICAL(&eventQueueMux);
  return available;
}

// Capture the event-time readings, then let a separate task handle all I/O.
void sendEvent(const char* type, const char* detail) {
  Serial.printf("[EVENT] %-14s | %s | in=", type, detail);
  printTemperature(latestOkIn, tIn);
  Serial.print(" out=");
  printTemperature(latestOkOut, tOut);
  Serial.print(" dT=");
  if (latestOkIn && latestOkOut) Serial.printf("%.2f", tIn - tOut);
  else                           Serial.print("INVALID");
  Serial.println();

  EventRecord event = {};
  snprintf(event.type, sizeof(event.type), "%s", type);
  snprintf(event.detail, sizeof(event.detail), "%s", detail ? detail : "");
  snprintf(event.state, sizeof(event.state), "%s", stateName(state));
  event.inletValid = latestOkIn;
  event.outletValid = latestOkOut;
  event.deltaValid = latestOkIn && latestOkOut;
  event.inlet = tIn;
  event.outlet = tOut;
  event.delta = event.deltaValid ? tIn - tOut : NAN;
  enqueueEvent(event);
}

bool makePayload(const EventRecord &event, char *payload, size_t capacity) {
  char inlet[20], outlet[20], delta[20];
  if (event.inletValid) snprintf(inlet, sizeof(inlet), "%.2f", event.inlet);
  else snprintf(inlet, sizeof(inlet), "null");
  if (event.outletValid) snprintf(outlet, sizeof(outlet), "%.2f", event.outlet);
  else snprintf(outlet, sizeof(outlet), "null");
  if (event.deltaValid) snprintf(delta, sizeof(delta), "%.2f", event.delta);
  else snprintf(delta, sizeof(delta), "null");
  int written = snprintf(payload, capacity,
      "{\"device_id\":\"%s\",\"event_type\":\"%s\",\"state\":\"%s\","
      "\"temperature_in\":%s,\"temperature_out\":%s,\"delta\":%s,\"details\":\"%s\"}",
      DEVICE_ID, event.type, event.state, inlet, outlet, delta, event.detail);
  return written > 0 && static_cast<size_t>(written) < capacity;
}

const char* wifiStatusName(wl_status_t status) {
  switch (status) {
    case WL_IDLE_STATUS:     return "IDLE";
    case WL_NO_SSID_AVAIL:   return "NO_SSID_AVAILABLE";
    case WL_SCAN_COMPLETED:  return "SCAN_COMPLETED";
    case WL_CONNECTED:       return "CONNECTED";
    case WL_CONNECT_FAILED:  return "CONNECT_FAILED";
    case WL_CONNECTION_LOST: return "CONNECTION_LOST";
    case WL_DISCONNECTED:    return "DISCONNECTED";
    default:                 return "UNKNOWN";
  }
}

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
      Serial.printf("[WiFi] Connected. IP=%s RSSI=%d dBm\n",
                    WiFi.localIP().toString().c_str(), WiFi.RSSI());
    } else if (!wifiConnected && wifiWasConnected) {
      Serial.printf("[WiFi] Connection lost. Status=%s (%d)\n",
                    wifiStatusName(wifiStatus), static_cast<int>(wifiStatus));
    }
    wifiWasConnected = wifiConnected;

    if (!wifiConnected && IOT_WIFI_SSID[0] != '\0' &&
        (!wifiBeginRequested || now - lastWifiAttempt >= 10000UL)) {
      if (!wifiBeginRequested) {
        Serial.printf("[WiFi] Connecting to SSID '%s' (password hidden)\n", IOT_WIFI_SSID);
        WiFi.begin(IOT_WIFI_SSID, IOT_WIFI_PASSWORD);
      } else {
        Serial.printf("[WiFi] Previous attempt did not connect (status=%s / %d); reconnecting to SSID '%s'\n",
                      wifiStatusName(wifiStatus), static_cast<int>(wifiStatus), IOT_WIFI_SSID);
        WiFi.reconnect();
        Serial.printf("[WiFi] Reconnection requested; current status=%s (%d)\n",
                      wifiStatusName(WiFi.status()), static_cast<int>(WiFi.status()));
      }
      wifiBeginRequested = true;
      lastWifiAttempt = now;
    }

    EventRecord event;
    if (wifiConnected && IOT_API_URL[0] != '\0' &&
        IOT_API_KEY[0] != '\0' && dequeueEvent(event)) {
      Serial.printf("[NET] HTTP gate: Wi-Fi connected (status=%s); attempting POST for %s\n",
                    wifiStatusName(wifiStatus), event.type);
      bool delivered = false;
      for (uint8_t attempt = 0; attempt < HTTP_RETRY_LIMIT && !delivered; ++attempt) {
        if (WiFi.status() != WL_CONNECTED) {
          Serial.printf("[NET] HTTP retry gate denied for %s: Wi-Fi status=%s\n",
                        event.type, wifiStatusName(WiFi.status()));
          break;
        }
        char payload[320];
        if (!makePayload(event, payload, sizeof(payload))) break;
        HTTPClient http;
        http.setConnectTimeout(1200);
        http.setTimeout(1500);
        if (http.begin(IOT_API_URL)) {
          http.addHeader("Content-Type", "application/json");
          http.addHeader("X-IOT-API-Key", IOT_API_KEY);
          int status = http.POST(reinterpret_cast<uint8_t*>(payload), strlen(payload));
          delivered = status >= 200 && status < 300;
          http.end();
          if (delivered) Serial.printf("[HTTP] %s delivered (HTTP %d)\n", event.type, status);
          else Serial.printf("[HTTP] %s attempt %u failed (HTTP %d)\n", event.type, attempt + 1, status);
        } else {
          Serial.printf("[HTTP] %s could not initialize request\n", event.type);
        }
        if (!delivered && attempt + 1 < HTTP_RETRY_LIMIT) vTaskDelay(pdMS_TO_TICKS(500U << attempt));
      }
      if (!delivered) Serial.printf("[HTTP] Dropped %s after %u attempts\n", event.type, HTTP_RETRY_LIMIT);
    }
    vTaskDelay(pdMS_TO_TICKS(100));
  }
}

bool validTemp(float t) {
  return t != DEVICE_DISCONNECTED_C && t != 85.0f && t >= -20.0f && t <= 100.0f;
}

// Satu siklus baca: retry full request+read, bukan cuma baca ulang scratchpad.
void sampleSensors(bool &okIn, bool &okOut) {
  okIn = okOut = false;
  for (uint8_t i = 0; i < READ_ATTEMPTS && !(okIn && okOut); i++) {
    sensors.requestTemperatures();
    if (!okIn)  { float t = sensors.getTempC(ADDR_INLET);  if (validTemp(t)) { tIn = t;  okIn = true; } }
    if (!okOut) { float t = sensors.getTempC(ADDR_OUTLET); if (validTemp(t)) { tOut = t; okOut = true; } }
    if (!(okIn && okOut)) delay(100);
  }
}

void handleSerialCommands() {
  while (Serial.available()) {
    char command = Serial.read();
    if (command == 'f' || command == 'F') {
      simulateSensorFault = !simulateSensorFault;
      Serial.printf("[SIM] Sensor fault simulation %s (%s)\n",
                    simulateSensorFault ? "ON" : "OFF",
                    simulatedSensor == 1 ? "INLET" : "OUTLET");
    } else if (command == 'i' || command == 'I') {
      simulatedSensor = 1;
      Serial.println("[SIM] Selected sensor: INLET");
    } else if (command == 'o' || command == 'O') {
      simulatedSensor = 2;
      Serial.println("[SIM] Selected sensor: OUTLET");
    }
  }
}

void setState(State s, const char* why) {
  if (s == state) return;
  Serial.printf("[STATE] %s -> %s\n", stateName(state), stateName(s));
  state = s;
  sendEvent(stateName(s), why);
}

// ================= SETUP / LOOP =================
void setup() {
  Serial.begin(115200);
  delay(500);
  Serial.println("\n=== AC Monitor Tahap 2 (offline) ===");
  Serial.printf("Simulasi SENSOR_FAULT: %s (%s); Serial: f=toggle, i=INLET, o=OUTLET\n",
                SIMULATE_SENSOR_FAULT ? "AUTO (menunggu)" : "OFF",
                simulatedSensor == 1 ? "INLET" : "OUTLET");
  Serial.printf("Durasi simulasi otomatis: %lu ms setelah jeda %lu ms\n",
                (unsigned long)SENSOR_FAULT_SIM_DURATION_MS,
                (unsigned long)SENSOR_FAULT_SIM_START_DELAY_MS);
  sensors.begin();
  sensors.setResolution(ADDR_INLET, 12);
  sensors.setResolution(ADDR_OUTLET, 12);

  Serial.printf("Sensor di bus: %u\n", sensors.getDeviceCount());
  Serial.printf("INLET  terdaftar: %s\n", sensors.isConnected(ADDR_INLET)  ? "YA" : "TIDAK");
  Serial.printf("OUTLET terdaftar: %s\n", sensors.isConnected(ADDR_OUTLET) ? "YA" : "TIDAK");
  Serial.printf("Ambang: TEMP_HIGH=%.1f  DELTA_MIN=%.1f  (TEST_MODE=%d)\n",
                TEMP_HIGH_C, DELTA_MIN_C, TEST_MODE);
  setupAt = millis();
  if (IOT_WIFI_SSID[0] == '\0') Serial.println("[NET] Wi-Fi not configured; set secrets.ini before testing");
  if (IOT_API_URL[0] == '\0' || IOT_API_KEY[0] == '\0')
    Serial.println("[NET] API URL/key not configured; event delivery is disabled");
  xTaskCreatePinnedToCore(networkWorker, "iot-network", NETWORK_TASK_STACK,
                          nullptr, NETWORK_TASK_PRIORITY, nullptr, 0);
}

void loop() {
  handleSerialCommands();
  uint32_t now = millis();

#if SIMULATE_SENSOR_FAULT
  if (!automaticSimulationStarted && now - setupAt >= SENSOR_FAULT_SIM_START_DELAY_MS) {
    automaticSimulationStarted = true;
    simulationStartedAt = now;
    simulateSensorFault = true;
    Serial.printf("[SIM] Automatic %s sensor fault started for %lu ms\n",
                  simulatedSensor == 1 ? "INLET" : "OUTLET",
                  (unsigned long)SENSOR_FAULT_SIM_DURATION_MS);
  }
  if (automaticSimulationStarted && simulateSensorFault &&
      now - simulationStartedAt >= SENSOR_FAULT_SIM_DURATION_MS) {
    simulateSensorFault = false;
    Serial.println("[SIM] Automatic sensor fault ended; evaluating physical readings");
  }
#endif

  if (now - lastSample >= SAMPLE_MS) {
    lastSample = now;

    sampleSensors(latestOkIn, latestOkOut);

    // Mask validity after real sensor reads; temperature values remain untouched.
    if (simulateSensorFault) {
      if (simulatedSensor == 1) latestOkIn = false;
      else                      latestOkOut = false;
    }

    if (latestOkIn) badIn = 0;
    else if (badIn < 255) ++badIn;
    if (latestOkOut) badOut = 0;
    else if (badOut < 255) ++badOut;
    okStreak = (latestOkIn && latestOkOut) ? okStreak + 1 : 0;

    bool sensorDead = (badIn >= FAULT_AFTER_BAD) || (badOut >= FAULT_AFTER_BAD);
    if (okStreak >= RECOVER_AFTER_OK) sensorFaultReported = false;

    if (sensorDead) {
      // Data nggak bisa dipercaya: jangan hitung dT, jangan bikin alarm AC.
      abnormalSince = normalSince = 0;
      const char* fault = badIn >= FAULT_AFTER_BAD ? "INLET gagal baca" : "OUTLET gagal baca";
      if (state == ST_ALARM) {
        if (!sensorFaultReported) sendEvent("SENSOR_FAULT", fault);
        sensorFaultReported = true;
      } else {
        setState(ST_SENSOR_FAULT, fault);
      }
    }
    else {
      // In ALARM, SENSOR_FAULT is an event overlay; wait for three valid
      // cycles before trusting temperatures and restarting AC evaluation.
      // Keep ST_SENSOR_FAULT until AC condition debounce selects the next state.
      bool awaitingAlarmSensorRecovery = state == ST_ALARM && sensorFaultReported;
      bool sensorsRecovered = okStreak >= RECOVER_AFTER_OK;
      if ((state != ST_SENSOR_FAULT || sensorsRecovered) &&
          !awaitingAlarmSensorRecovery &&
          latestOkIn && latestOkOut) {
        float dT = tIn - tOut;
        bool abnormal = (tIn > TEMP_HIGH_C) || (dT < DELTA_MIN_C);

        if (abnormal) {
          normalSince = 0;
          if (abnormalSince == 0) abnormalSince = now;
          if (state != ST_ALARM && now - abnormalSince >= CONFIRM_MS) {
            setState(ST_ALARM, tIn > TEMP_HIGH_C ? "suhu ruangan tinggi" : "dT terlalu kecil");
          }
        } else {
          abnormalSince = 0;
          if (normalSince == 0) normalSince = now;
          if ((state == ST_ALARM || state == ST_SENSOR_FAULT) &&
              now - normalSince >= CLEAR_MS) {
            setState(ST_NORMAL, "kembali normal");
          }
        }
      } else if (state != ST_ALARM || !awaitingAlarmSensorRecovery) {
        abnormalSince = 0;
        normalSince = 0;
      }
    }

    Serial.print("in=");
    printTemperature(latestOkIn, tIn);
    Serial.print(" out=");
    printTemperature(latestOkOut, tOut);
    Serial.print(" dT=");
    if (latestOkIn && latestOkOut) Serial.printf("%.2f", tIn - tOut);
    else                           Serial.print("INVALID");
    Serial.printf("  badIn=%u badOut=%u  state=%s\n",
                  badIn, badOut, stateName(state));
  }

  if (now - lastBeat >= HEARTBEAT_MS) {
    lastBeat = now;
    sendEvent("HEARTBEAT", stateName(state));
  }
}
