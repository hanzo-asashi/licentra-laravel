<?php

namespace Licentra\LicentraLaravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Licentra\LicentraLaravel\Management\ManagementApiClient management(?string $apiToken = null)
 * @method static array<string, mixed> health()
 * @method static array<string, mixed> requestTrial(string $email, string $name, ?string $product = null, ?string $company = null, ?string $phone = null, ?string $domain = null)
 * @method static array<string, mixed> activate(?string $domain = null, ?string $machineHash = null)
 * @method static array<string, mixed> deactivate(?string $machineHash = null)
 * @method static bool ping(?string $nonce = null)
 * @method static bool hasFeature(string $featureName, ?array<int, string> $activeFeatures = null)
 * @method static mixed getLimit(string $limitKey, mixed $default = null, ?array<string, mixed> $activeLimits = null)
 * @method static bool hasReachedLimit(string $limitKey, int|float $currentUsage, ?array<string, mixed> $activeLimits = null)
 * @method static array<string, mixed> fetchCrl()
 * @method static bool isRevoked(?string $targetLicenseKey = null, ?array<string, mixed> $crlData = null)
 * @method static array<string, mixed> requestHwidReset(string $reason)
 * @method static array<string, mixed> checkForUpdates(?string $currentVersion = null, ?string $productSlug = null)
 * @method static bool downloadRelease(string $version, string $saveToPath, ?string $signature = null, ?string $expectedChecksum = null)
 * @method static array<string, mixed> verifyOfflineLicense(string $fileContentOrPath)
 * @method static bool saveOfflineLicense(string $fileContentOrPath, ?string $targetPath = null)
 * @method static array<string, mixed> loadOfflineLicense(?string $path = null)
 * @method static array<string, mixed> activateOfflineLicense(string $fileContentOrPath, ?string $targetPath = null)
 * @method static array<int, string> getFeatures()
 * @method static array<string, mixed> getLicenseData()
 * @method static bool isLicensed()
 * @method static bool isOffline()
 * @method static bool loadEncryptedModule(string $feature, string $encFilePath)
 * @method static array<string, mixed> verifyJwt(string $jwtToken)
 * @method static array<string, mixed> checkInSeat(string $sessionId, ?string $userIdentifier = null)
 * @method static array<string, mixed> keepSeatAlive(string $sessionId, ?string $userIdentifier = null)
 * @method static bool checkOutSeat(string $sessionId)
 * @method static void clearCache(?string $licenseKey = null)
 * @method static \Licentra\LicentraLaravel\LicentraLaravel setLicenseKey(string $licenseKey)
 * @method static \Licentra\LicentraLaravel\LicentraLaravel setPublicKey(?string $publicKey)
 * @method static ?string getPublicKey(bool $forceRefresh = false)
 * @method static string getLicenseKey()
 * @method static void resolveLicenseKeyUsing(callable $resolver)
 * @method static \Licentra\LicentraLaravel\LicentraLaravel forLicenseKey(string $licenseKey)
 * @method static \Licentra\LicentraLaravel\LicentraLaravel forTenant(mixed $tenant, string $licenseKeyAttribute = 'license_key')
 *
 * @see \Licentra\LicentraLaravel\LicentraLaravel
 */
class LicentraLaravel extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Licentra\LicentraLaravel\LicentraLaravel::class;
    }
}
