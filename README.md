# IoT Device Management

A Laravel application for registering and monitoring the RS Azra IoT temperature devices. Devices publish raw temperatures over MQTT (Mosquitto); the website decides NORMAL / ALARM / SENSOR_FAULT with each device's own rules, keeps history, and updates open pages live through Laravel Reverb.

## Requirements

- PHP 8.3 or newer within the Laravel 12 supported range
- Composer
- PostgreSQL
- Node.js and npm

## Local setup

1. Create the PostgreSQL database configured in `.env` (default: `iot_management`), and a separate `iot_management_test` database for the test suite.
2. Set the PostgreSQL username and password in `.env`.
3. Install PHP and frontend dependencies:

   ```sh
   composer install
   npm install
   npm run build
   ```

4. Generate an application key if `.env` does not already have one, then apply migrations:

   ```sh
   php artisan key:generate
   php artisan migrate
   ```

5. Start the three processes (each in its own terminal):

   ```sh
   php artisan serve --host=0.0.0.0 --port=8000
   php artisan reverb:start
   php artisan mqtt:listen
   ```

   Restart `mqtt:listen` after code changes; it is long-running.

Tests always run against `iot_management_test` (set in `phpunit.xml`) and refuse to run against any database whose name does not end in `_test`, because they reset the database.

All application pages require login. Guests are redirected to the login page. On an empty users table, the first account registered at `/register` becomes Admin; registration closes afterward. This initial account requires only a username and password. Passwords must be non-empty and have no minimum length.

If the users table already contains accounts, the migration generates each username from the part of its email address before `@` (adding a suffix if needed), preserves existing passwords, makes email optional, and assigns the `viewer` role. Promote an existing account with:

```sh
php artisan iot:user-role your-username admin
```

To create or reset the initial Admin directly, run this command and enter the password at its hidden prompts:

```sh
php artisan iot:bootstrap-admin admin
```

Admins can create additional accounts with only a username and password, choose their role, and update existing roles from the **Pengguna** page. Roles are `admin`, `operator`, and `viewer`; the last Admin cannot be demoted.

Registering a device creates its MQTT broker account (username = device identifier, password = the token shown once). The identifier cannot be changed afterwards.

## Application areas

- `app/Console/Commands/MqttListen.php` — receives device readings and online/offline status
- `app/Services/DeviceIngest.php` — stores readings and decides each device's condition
- `app/Services/ReadingSummaries.php` — hourly summaries and retention
- `app/Services/Mqtt/BrokerAccounts.php` — device accounts on the broker
- `resources/views` — Blade web interface
