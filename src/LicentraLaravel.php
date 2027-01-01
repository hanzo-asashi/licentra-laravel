<?php

declare(strict_types=1);

namespace Licentra\LicentraLaravel;

use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Licentra\LicentraLaravel\Management\ManagementApiClient;
use Licentra\LicentraLaravel\Support\CryptoVerifier;
use Licentra\LicentraLaravel\Support\HwidGenerator;

class LicentraLaravel
{
    private string $baseUrl;

    private string $licenseKey;

    private ?string $publicKey;

    private bool $verifySsl;

    public function __construct(?string $baseUrl = null, ?string $licenseKey = null, ?string $publicKey = null, ?bool $verifySsl = null)
    {
        $this->baseUrl = rtrim($baseUrl ?? (string) config('licentra-laravel.url', 'https://licentra.test'), '/');
        $this->licenseKey = $licenseKey ?? (string) config('licentra-laravel.license_key', '');
        $this->publicKey = $publicKey ?? config('licentra-laravel.public_key');
        $this->verifySsl = $verifySsl ?? (bool) config('licentra-laravel.verify_ssl', true);
    }

    /** @var (callable(): string)|null */
    private static mixed $licenseKeyResolver = null;

    /**
     * Register a custom resolver callback for dynamic license key resolution (e.g. multi-tenant apps).
     *
     * @param  callable(): string  $resolver
     */
    public static function resolveLicenseKeyUsing(callable $resolver): void
    {
        self::$licenseKeyResolver = $resolver;
    }

    /**
     * Get the effective license key for the current request context.
     */
    public function getLicenseKey(): string
    {
        if (self::$licenseKeyResolver !== null && empty($this->licenseKey)) {
            return (string) (self::$licenseKeyResolver)();
        }

        return $this->licenseKey;
    }

    /**
     * Create a scoped Licentra instance for a specific license key.
     */
    public function forLicenseKey(string $licenseKey): self
    {
        $clone = clone $this;
        $clone->licenseKey = $licenseKey;

        return $clone;
    }

    /**
     * Create a scoped Licentra instance for a specific tenant object or array.
     */
    public function forTenant(mixed $tenant, string $licenseKeyAttribute = 'license_key'): self
    {
        /** @var string $key */
        $key = is_array($tenant)
            ? ($tenant[$licenseKeyAttribute] ?? '')
            : (data_get($tenant, $licenseKeyAttribute) ?? '');

        return $this->forLicenseKey((string) $key);
    }

    /**
     * Set or override the license key dynamically.
     */
    public function setLicenseKey(string $licenseKey): self
    {
        $this->licenseKey = $licenseKey;

        return $this;
    }

    /**
     * Set or override public key.
     */
    public function setPublicKey(?string $publicKey): self
    {
        $this->publicKey = $publicKey;

        return $this;
    }

    /**
     * Get current public key, optionally forcing a refresh from server.
     */
    public function getPublicKey(bool $forceRefresh = false): ?string
    {
        if (empty($this->publicKey) || $forceRefresh) {
            if (! $forceRefresh) {
                $keyPath = config('licentra-laravel.public_key_path');
                if (is_string($keyPath) && $keyPath !== '' && File::exists($keyPath)) {
                    $this->publicKey = trim(File::get($keyPath));

                    return $this->publicKey;
                }

                $cachedKey = Cache::get('licentra_public_key');
                if (is_string($cachedKey) && $cachedKey !== '') {
                    $this->publicKey = $cachedKey;

                    return $this->publicKey;
                }
            }

            try {
                $response = Http::withOptions(['verify' => $this->verifySsl])
                    ->withHeaders(['Accept' => 'application/json'])
                    ->get("{$this->baseUrl}/api/license/public-key");

                if ($response->successful()) {
                    /** @var string|null $pubKey */
                    $pubKey = $response->json('public_key');
                    $this->publicKey = $pubKey;

                    if (! empty($pubKey)) {
                        Cache::put('licentra_public_key', $pubKey, (int) config('licentra-laravel.cache_ttl', 3600));
                    }
                }
            } catch (Exception $e) {
                // Ignore fetch error if offline
            }
        }

        return $this->publicKey;
    }

