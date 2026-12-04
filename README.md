# IoT Device Management

A separate Laravel application for managing IoT devices. The current foundation provides username/password authentication, basic role-based access control, and a placeholder dashboard. Device registration, telemetry ingestion, device APIs, and command handling are planned for later stages.

## Requirements

- PHP 8.3 or newer within the Laravel 12 supported range
- Composer
- PostgreSQL
- Node.js and npm

## Local setup

1. Create the PostgreSQL database configured in `.env` (default: `iot_device_management`).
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

5. Start the local server:

   ```sh
   php artisan serve
   ```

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

The device registry supports device identity and metadata management. It does not communicate with `AC-SERVER-01`, receive telemetry, or report connectivity yet. Apply pending migrations with `php artisan migrate` before opening the device registry.

## Application areas

- `app/Domain/Devices` — future device registration and management domain
- `app/Domain/Telemetry` — future telemetry and event domain
- `app/Domain/Commands` — future reusable command domain
- `app/Http/Controllers/Api` — future device API endpoints, grouped by area
- `resources/views` — Blade web interface
