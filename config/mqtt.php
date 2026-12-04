<?php

return [

    /*
    |--------------------------------------------------------------------------
    | MQTT broker (Mosquitto)
    |--------------------------------------------------------------------------
    |
    | Devices publish to "<topic_prefix>/<identifier>/reading|event|status".
    | The website connects with the broker's dynamic-security admin account:
    | it listens to every device topic and creates one broker account per
    | device (username = device identifier, password = device API token).
    |
    */

    'host' => env('MQTT_HOST', '127.0.0.1'),

    'port' => (int) env('MQTT_PORT', 1883),

    'username' => env('MQTT_USERNAME'),

    'password' => env('MQTT_PASSWORD'),

    'topic_prefix' => env('MQTT_TOPIC_PREFIX', 'rsazra/devices'),

    'client_id' => env('MQTT_CLIENT_ID', 'iot-management'),

];
