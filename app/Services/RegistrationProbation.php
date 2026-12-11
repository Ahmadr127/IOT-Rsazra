<?php

namespace App\Services;

use App\Models\Device;
use App\Models\RegistrationCancellation;
use App\Models\UsbInstallIntent;
use Illuminate\Support\Facades\Log;
use Throwable;

// Probation after registration ("Daftarkan" and "Pasang & daftarkan"): a new
// device needs a sensor that reads steadily (valid, without a gap, for
// STEADY_SECONDS; an unstable analog input does not count) within
// config('devices.registration_probation_seconds') of being online. Otherwise no sensor works (cable, pin, wrong sensor) and the
// registration is cancelled: the device is deleted like "Hapus" (the online
// board gets a reset, forgets its login and comes back to "Perangkat baru
// menunggu" as a new board) and the reason is kept for its lobby row.
//
// The clock only runs while the board is heard: it starts when the device
// is online and sending, stops when it goes quiet or offline, and starts
// again from zero when it is back. A board that is off is not a board
// without sensors, so it is never cancelled for being offline.
//
// One steady sensor ends probation for good; sensors that do
// not work then just show SENSOR_FAULT. A board replaced onto an existing
// record ("Gantikan papan") has no probation: that record has history.
class RegistrationProbation
{
    public const REASON = 'Tidak ada sensor terbaca, cek kabel/pin';

    /** A sensor must read without a gap this long; one lucky value of a floating input is not enough. */
    public const STEADY_SECONDS = 10;

    /** Broker unreachable while cancelling: try again this much later. */
    private const RETRY_SECONDS = 30;

    public function __construct(private DeviceAdoption $adoption) {}

    public static function seconds(): int
    {
        return max(10, (int) config('devices.registration_probation_seconds', 60));
    }

    /**
     * Heard recently enough to count: readings come every interval, and
     * every reading (also one with only unreadable sensors) refreshes
     * last_seen_at. Stricter than Device::isOnline (which allows minutes),
     * so a board that lost power is not taken for one without sensors.
     */
    public static function isHeard(Device $device): bool
    {
        $quiet = max(15, 3 * intdiv($device->reading_interval_ms ?: 2000, 1000));

        return $device->is_enabled
            && $device->connection_status === 'online'
            && $device->last_seen_at !== null
            && $device->last_seen_at->gte(now()->subSeconds($quiet));
    }

    /**
     * From a reading (DeviceIngest, after its stability check): a configured
     * sensor with a trusted value that has read without a gap for
     * STEADY_SECONDS ends probation. Fills $device; saved by the caller.
     *
     * @param  array<string, ?float>  $values
     */
    public static function noteReading(Device $device, array $values): void
    {
        if (! $device->onProbation()) {
            return;
        }
        $steady = now()->subSeconds(self::STEADY_SECONDS);
        if ($device->channels->contains(fn ($c) => ($values[$c->key] ?? null) !== null
            && $c->valid_since !== null && $c->valid_since->lte($steady))) {
            $device->forceFill(['probation_started_at' => null, 'probation_until' => null]);
            Log::info("{$device->identifier}: sensor terbaca, masa pemeriksaan pendaftaran selesai.");
        }
    }

    /** From /status: offline stops the clock. Fills $device; saved by the caller. */
    public static function noteConnection(Device $device, bool $online): void
    {
        if ($device->onProbation() && ! $online) {
            $device->probation_until = null;
        }
    }

    /** Runs in mqtt:listen every few seconds: starts, stops and ends the clocks. */
    public function check(): void
    {
        $devices = Device::query()->whereNotNull('probation_started_at')->with('channels')->get();
        foreach ($devices as $device) {
            try {
                $this->checkOne($device);
            } catch (Throwable $e) {
                Log::error("Registration probation of {$device->identifier}: ".$e->getMessage());
            }
        }
    }

    private function checkOne(Device $device): void
    {
        if (! self::isHeard($device)) {
            if ($device->probation_until !== null) {
                $device->forceFill(['probation_until' => null])->save();
            }

            return;
        }
        if ($device->probation_until === null) {
            $device->forceFill(['probation_until' => now()->addSeconds(self::seconds())])->save();

            return;
        }
        if (now()->gte($device->probation_until)) {
            $this->cancel($device);
        }
    }

    /** Ends the registration: the device goes, the board returns to the lobby. */
    public function cancel(Device $device): void
    {
        $intents = UsbInstallIntent::query()->where('device_id', $device->id)->pluck('id');
        $name = $device->name;
        $mac = $device->mac_address;

        try {
            $this->adoption->delete($device);
        } catch (Throwable $e) {
            // Nothing was deleted (broker first); try again later.
            $device->forceFill(['probation_until' => now()->addSeconds(self::RETRY_SECONDS)])->save();
            throw $e;
        }

        if ($mac !== null) {
            RegistrationCancellation::query()->updateOrCreate(
                ['mac_address' => strtoupper($mac)],
                ['device_name' => mb_substr($name, 0, 150), 'reason' => self::REASON, 'cancelled_at' => now()],
            );
        }
        UsbInstallIntent::query()->whereKey($intents)->update([
            'status' => 'failed',
            'failed_step' => 'register',
            'message' => self::stepMessage(),
            'finished_at' => now(),
        ]);
        Log::warning("Pendaftaran {$name} ({$device->identifier}, {$mac}) dibatalkan: ".self::REASON.'.');
    }

    /** What the "Pasang & daftarkan" stepper shows on its register step. */
    public static function stepMessage(): string
    {
        return 'Pendaftaran dibatalkan: '.self::REASON.'. Tidak ada satu pun sensor yang terbaca stabil '
            .self::STEADY_SECONDS.' detik dalam '.self::seconds().' detik setelah papan tersambung. Papan kembali ke Perangkat baru menunggu.';
    }
}
