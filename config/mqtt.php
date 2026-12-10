<?php

return [

    /*
    |--------------------------------------------------------------------------
    | MQTT broker (Mosquitto)
    |--------------------------------------------------------------------------
    |
    | Devices publish to "<topic_prefix>/<identifier>/reading|status".
    | The website connects with the broker's dynamic-security admin account:
    | it listens to every device topic and to the adoption lobby, and creates
    | one broker account per adopted device (username = device identifier,
    | password = device API token).
    |
    */

    'host' => env('MQTT_HOST', '127.0.0.1'),

    'port' => (int) env('MQTT_PORT', 1883),

    'username' => env('MQTT_USERNAME'),

    'password' => env('MQTT_PASSWORD'),

    'topic_prefix' => env('MQTT_TOPIC_PREFIX', 'rsazra/devices'),

    'client_id' => env('MQTT_CLIENT_ID', 'iot-management'),

    // Boards that are not adopted yet log in with this shared account. It may
    // only announce itself and read its own reply (see BrokerAccounts).
    'lobby_prefix' => env('MQTT_LOBBY_PREFIX', 'rsazra/lobby'),

    'lobby_username' => env('MQTT_LOBBY_USERNAME', 'lobby'),

    'lobby_password' => env('MQTT_LOBBY_PASSWORD'),

    // USB agents (PCs where new boards are plugged in) report their COM ports
    // on <agents_prefix>/<agent id>/ports and take commands on /cmd.
    'agents_prefix' => env('MQTT_AGENTS_PREFIX', 'rsazra/agents'),

    // Address devices use to reach the broker (IP or hostname.local). Only the
    // starting value: the Settings page can change it.
    'public_host' => env('MQTT_PUBLIC_HOST', ''),

    // "Hapus" on an online device: time (ms) the board gets to act on the
    // reset before its broker login is deleted (which disconnects it).
    'delete_grace_ms' => (int) env('MQTT_DELETE_GRACE_MS', 1500),

];