    /**
     * Get a client wrapper for the Sanctum-authenticated Developer Management REST API (v1).
     */
    public function management(?string $apiToken = null): ManagementApiClient
    {
        $token = $apiToken ?? (string) config('licentra-laravel.api_token', '');
        $timeout = (int) config('licentra-laravel.api_timeout', 15);

        return new ManagementApiClient(
            baseUrl: $this->baseUrl,
            apiToken: $token,
            verifySsl: $this->verifySsl,
            timeoutSeconds: $timeout,
        );
    }

    /**
     * Check Licentra server health status.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function health(): array
    {
        $response = Http::withOptions(['verify' => $this->verifySsl])
            ->timeout(5)
            ->withHeaders(['Accept' => 'application/json'])
            ->get("{$this->baseUrl}/api/health");

        if ($response->failed()) {
            throw new Exception((string) $response->json('message', "Server health check failed with HTTP {$response->status()}"));
        }

        /** @var array<string, mixed> */
        return $response->json() ?? [];
    }

    /**
     * Request a self-serve trial license from the Licentra server.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function requestTrial(
        string $email,
        string $name,
        ?string $product = null,
        ?string $company = null,
        ?string $phone = null,
        ?string $domain = null,
    ): array {
        $productSlug = $product ?? (string) config('licentra-laravel.product_slug', '');

        $response = Http::withOptions(['verify' => $this->verifySsl])
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->post("{$this->baseUrl}/api/license/trial", array_filter([
                'product' => $productSlug,
                'email' => $email,
                'name' => $name,
                'company' => $company,
                'phone' => $phone,
                'domain' => $domain,
            ], static fn (mixed $value): bool => $value !== null && $value !== ''));

        if ($response->failed()) {
            throw new Exception((string) $response->json('message', 'Trial license request failed'));
        }

        /** @var array<string, mixed> $body */
        $body = $response->json() ?? [];
        /** @var array<string, mixed> $data */
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        /** @var string|null $signature */
        $signature = is_string($body['signature'] ?? null) ? $body['signature'] : null;

        $pubKey = $this->getPublicKey();
        if (! empty($pubKey)) {
            if (empty($signature)) {
                throw new Exception('Trial license response is missing required RSA signature.');
            }

            $payloadJson = CryptoVerifier::deterministicJsonEncode($data);
            if (! CryptoVerifier::verifySignature($payloadJson, $signature, $pubKey)) {
                throw new Exception('Trial license response failed RSA signature verification.');
            }
        }

        return $body;
    }

    /**
     * Activate license online with RSA signature verification and automatic HWID binding.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function activate(?string $domain = null, ?string $machineHash = null): array
    {
        $machineHash = $machineHash ?? HwidGenerator::generate();
        $nonce = bin2hex(random_bytes(8));
        $timestamp = now()->toIso8601String();
        $licenseKey = $this->getLicenseKey();

        $response = Http::withOptions(['verify' => $this->verifySsl])
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->post("{$this->baseUrl}/api/license/activate", array_filter([
                'license_key' => $licenseKey,
                'domain' => $domain,
                'machine_hash' => $machineHash,
                'nonce' => $nonce,
                'timestamp' => $timestamp,
            ], static fn (mixed $value): bool => $value !== null));

        if ($response->failed()) {
            throw new Exception((string) $response->json('message', 'License activation failed'));
        }

        /** @var array<string, mixed> $data */
        $data = $response->json('data', []);
        /** @var string|null $signature */
        $signature = $response->json('signature');

        // RSA Signature Verification
        $pubKey = $this->getPublicKey();
        if (! empty($pubKey)) {
            if (empty($signature)) {
                throw new Exception('License activation response is missing required RSA signature.');
            }

            $payloadJson = CryptoVerifier::deterministicJsonEncode($data);
            if (! CryptoVerifier::verifySignature($payloadJson, $signature, $pubKey)) {
                throw new Exception('License activation response failed RSA signature verification.');
            }
        }

        // Verify replay protection nonce if echoed by server
        if (isset($data['nonce']) && $data['nonce'] !== $nonce) {
            throw new Exception('License activation response failed nonce replay verification.');
        }

        $ttl = (int) config('licentra-laravel.cache_ttl', 3600);
        // Cache active status securely
        $this->putEncryptedCache("licentra_ping_{$licenseKey}", true, $ttl);
        $this->putEncryptedCache("licentra_status_{$licenseKey}", true, $ttl);
        $this->putEncryptedCache("licentra_data_{$licenseKey}", $data, $ttl);
        $this->putEncryptedCache("licentra_is_offline_{$licenseKey}", false, $ttl);
        $this->putEncryptedCache("licentra_last_successful_ping_{$licenseKey}", now()->timestamp, now()->addDays(30));

        if (isset($data['features']) && is_array($data['features'])) {
            $this->putEncryptedCache("licentra_features_{$licenseKey}", $data['features'], $ttl);
        }

        if (isset($data['limits']) && is_array($data['limits'])) {
            $this->putEncryptedCache("licentra_limits_{$licenseKey}", $data['limits'], $ttl);
        }

        return $data;
    }

    /**
     * Deactivate the current machine from the license and release its activation slot.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function deactivate(?string $machineHash = null): array
    {
        $licenseKey = $this->getLicenseKey();
        $machineHash = $machineHash ?? HwidGenerator::generate();

        $response = Http::withOptions(['verify' => $this->verifySsl])
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->post("{$this->baseUrl}/api/license/deactivate", [
                'license_key' => $licenseKey,
                'machine_hash' => $machineHash,
            ]);

        if ($response->failed()) {
            throw new Exception((string) $response->json('message', 'Machine deactivation failed'));
        }

        $this->clearCache($licenseKey);

        /** @var array<string, mixed> */
        return $response->json() ?? [];
    }

    /**
     * Perform license ping with RSA signature verification, replay protection & grace period fallback.
     */
    public function ping(?string $nonce = null): bool
    {
        // Clock tampering check
        if ($this->isClockTampered()) {
            return false;
        }

        $licenseKey = $this->getLicenseKey();
        $cacheKey = "licentra_ping_{$licenseKey}";

        if (Cache::has($cacheKey)) {
            return (bool) $this->getEncryptedCache($cacheKey, false);
        }

        $sentNonce = $nonce ?? bin2hex(random_bytes(8));

        try {
            $response = Http::withOptions(['verify' => $this->verifySsl])
                ->timeout(5)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->post("{$this->baseUrl}/api/license/ping", [
                    'license_key' => $this->getLicenseKey(),
                    'nonce' => $sentNonce,
                    'timestamp' => now()->toIso8601String(),
                ]);

            $status = mb_strtolower((string) $response->json('data.status'));
            if ($response->successful() && in_array($status, ['valid', 'active', 'graceperiod', 'grace_period'], true)) {
                /** @var array<string, mixed> $data */
                $data = $response->json('data', []);
                /** @var string|null $signature */
                $signature = $response->json('signature');

                // Verify RSA Signature when public key is configured
                $pubKey = $this->getPublicKey();
                if (! empty($pubKey)) {
                    if (empty($signature)) {
                        $this->invalidateLocalLicenseCache($licenseKey);

                        return false;
                    }

                    $payloadJson = CryptoVerifier::deterministicJsonEncode($data);
                    if (! CryptoVerifier::verifySignature($payloadJson, $signature, $pubKey)) {
                        $this->invalidateLocalLicenseCache($licenseKey);

                        return false;
                    }
                }

                // Verify replay protection nonce
                if (isset($data['nonce']) && $data['nonce'] !== $sentNonce) {
                    $this->invalidateLocalLicenseCache($licenseKey);

                    return false;
                }

                $ttl = (int) config('licentra-laravel.cache_ttl', 3600);
                $this->putEncryptedCache($cacheKey, true, $ttl);
                $this->putEncryptedCache("licentra_status_{$licenseKey}", true, $ttl);
                $this->putEncryptedCache("licentra_data_{$licenseKey}", $data, $ttl);
                $this->putEncryptedCache("licentra_is_offline_{$licenseKey}", false, $ttl);
                $this->putEncryptedCache("licentra_last_successful_ping_{$licenseKey}", now()->timestamp, now()->addDays(30));

                if (isset($data['features']) && is_array($data['features'])) {
                    $this->putEncryptedCache("licentra_features_{$licenseKey}", $data['features'], $ttl);
                }

                if (isset($data['limits']) && is_array($data['limits'])) {
                    $this->putEncryptedCache("licentra_limits_{$licenseKey}", $data['limits'], $ttl);
                }

                return true;
            }
        } catch (Exception $e) {
            // Check offline .lic file fallback if available
            try {
                $offlineData = $this->loadOfflineLicense();
                if (! empty($offlineData)) {
                    return true;
                }
            } catch (Exception $ex) {
                // Offline file missing, invalid or expired
            }

            // Grace period fallback if server is unreachable
            /** @var int|null $lastPingTs */
            $lastPingTs = $this->getEncryptedCache("licentra_last_successful_ping_{$licenseKey}");
            $graceDays = (int) config('licentra-laravel.grace_period_days', 3);

            if ($lastPingTs && (time() - $lastPingTs) <= ($graceDays * 86400)) {
                return true;
            }
        }

        $this->invalidateLocalLicenseCache($licenseKey);

        return false;
    }

    /**
     * Check if a feature is enabled for the license.
     *
     * @param  array<int, string>|null  $activeFeatures
     */
    public function hasFeature(string $featureName, ?array $activeFeatures = null): bool
    {
        /** @var array<int, string> $features */
        $features = $activeFeatures ?? $this->getEncryptedCache("licentra_features_{$this->getLicenseKey()}", []);

        return in_array($featureName, $features, true);
    }

    /**
     * Get value of a specific license limit or quota.
     *
     * @param  array<string, mixed>|null  $activeLimits
     */
    public function getLimit(string $limitKey, mixed $default = null, ?array $activeLimits = null): mixed
    {
        /** @var array<string, mixed> $limits */
        $limits = $activeLimits ?? $this->getEncryptedCache(
            "licentra_limits_{$this->getLicenseKey()}",
            config('licentra-laravel.default_limits', [])
        );

        if (array_key_exists($limitKey, $limits)) {
            return $limits[$limitKey];
        }

        return data_get($limits, $limitKey, $default);
    }

    /**
     * Check if current usage has reached or exceeded a license limit.
     * Note: A limit value of null or -1 represents unlimited usage.
     *
     * @param  array<string, mixed>|null  $activeLimits
     */
    public function hasReachedLimit(string $limitKey, int|float $currentUsage, ?array $activeLimits = null): bool
    {
        $limit = $this->getLimit($limitKey, null, $activeLimits);

        if ($limit === null || $limit === -1) {
            return false;
        }

        return $currentUsage >= (float) $limit;
    }

    /**
     * Store encrypted value in cache to prevent local cache tampering.
     */
    private function putEncryptedCache(string $key, mixed $value, int|\DateTimeInterface $ttl): void
    {
        try {
            $encrypted = encrypt($value);
            Cache::put($key, $encrypted, $ttl);
        } catch (Exception $e) {
            Cache::put($key, $value, $ttl);
        }
    }

    /**
     * Retrieve encrypted value from cache.
     */
    private function getEncryptedCache(string $key, mixed $default = null): mixed
    {
        if (! Cache::has($key)) {
            return $default;
        }

        $raw = Cache::get($key);
        if ($raw === null) {
            return $default;
        }

        try {
            return decrypt($raw);
        } catch (Exception $e) {
            return $raw;
        }
    }

    /**
     * Verify that system clock has not been tampered with (wound backward beyond allowed drift).
     */
    private function isClockTampered(): bool
    {
        $lastTimestampKey = "licentra_last_timestamp_{$this->getLicenseKey()}";
        $currentTs = time();
        $allowedDrift = (int) config('licentra-laravel.clock_drift_tolerance', 300);

        if (Cache::has($lastTimestampKey)) {
            /** @var int|null $lastTs */
            $lastTs = $this->getEncryptedCache($lastTimestampKey);
            if ($lastTs !== null && ($lastTs - $currentTs) > $allowedDrift) {
                return true;
            }

            if ($lastTs !== null && $lastTs > $currentTs) {
                return false;
            }
        }

        $this->putEncryptedCache($lastTimestampKey, $currentTs, now()->addDays(365));

        return false;
    }

    /**
     * Request HWID Reset for machine binding.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function requestHwidReset(string $reason): array
    {
        $response = Http::withOptions(['verify' => $this->verifySsl])
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->post("{$this->baseUrl}/api/license/hwid-reset", [
                'license_key' => $this->getLicenseKey(),
                'reason' => $reason,
            ]);

        if ($response->failed()) {
            throw new Exception((string) $response->json('message', 'HWID reset request failed'));
        }

        /** @var array<string, mixed> */
        return $response->json() ?? [];
    }

    /**
     * Check for software updates.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function checkForUpdates(?string $currentVersion = null, ?string $productSlug = null): array
    {
        $product = $productSlug ?? (string) config('licentra-laravel.product_slug', '');
        $version = $currentVersion ?? '1.0.0';

        $url = "{$this->baseUrl}/api/releases/check?".http_build_query([
            'license_key' => $this->getLicenseKey(),
            'product' => $product,
            'current_version' => $version,
        ]);

        $response = Http::withOptions(['verify' => $this->verifySsl])
            ->withHeaders(['Accept' => 'application/json'])
            ->get($url);

        if ($response->failed()) {
            throw new Exception((string) $response->json('message', 'Release update check failed'));
        }

        /** @var array<string, mixed> */
        return $response->json() ?? [];
    }

    /**
     * Download software release update file with optional SHA-256 checksum verification.
     *
     * @throws Exception
     */
    public function downloadRelease(string $version, string $saveToPath, ?string $signature = null, ?string $expectedChecksum = null): bool
    {
        if (empty($signature)) {
            $updateInfo = $this->checkForUpdates('0.0.0');
            /** @var string|null $downloadUrl */
            $downloadUrl = $updateInfo['download_url'] ?? null;
            if (empty($downloadUrl)) {
                throw new Exception('No download URL available for release.');
            }
            if ($expectedChecksum === null && is_string($updateInfo['checksum_sha256'] ?? null) && $updateInfo['checksum_sha256'] !== '') {
                $expectedChecksum = $updateInfo['checksum_sha256'];
            }
        } else {
            $downloadUrl = "{$this->baseUrl}/api/releases/download?".http_build_query([
                'license_key' => $this->getLicenseKey(),
                'version' => $version,
                'signature' => $signature,
            ]);
        }

        $response = Http::withOptions(['verify' => $this->verifySsl])
            ->get($downloadUrl);

        if ($response->failed()) {
            throw new Exception((string) $response->json('message', 'Release download failed'));
        }

        $body = $response->body();
        if (! empty($expectedChecksum)) {
            $actualChecksum = hash('sha256', $body);
            if (! hash_equals(strtolower($expectedChecksum), strtolower($actualChecksum))) {
                throw new Exception("Release checksum mismatch: expected {$expectedChecksum}, got {$actualChecksum}.");
            }
        }

        File::ensureDirectoryExists(dirname($saveToPath));
        File::put($saveToPath, $body);

        return true;
    }

    /**
     * Verify offline license file (.lic) contents using RSA Public Key.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function verifyOfflineLicense(string $fileContentOrPath): array
    {
        $pubKey = $this->getPublicKey();
        if (empty($pubKey)) {
            throw new Exception('RSA Public Key is required for offline license verification.');
        }

        $content = File::exists($fileContentOrPath) ? File::get($fileContentOrPath) : $fileContentOrPath;

        return CryptoVerifier::verifyOfflineLicense($content, $pubKey);
    }

    /**
     * Save offline license file content (.lic) to local storage.
     */
    public function saveOfflineLicense(string $fileContentOrPath, ?string $targetPath = null): bool
    {
        $content = File::exists($fileContentOrPath) ? File::get($fileContentOrPath) : $fileContentOrPath;
        $path = $targetPath ?? (string) config('licentra-laravel.license_file_path', storage_path('app/licentra/license.lic'));

        File::ensureDirectoryExists(dirname($path));
        File::put($path, $content);

        return true;
    }

    /**
     * Load and verify local offline license file from storage.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function loadOfflineLicense(?string $path = null): array
    {
        $filePath = $path
            ?? (File::exists((string) config('licentra-laravel.license_file_path'))
                ? (string) config('licentra-laravel.license_file_path')
                : storage_path('app/licentra/license.lic'));

        if (! File::exists($filePath)) {
            throw new Exception("Offline license file not found at [{$filePath}].");
        }

        $payload = $this->verifyOfflineLicense($filePath);
        $licenseKey = (string) ($payload['license_key'] ?? $this->getLicenseKey());

        if (! empty($licenseKey)) {
            $ttl = config('licentra-laravel.cache_ttl', 3600);
            $this->putEncryptedCache("licentra_status_{$licenseKey}", true, $ttl);
            $this->putEncryptedCache("licentra_data_{$licenseKey}", $payload, $ttl);
            $this->putEncryptedCache("licentra_is_offline_{$licenseKey}", true, $ttl);

            if (isset($payload['features']) && is_array($payload['features'])) {
                $this->putEncryptedCache("licentra_features_{$licenseKey}", $payload['features'], $ttl);
            }

            if (isset($payload['limits']) && is_array($payload['limits'])) {
                $this->putEncryptedCache("licentra_limits_{$licenseKey}", $payload['limits'], $ttl);
            }
        }

        return $payload;
    }

    /**
     * Verify and activate offline license (.lic file or JSON string) into local encrypted cache.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function activateOfflineLicense(string $fileContentOrPath, ?string $targetPath = null): array
    {
        $payload = $this->verifyOfflineLicense($fileContentOrPath);

        $licenseKey = (string) ($payload['license_key'] ?? '');
        if (empty($licenseKey)) {
            throw new Exception('Offline license payload does not contain a valid license_key.');
        }

        $savePath = $targetPath ?? (string) config('licentra-laravel.license_file_path', storage_path('app/licentra/license.lic'));
        $this->saveOfflineLicense($fileContentOrPath, $savePath);

        $this->licenseKey = $licenseKey;

        $ttl = config('licentra-laravel.cache_ttl', 3600);
        $this->putEncryptedCache("licentra_status_{$licenseKey}", true, $ttl);
        $this->putEncryptedCache("licentra_data_{$licenseKey}", $payload, $ttl);
        $this->putEncryptedCache("licentra_is_offline_{$licenseKey}", true, $ttl);

        if (isset($payload['features']) && is_array($payload['features'])) {
            $this->putEncryptedCache("licentra_features_{$licenseKey}", $payload['features'], $ttl);
        }

        if (isset($payload['limits']) && is_array($payload['limits'])) {
            $this->putEncryptedCache("licentra_limits_{$licenseKey}", $payload['limits'], $ttl);
        }

        return $payload;
    }

    /**
     * Get all active features for the current license.
     *
     * @return array<int, string>
     */
    public function getFeatures(): array
    {
        /** @var array<int, string> */
        return $this->getEncryptedCache(
            "licentra_features_{$this->getLicenseKey()}",
            config('licentra-laravel.default_features', [])
        );
    }

    /**
     * Get the full verified license data payload.
     *
     * @return array<string, mixed>
     */
    public function getLicenseData(): array
    {
        /** @var array<string, mixed> */
        return $this->getEncryptedCache("licentra_data_{$this->getLicenseKey()}", []);
    }

    /**
     * Check if the license is currently active and valid.
     */
    public function isLicensed(): bool
    {
        return (bool) $this->getEncryptedCache("licentra_status_{$this->getLicenseKey()}", false);
    }

    /**
     * Check if the license was activated via offline mode (.lic file).
     */
    public function isOffline(): bool
    {
        return (bool) $this->getEncryptedCache("licentra_is_offline_{$this->getLicenseKey()}", false);
    }

    /**
     * Decrypt and load an encrypted module package (.enc) into memory for an entitled feature.
     *
     * @param  string  $feature  Feature slug / identifier (e.g. 'tte_bsre')
     * @param  string  $encFilePath  Absolute or relative path to the .enc module file
     *
     * @throws Exception
     */
    public function loadEncryptedModule(string $feature, string $encFilePath): bool
    {
        if (! File::exists($encFilePath)) {
            throw new Exception("Encrypted module file not found at [{$encFilePath}].");
        }

        // Verify feature is entitled
        if (! $this->hasFeature($feature)) {
            throw new Exception("Feature [{$feature}] is not licensed for this application.");
        }

        // Retrieve module decryption key from encrypted license data cache
        $licenseData = $this->getLicenseData();
        $moduleKeys = $licenseData['module_keys'] ?? [];

        $encodedKey = $moduleKeys[$feature] ?? null;
        if (empty($encodedKey) || ! is_string($encodedKey)) {
            throw new Exception("Module decryption key for feature [{$feature}] is missing from license payload.");
        }

        $rawPackage = File::get($encFilePath);
        /** @var array<string, mixed>|null $package */
        $package = json_decode($rawPackage, true);

        if (! is_array($package) || empty($package['licentra_module'])) {
            throw new Exception("File [{$encFilePath}] is not a valid Licentra encrypted module package.");
        }

        if (($package['feature'] ?? '') !== $feature) {
            throw new Exception("Module feature mismatch: expected [{$feature}], got [{$package['feature']}].");
        }

        $cipher = (string) ($package['cipher'] ?? 'aes-256-gcm');
        $iv = base64_decode((string) ($package['iv'] ?? ''), true);
        $tag = base64_decode((string) ($package['tag'] ?? ''), true);
        $ciphertext = base64_decode((string) ($package['data'] ?? ''), true);
        $key = base64_decode($encodedKey, true);

        if ($iv === false || $tag === false || $ciphertext === false || $key === false) {
            throw new Exception("Invalid cryptographic parameters in module [{$feature}].");
        }

        $decryptedCode = openssl_decrypt($ciphertext, $cipher, $key, OPENSSL_RAW_DATA, $iv, $tag);

        if ($decryptedCode === false) {
            throw new Exception("Failed to decrypt module [{$feature}]. Tampering detected or invalid key.");
        }

        // Execute directly in memory
        eval('?>'.$decryptedCode);

        return true;
    }

    /**
     * Verify RS256 JWT license token using RSA Public Key.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function verifyJwt(string $jwtToken): array
    {
        $pubKey = $this->getPublicKey();
        if (empty($pubKey)) {
            throw new Exception('RSA Public Key is required for RS256 JWT verification.');
        }

        return CryptoVerifier::verifyJwt($jwtToken, $pubKey);
    }

    /**
     * Check-in concurrent seat.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function checkInSeat(string $sessionId, ?string $userIdentifier = null): array
    {
        $response = Http::withOptions(['verify' => $this->verifySsl])
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->post("{$this->baseUrl}/api/license/seat/check-in", array_filter([
                'license_key' => $this->getLicenseKey(),
                'session_id' => $sessionId,
                'user_identifier' => $userIdentifier,
            ]));

        if ($response->failed()) {
            throw new Exception((string) $response->json('message', 'Seat check-in failed'));
        }

        /** @var array<string, mixed> */
        return $response->json() ?? [];
    }

    /**
     * Send heartbeat/ping to keep concurrent seat alive.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function keepSeatAlive(string $sessionId, ?string $userIdentifier = null): array
    {
        return $this->checkInSeat($sessionId, $userIdentifier);
    }

    /**
     * Mark a license as invalid locally after an explicit rejection or verification failure.
     */
    private function invalidateLocalLicenseCache(string $licenseKey): void
    {
        $this->putEncryptedCache("licentra_ping_{$licenseKey}", false, 60);
        $this->putEncryptedCache("licentra_status_{$licenseKey}", false, 60);
        Cache::forget("licentra_features_{$licenseKey}");
        Cache::forget("licentra_limits_{$licenseKey}");
        Cache::forget("licentra_data_{$licenseKey}");
    }

    /**
     * Clear all cached license data for a key.
     */
    public function clearCache(?string $licenseKey = null): void
    {
        $key = $licenseKey ?? $this->getLicenseKey();
        Cache::forget("licentra_status_{$key}");
        Cache::forget("licentra_data_{$key}");
        Cache::forget("licentra_features_{$key}");
        Cache::forget("licentra_limits_{$key}");
        Cache::forget("licentra_is_offline_{$key}");
        Cache::forget("licentra_ping_{$key}");
        Cache::forget("licentra_last_successful_ping_{$key}");
        Cache::forget("licentra_last_timestamp_{$key}");
    }

    /**
     * Check-out concurrent seat.
     */
    public function checkOutSeat(string $sessionId): bool
    {
        $response = Http::withOptions(['verify' => $this->verifySsl])
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->post("{$this->baseUrl}/api/license/seat/check-out", [
                'license_key' => $this->getLicenseKey(),
                'session_id' => $sessionId,
            ]);

        return $response->successful();
    }

    /**
     * Fetch the signed License Revocation List (CRL) from the Licentra server.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function fetchCrl(): array
    {
        $response = Http::withOptions(['verify' => $this->verifySsl])
            ->withHeaders(['Accept' => 'application/json'])
            ->get("{$this->baseUrl}/api/license/crl");

        if ($response->failed()) {
            throw new Exception((string) $response->json('message', 'Failed to fetch License Revocation List (CRL)'));
        }

        /** @var array<string, mixed> $data */
        $data = $response->json('data', []);
        /** @var string|null $signature */
        $signature = $response->json('signature');

        // RSA Signature Verification when public key is configured
        $pubKey = $this->getPublicKey();
        if (! empty($pubKey)) {
            if (empty($signature)) {
                throw new Exception('CRL response is missing required RSA signature.');
            }

            $payloadJson = CryptoVerifier::deterministicJsonEncode($data);
            if (! CryptoVerifier::verifySignature($payloadJson, $signature, $pubKey)) {
                throw new Exception('CRL response failed RSA signature verification.');
            }
        }

        // Cache CRL data locally for offline fallback
        $this->putEncryptedCache('licentra_crl_data', $data, config('licentra-laravel.cache_ttl', 3600));

        return $data;
    }

    /**
     * Check if a license key is revoked or suspended according to CRL.
     *
     * @param  array<string, mixed>|null  $crlData
     */
    public function isRevoked(?string $targetLicenseKey = null, ?array $crlData = null): bool
    {
        $keyToCheck = $targetLicenseKey ?? $this->getLicenseKey();

        try {
            /** @var array<string, mixed> $crl */
            $crl = $crlData ?? $this->fetchCrl();
        } catch (Exception $e) {
            // Fallback to cached CRL if server is unreachable
            /** @var array<string, mixed> $crl */
            $crl = $this->getEncryptedCache('licentra_crl_data', []);
        }

        /** @var array<int, array<string, string>> $revokedList */
        $revokedList = $crl['revoked_licenses'] ?? [];

        foreach ($revokedList as $item) {
            if (($item['license_key'] ?? '') === $keyToCheck) {
                return true;
            }
        }

        return false;
    }
}
