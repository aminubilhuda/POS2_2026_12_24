<?php

namespace App\Services;

use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LicenseService
{
    public function getDeviceId(): string
    {
        $stored = Setting::getValue('license_device_id');
        if ($stored) {
            return $stored;
        }

        $hardwareUuid = $this->detectHardwareUuid();
        $fingerprintSource = $hardwareUuid
            ? "HW|{$hardwareUuid}"
            : implode('|', [
                php_uname('n'),
                php_uname('m'),
                PHP_OS_FAMILY,
                base_path(),
            ]);

        $deviceId = strtoupper(substr(hash('sha256', $fingerprintSource), 0, 16));
        Setting::setValue('license_device_id', $deviceId);

        return $deviceId;
    }

    private function detectHardwareUuid(): ?string
    {
        if (app()->runningUnitTests()) {
            return null;
        }

        $raw = null;

        if (PHP_OS_FAMILY === 'Windows') {
            $raw = @shell_exec('powershell -NoProfile -Command "(Get-CimInstance Win32_ComputerSystemProduct).UUID" 2>NUL');
            if (! $raw) {
                $wmic = @shell_exec('wmic csproduct get uuid 2>NUL');
                if (is_string($wmic) && preg_match('/([0-9A-Fa-f]{8}-[0-9A-Fa-f-]{27})/', $wmic, $m)) {
                    $raw = $m[1];
                }
            }
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            $out = @shell_exec('ioreg -rd1 -c IOPlatformExpertDevice 2>/dev/null');
            if (is_string($out) && preg_match('/"IOPlatformUUID"\s*=\s*"([^"]+)"/', $out, $m)) {
                $raw = $m[1];
            }
        }

        if (! is_string($raw)) {
            return null;
        }

        $uuid = strtoupper(trim($raw));
        $invalid = ['', 'FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF', '00000000-0000-0000-0000-000000000000'];

        if (in_array($uuid, $invalid, true) || strlen($uuid) < 8) {
            return null;
        }

        return $uuid;
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $deviceId = $this->getDeviceId();
        $now = now();

        // Track first seen and detect clock rollback for 14-day demo protection
        $firstSeenRaw = Setting::getValue('license_first_seen_at');
        if (! $firstSeenRaw) {
            Setting::setValue('license_first_seen_at', $now->toIso8601String());
            $firstSeen = $now->copy();
        } else {
            $firstSeen = Carbon::parse($firstSeenRaw);
        }

        $lastSeenRaw = Setting::getValue('license_last_seen_at');
        $clockTampered = false;
        if ($lastSeenRaw) {
            $lastSeen = Carbon::parse($lastSeenRaw);
            // Allow 10 minutes tolerance for minor NTP drift
            if ($now->lt($lastSeen->copy()->subMinutes(10))) {
                $clockTampered = true;
            }
        }
        if (! $clockTampered) {
            Setting::setValue('license_last_seen_at', $now->toIso8601String());
        }

        // Check if activated license exists & still matches device + valid Ed25519 signature
        $savedCode = Setting::getValue('license_activation_code');
        if ($savedCode) {
            $verified = $this->verifyActivationCode($savedCode, $deviceId);
            if ($verified['valid']) {
                $maxTerminals = max(1, (int) ($verified['payload']['max_terminals'] ?? 1));

                return [
                    'status' => 'active',
                    'is_valid' => true,
                    'device_id' => $deviceId,
                    'license_payload' => $verified['payload'],
                    'max_terminals' => $maxTerminals,
                    'demo_days_remaining' => 0,
                    'clock_tampered' => false,
                ];
            }
        }

        $demoDays = (int) config('pos.demo_days', 14);
        $expiresAt = $firstSeen->copy()->addDays($demoDays);
        $daysRemaining = max(0, (int) ceil($now->diffInSeconds($expiresAt, false) / 86400));
        $demoValid = ! $clockTampered && $now->lte($expiresAt);

        return [
            'status' => $clockTampered ? 'clock_tampered' : ($demoValid ? 'demo' : 'expired'),
            'is_valid' => $demoValid,
            'device_id' => $deviceId,
            'max_terminals' => (int) config('pos.demo_max_terminals', 3),
            'demo_expires_at' => $expiresAt->toIso8601String(),
            'demo_days_remaining' => $demoValid ? $daysRemaining : 0,
            'clock_tampered' => $clockTampered,
        ];
    }

    public function maxTerminals(): int
    {
        return max(1, (int) ($this->status()['max_terminals'] ?? 1));
    }

    /**
     * Format kode aktivasi: base64url(payloadJson) . "." . base64url(ed25519Signature)
     * Payload JSON minimal: { "device_id": "...", "customer": "...", "edition": "v1", "expires_at": null|"YYYY-MM-DD" }
     *
     * @return array{valid: bool, error?: string, payload?: array<string, mixed>}
     */
    public function verifyActivationCode(string $code, ?string $expectedDeviceId = null): array
    {
        $publicKeyB64 = (string) config('pos.license_public_key', '');
        if ($publicKeyB64 === '') {
            return ['valid' => false, 'error' => 'Public key lisensi belum dikonfigurasi.'];
        }

        $publicKey = base64_decode($publicKeyB64, true);
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return ['valid' => false, 'error' => 'Format public key Ed25519 tidak valid.'];
        }

        $parts = explode('.', trim($code));
        if (count($parts) !== 2) {
            return ['valid' => false, 'error' => 'Format kode aktivasi tidak valid.'];
        }

        $payloadBytes = $this->base64UrlDecode($parts[0]);
        $signature = $this->base64UrlDecode($parts[1]);

        if ($payloadBytes === false || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return ['valid' => false, 'error' => 'Kode aktivasi rusak atau tidak lengkap.'];
        }

        if (! sodium_crypto_sign_verify_detached($signature, $payloadBytes, $publicKey)) {
            return ['valid' => false, 'error' => 'Tanda tangan Ed25519 lisensi tidak valid.'];
        }

        $payload = json_decode($payloadBytes, true);
        if (! is_array($payload)) {
            return ['valid' => false, 'error' => 'Isi lisensi tidak dapat dibaca.'];
        }

        $deviceId = $expectedDeviceId ?? $this->getDeviceId();
        if (($payload['device_id'] ?? '') !== $deviceId) {
            return ['valid' => false, 'error' => 'Kode aktivasi tidak cocok dengan ID perangkat ini.'];
        }

        if (! empty($payload['expires_at']) && now()->gt(Carbon::parse($payload['expires_at'])->endOfDay())) {
            return ['valid' => false, 'error' => 'Masa berlaku lisensi telah berakhir.'];
        }

        return ['valid' => true, 'payload' => $payload];
    }

    /**
     * @return array<string, mixed>
     */
    public function activate(string $activationCode): array
    {
        $result = $this->verifyActivationCode($activationCode);
        if (! $result['valid']) {
            throw ValidationException::withMessages([
                'activation_code' => [$result['error'] ?? 'Kode aktivasi tidak valid.'],
            ]);
        }

        Setting::setValue('license_activation_code', trim($activationCode));
        Setting::setValue('license_activated_at', now()->toIso8601String());

        return $this->status();
    }

    /**
     * Prosedur pindah perangkat: menonaktifkan lisensi di perangkat ini dan menghasilkan kode bukti lepas perangkat.
     *
     * @return array<string, mixed>
     */
    public function deactivateForTransfer(): array
    {
        $deviceId = $this->getDeviceId();
        $code = Setting::getValue('license_activation_code');
        if (! $code) {
            throw ValidationException::withMessages([
                'license' => ['Perangkat ini belum memiliki lisensi aktif untuk dipindahkan.'],
            ]);
        }

        $transferReceipt = 'XFER-'.$deviceId.'-'.strtoupper(Str::random(8)).'-'.now()->format('YmdHis');
        Setting::setValue('license_activation_code', '');
        Setting::setValue('license_last_transfer_receipt', $transferReceipt);

        return [
            'device_id' => $deviceId,
            'transfer_receipt' => $transferReceipt,
            'deactivated_at' => now()->toIso8601String(),
        ];
    }

    private function base64UrlDecode(string $input): string|false
    {
        $remainder = strlen($input) % 4;
        if ($remainder) {
            $input .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode(strtr($input, '-_', '+/'), true);
    }
}
