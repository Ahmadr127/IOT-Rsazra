<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Local USB agent (php artisan usb:watch)
    |--------------------------------------------------------------------------
    |
    | ESP32 boards plugged into the PC that runs this website show up on
    | "Pasang via USB" while `php artisan usb:watch` runs. It starts the agent
    | program (draftkodeiot/usb-agent) in local mode with a config it writes
    | itself; nobody creates or downloads an agent.
    |
    */

    // Folder of the agent program. Used when USB_AGENT_COMMAND is empty: its
    // .venv python (else `python` on PATH) runs azra_agent.py; without a
    // script there, dist\azra-usb-agent\azra-usb-agent.exe.
    'dir' => env('USB_AGENT_DIR') ?: base_path('../draftkodeiot/usb-agent'),

    // Full command instead of the above, e.g. "C:\agent\azra-usb-agent.exe".
    // usb:watch adds: --local --config <file> --parent-pid <pid>
    'command' => env('USB_AGENT_COMMAND', ''),

    // Address the local agent downloads the firmware from (this website as
    // seen from the same PC).
    'website_url' => env('USB_AGENT_WEBSITE_URL') ?: 'http://127.0.0.1:8000',

    // esptool.exe for the local agent; empty = the agent looks beside itself,
    // in dist\, in PlatformIO (%USERPROFILE%\.platformio) and on PATH.
    'esptool' => env('USB_AGENT_ESPTOOL', ''),

];
