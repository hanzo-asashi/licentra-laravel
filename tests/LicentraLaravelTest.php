<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Licentra\LicentraLaravel\Events\LicenseRevoked;
use Licentra\LicentraLaravel\Facades\LicentraLaravel;
use Licentra\LicentraLaravel\Support\CryptoVerifier;
use Licentra\LicentraLaravel\Support\HwidGenerator;

beforeEach(function () {
    $this->baseUrl = 'https://licentra.test';
    $this->licenseKey = 'AAAA-BBBB-CCCC-DDDD';

    $config = [
        'digest_alg' => 'sha256',
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ];

    $userProfile = getenv('USERPROFILE') ?: getenv('HOME');
    $candidates = array_filter([
        getenv('OPENSSL_CONF'),
        $userProfile ? $userProfile.'/.config/herd/openssl.cnf' : null,
        'C:/Users/hanse/.config/herd/openssl.cnf',
        'C:/Program Files/Herd/resources/app.asar.unpacked/resources/openssl.cnf',
    ]);
    foreach ($candidates as $path) {
        if ($path && file_exists($path)) {
            $config['config'] = $path;
            break;
        }
    }

    // Generate test RSA Key pair
    $res = openssl_pkey_new($config);
    if (! $res) {
        throw new RuntimeException('Failed to generate RSA key for test: '.openssl_error_string());
    }

    $privateKey = null;
    openssl_pkey_export($res, $privateKey, null, $config);
    $this->privateKey = $privateKey;

    $pubDetails = openssl_pkey_get_details($res);
    $this->publicKey = $pubDetails['key'];

    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('licentra-laravel.url', $this->baseUrl);
    config()->set('licentra-laravel.license_key', $this->licenseKey);
    config()->set('licentra-laravel.public_key', $this->publicKey);
    config()->set('licentra-laravel.verify_ssl', false);
});

it('generates a valid 64-character SHA256 HWID', function () {
    $hwid = HwidGenerator::generate();
    expect($hwid)->toBeString()->toHaveLength(64);
});

it('verifies RSA signature correctly', function () {
    $payload = ['status' => 'valid', 'license_key' => $this->licenseKey];
    $json = json_encode($payload);

    openssl_sign($json, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);
    $signature = base64_encode($rawSig);

    $isValid = CryptoVerifier::verifySignature($json, $signature, $this->publicKey);
    expect($isValid)->toBeTrue();
});

it('verifies offline license file (.lic format)', function () {
    $payload = [
        'license_key' => $this->licenseKey,
        'product_id' => 1,
        'valid_until' => date('Y-m-d', strtotime('+30 days')),
        'features' => ['feature_a', 'feature_b'],
    ];

    $payloadString = CryptoVerifier::deterministicJsonEncode($payload);
    openssl_sign($payloadString, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    $licContent = json_encode([
        'payload' => $payload,
        'signature' => base64_encode($rawSig),
    ]);

    $verified = LicentraLaravel::verifyOfflineLicense($licContent);
    expect($verified['license_key'])->toBe($this->licenseKey);
    expect($verified['features'])->toContain('feature_a');
});

it('activates offline license, stores encrypted cache and exposes helper methods', function () {
    $payload = [
        'license_key' => $this->licenseKey,
        'customer_name' => 'Pemerintah Kabupaten Soppeng',
        'features' => ['tte_bsre', 'wa_notif', 'audit_export'],
        'limits' => ['max_documents' => 1000],
    ];

    $payloadString = CryptoVerifier::deterministicJsonEncode($payload);
    openssl_sign($payloadString, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    $licContent = json_encode([
        'payload' => $payload,
        'signature' => base64_encode($rawSig),
    ]);

    $result = LicentraLaravel::activateOfflineLicense($licContent);
    expect($result['license_key'])->toBe($this->licenseKey);
    expect(LicentraLaravel::isLicensed())->toBeTrue();
    expect(LicentraLaravel::isOffline())->toBeTrue();
    expect(LicentraLaravel::hasFeature('tte_bsre'))->toBeTrue();
    expect(LicentraLaravel::hasFeature('wa_notif'))->toBeTrue();
    expect(LicentraLaravel::hasFeature('non_existent'))->toBeFalse();
    expect(LicentraLaravel::getFeatures())->toBe(['tte_bsre', 'wa_notif', 'audit_export']);
    expect(LicentraLaravel::getLimit('max_documents'))->toBe(1000);
    expect(LicentraLaravel::getLicenseData()['customer_name'])->toBe('Pemerintah Kabupaten Soppeng');
});

it('encrypts and dynamically loads encrypted module into memory for entitled feature', function () {
    $feature = 'tte_bsre';
    $secret = 'test-secret-key';
    $key = hash_hmac('sha256', $feature, $secret, true);

    $code = '<?php class DynamicTestTteEngine { public function ping(): string { return "tte_alive"; } }';

    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($code, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

    $encData = json_encode([
        'licentra_module' => true,
        'feature' => $feature,
        'cipher' => 'aes-256-gcm',
        'iv' => base64_encode($iv),
        'tag' => base64_encode($tag),
        'data' => base64_encode($ciphertext),
    ]);

    $tempPath = sys_get_temp_dir().'/test_module_'.uniqid().'.enc';
    file_put_contents($tempPath, $encData);

    $payload = [
        'license_key' => $this->licenseKey,
        'features' => [$feature],
        'module_keys' => [
            $feature => base64_encode($key),
        ],
    ];

    $payloadString = CryptoVerifier::deterministicJsonEncode($payload);
    openssl_sign($payloadString, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    $licContent = json_encode([
        'payload' => $payload,
        'signature' => base64_encode($rawSig),
    ]);

    LicentraLaravel::activateOfflineLicense($licContent);

    expect(LicentraLaravel::hasFeature($feature))->toBeTrue();
    expect(class_exists('DynamicTestTteEngine', false))->toBeFalse();

    $loaded = LicentraLaravel::loadEncryptedModule($feature, $tempPath);
    expect($loaded)->toBeTrue();
    expect(class_exists('DynamicTestTteEngine', false))->toBeTrue();

    $instance = new DynamicTestTteEngine;
    expect($instance->ping())->toBe('tte_alive');

    unlink($tempPath);
});

it('verifies RS256 JWT tokens', function () {
    $header = ['alg' => 'RS256', 'typ' => 'JWT'];
    $payload = [
        'license_key' => $this->licenseKey,
        'exp' => time() + 3600,
        'features' => ['jwt_feature'],
    ];

    $b64Header = rtrim(strtr(base64_encode(json_encode($header)), '+/', '-_'), '=');
    $b64Payload = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');

    $sigInput = $b64Header.'.'.$b64Payload;
    openssl_sign($sigInput, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);
    $b64Sig = rtrim(strtr(base64_encode($rawSig), '+/', '-_'), '=');

    $jwt = $sigInput.'.'.$b64Sig;

    $decoded = LicentraLaravel::verifyJwt($jwt);
    expect($decoded['license_key'])->toBe($this->licenseKey);
    expect($decoded['features'])->toContain('jwt_feature');
});

it('activates license online with RSA signature verification', function () {
    $data = [
        'status' => 'Active',
        'license_key' => $this->licenseKey,
        'features' => ['analytics', 'exports'],
    ];

    $payloadString = CryptoVerifier::deterministicJsonEncode($data);
    openssl_sign($payloadString, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    Http::fake([
        'https://licentra.test/api/license/activate' => Http::response([
            'message' => 'License activated successfully',
            'data' => $data,
            'signature' => base64_encode($rawSig),
        ], 200),
    ]);

    $result = LicentraLaravel::activate();
    expect($result['status'])->toBe('Active');
    expect(LicentraLaravel::hasFeature('analytics'))->toBeTrue();
});

it('performs ping with RSA verification and caches active status and data', function () {
    $data = [
        'status' => 'Active',
        'customer_name' => 'Pemerintah Kabupaten Soppeng',
        'license_key' => $this->licenseKey,
        'features' => ['premium'],
    ];

    $payloadString = CryptoVerifier::deterministicJsonEncode($data);
    openssl_sign($payloadString, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    Http::fake([
        'https://licentra.test/api/license/ping' => Http::response([
            'data' => $data,
            'signature' => base64_encode($rawSig),
        ], 200),
    ]);

    $pingResult = LicentraLaravel::ping();
    expect($pingResult)->toBeTrue();
    expect(LicentraLaravel::isLicensed())->toBeTrue();
    expect(LicentraLaravel::getLicenseData()['customer_name'])->toBe('Pemerintah Kabupaten Soppeng');
    expect(LicentraLaravel::hasFeature('premium'))->toBeTrue();
});

it('sends HWID reset request', function () {
    Http::fake([
        'https://licentra.test/api/license/hwid-reset' => Http::response([
            'message' => 'HWID reset request submitted successfully',
            'data' => ['status' => 'Pending'],
        ], 200),
    ]);

    $res = LicentraLaravel::requestHwidReset('Server hardware upgrade');
    expect($res['data']['status'])->toBe('Pending');
});

it('checks in seat and keeps seat alive', function () {
    Http::fake([
        'https://licentra.test/api/license/seat/check-in' => Http::response([
            'status' => 'checked_in',
            'session_id' => 'sess_123',
            'active_seats' => 1,
            'max_seats' => 5,
        ], 200),
    ]);

    $res = LicentraLaravel::keepSeatAlive('sess_123', 'user@example.com');
    expect($res['status'])->toBe('checked_in');
    expect($res['active_seats'])->toBe(1);
});

it('provides global licentra() helper function and clears cache', function () {
    expect(licentra())->toBeInstanceOf(Licentra\LicentraLaravel\LicentraLaravel::class);

    LicentraLaravel::clearCache();
    expect(true)->toBeTrue();
});

it('handles licentra webhook post and dispatches events', function () {
    Event::fake();

    $payload = ['license_key' => $this->licenseKey, 'status' => 'Revoked'];
    $json = CryptoVerifier::deterministicJsonEncode($payload);
    openssl_sign($json, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    $response = $this->postJson('/licentra/webhook', [
        'event' => 'license.revoked',
        'data' => $payload,
        'signature' => base64_encode($rawSig),
    ]);

    $response->assertStatus(200);
    Event::assertDispatched(LicenseRevoked::class);
});

it('runs licentra artisan commands successfully', function () {
    $this->artisan('licentra:status')->assertExitCode(0);
    $this->artisan('licentra:clear-cache')->assertExitCode(0);
});

it('saves and loads offline license file', function () {
    $payload = [
        'license_key' => $this->licenseKey,
        'valid_until' => date('Y-m-d', strtotime('+30 days')),
    ];
    $jsonPayload = CryptoVerifier::deterministicJsonEncode($payload);
    openssl_sign($jsonPayload, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    $content = json_encode([
        'payload' => $payload,
        'signature' => base64_encode($rawSig),
    ]);

    $tmpPath = sys_get_temp_dir().'/test_offline.lic';
    LicentraLaravel::saveOfflineLicense($content, $tmpPath);

    $loaded = LicentraLaravel::loadOfflineLicense($tmpPath);
    expect($loaded['license_key'])->toBe($this->licenseKey);

    @unlink($tmpPath);
});

it('renders blade components for Filament and Livewire', function () {
    $data = ['status' => 'Active', 'license_key' => $this->licenseKey];
    $json = CryptoVerifier::deterministicJsonEncode($data);
    openssl_sign($json, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    Http::fake([
        'https://licentra.test/api/license/ping' => Http::response([
            'data' => $data,
            'signature' => base64_encode($rawSig),
        ], 200),
    ]);

    $view = $this->blade('<x-licentra-laravel::badge />');
    $view->assertSee('Active');
});

it('runs health check and update commands successfully', function () {
    Http::fake([
        'https://licentra.test/api/health' => Http::response([
            'status' => 'ok',
            'timestamp' => now()->toIso8601String(),
        ], 200),
        'https://licentra.test/api/license/public-key' => Http::response([
            'public_key' => $this->publicKey,
        ], 200),
        'https://licentra.test/api/releases/check*' => Http::response([
            'update_available' => false,
            'latest_version' => '1.0.0',
        ], 200),
    ]);

    $this->artisan('licentra:health')->assertExitCode(0);
    $this->artisan('licentra:update --force')->assertExitCode(0);
});

it('handles activation form post requests via controller', function () {
    $data = [
        'status' => 'Active',
        'license_key' => 'LCN-ACDE-FGH2-3456-7KMN',
    ];

    $json = CryptoVerifier::deterministicJsonEncode($data);
    openssl_sign($json, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    Http::fake([
        'https://licentra.test/api/license/activate' => Http::response([
            'message' => 'License activated successfully',
            'data' => $data,
            'signature' => base64_encode($rawSig),
        ], 200),
    ]);

    $response = $this->post('/licentra/activate', [
        'license_key' => 'LCN-ACDE-FGH2-3456-7KMN',
    ]);

    $response->assertSessionHas('licentra_success');
});

it('fetches CRL and checks if a license is revoked', function () {
    $crlData = [
        'revoked_licenses' => [
            ['license_key' => $this->licenseKey, 'status' => 'Revoked'],
        ],
        'generated_at' => now()->toIso8601String(),
    ];

    $payloadString = CryptoVerifier::deterministicJsonEncode($crlData);
    openssl_sign($payloadString, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    Http::fake([
        'https://licentra.test/api/license/crl' => Http::response([
            'data' => $crlData,
            'signature' => base64_encode($rawSig),
        ], 200),
    ]);

    $fetched = LicentraLaravel::fetchCrl();
    expect($fetched['revoked_licenses'])->toHaveCount(1);
    expect(LicentraLaravel::isRevoked($this->licenseKey, $fetched))->toBeTrue();
    expect(LicentraLaravel::isRevoked('VALID-KEY-999', $fetched))->toBeFalse();
});

it('allows minor backward clock drift within tolerance but detects major clock tampering', function () {
    config()->set('licentra-laravel.clock_drift_tolerance', 300);
    $cacheKey = "licentra_last_timestamp_{$this->licenseKey}";

    // Set last timestamp to 100 seconds ahead of current time
    Cache::put($cacheKey, encrypt(time() + 100), 3600);

    $data = ['status' => 'Active', 'license_key' => $this->licenseKey];
    $json = CryptoVerifier::deterministicJsonEncode($data);
    openssl_sign($json, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    // Ping should succeed because 100 seconds is within 300 seconds tolerance
    Http::fake([
        'https://licentra.test/api/license/ping' => Http::response([
            'data' => $data,
            'signature' => base64_encode($rawSig),
        ], 200),
    ]);
    expect(LicentraLaravel::ping())->toBeTrue();

    // Now set last timestamp to 1000 seconds ahead (exceeds 300s tolerance)
    Cache::forget("licentra_ping_{$this->licenseKey}");
    Cache::put($cacheKey, encrypt(time() + 1000), 3600);
    expect(LicentraLaravel::ping())->toBeFalse();
});

it('retrieves limits and checks quota thresholds accurately', function () {
    $limits = [
        'max_users' => 10,
        'max_storage_gb' => 50,
        'unlimited_feature' => -1,
    ];

    expect(LicentraLaravel::getLimit('max_users', null, $limits))->toBe(10);
    expect(LicentraLaravel::getLimit('non_existent', 99, $limits))->toBe(99);

    expect(LicentraLaravel::hasReachedLimit('max_users', 5, $limits))->toBeFalse();
    expect(LicentraLaravel::hasReachedLimit('max_users', 10, $limits))->toBeTrue();
    expect(LicentraLaravel::hasReachedLimit('max_users', 12, $limits))->toBeTrue();
    expect(LicentraLaravel::hasReachedLimit('unlimited_feature', 9999, $limits))->toBeFalse();
});

it('runs licentra:sync artisan command successfully', function () {
    $pingData = ['status' => 'Active', 'license_key' => $this->licenseKey];
    openssl_sign(CryptoVerifier::deterministicJsonEncode($pingData), $pingSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    $crlData = ['revoked_licenses' => [], 'generated_at' => now()->toIso8601String()];
    openssl_sign(CryptoVerifier::deterministicJsonEncode($crlData), $crlSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    Http::fake([
        'https://licentra.test/api/license/ping' => Http::response([
            'data' => $pingData,
            'signature' => base64_encode($pingSig),
        ], 200),
        'https://licentra.test/api/license/crl' => Http::response([
            'data' => $crlData,
            'signature' => base64_encode($crlSig),
        ], 200),
    ]);

    $this->artisan('licentra:sync', ['--force' => true])
        ->expectsOutputToContain('Syncing license status')
        ->assertExitCode(0);
});

it('runs licentra:install-license artisan command successfully', function () {
    $payload = [
        'license_key' => $this->licenseKey,
        'product_slug' => 'aquanusa',
        'license_type' => 'Standard',
        'valid_until' => now()->addYear()->toDateString(),
    ];

    $payloadString = CryptoVerifier::deterministicJsonEncode($payload);
    openssl_sign($payloadString, $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    $jsonContent = json_encode([
        'payload' => $payload,
        'signature' => base64_encode($rawSig),
    ]);

    $tempFile = storage_path('app/test_license.lic');
    File::ensureDirectoryExists(dirname($tempFile));
    File::put($tempFile, $jsonContent);

    $this->artisan('licentra:install-license', ['file' => $tempFile])
        ->expectsOutputToContain('Offline license verified and installed successfully')
        ->assertExitCode(0);

    File::delete($tempFile);
});

it('supports multi-tenant scoped instances and dynamic key resolution', function () {
    $tenantA = ['id' => 1, 'name' => 'Company A', 'license_key' => 'LCN-TENANT-A-1111'];
    $tenantB = (object) ['id' => 2, 'name' => 'Company B', 'license_key' => 'LCN-TENANT-B-2222'];

    $sdkA = LicentraLaravel::forTenant($tenantA);
    $sdkB = LicentraLaravel::forTenant($tenantB);

    expect($sdkA->getLicenseKey())->toBe('LCN-TENANT-A-1111');
    expect($sdkB->getLicenseKey())->toBe('LCN-TENANT-B-2222');

    // Test dynamic resolver
    LicentraLaravel::resolveLicenseKeyUsing(fn () => 'LCN-DYNAMIC-RESOLVED');
    $dynamicSdk = LicentraLaravel::forLicenseKey('');
    expect($dynamicSdk->getLicenseKey())->toBe('LCN-DYNAMIC-RESOLVED');
});

it('checks server health via /api/health', function () {
    Http::fake([
        'https://licentra.test/api/health' => Http::response([
            'status' => 'ok',
            'timestamp' => '2027-01-01T13:00:00+00:00',
        ], 200),
    ]);

    $health = LicentraLaravel::health();
    expect($health['status'])->toBe('ok');
});

it('deactivates machine via /api/license/deactivate and clears cached status including offline flag', function () {
    $payload = [
        'license_key' => $this->licenseKey,
        'features' => ['premium'],
    ];
    openssl_sign(CryptoVerifier::deterministicJsonEncode($payload), $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    LicentraLaravel::activateOfflineLicense(json_encode([
        'payload' => $payload,
        'signature' => base64_encode($rawSig),
    ]));

    expect(LicentraLaravel::isLicensed())->toBeTrue();
    expect(LicentraLaravel::isOffline())->toBeTrue();

    Http::fake([
        'https://licentra.test/api/license/deactivate' => Http::response([
            'message' => 'Machine deactivated successfully',
            'active_machines' => 0,
            'max_machines' => 3,
        ], 200),
    ]);

    $res = LicentraLaravel::deactivate('test-machine-hash');
    expect($res['active_machines'])->toBe(0);
    expect(LicentraLaravel::isLicensed())->toBeFalse();
    expect(LicentraLaravel::isOffline())->toBeFalse();
});

it('requests self-serve trial license with RSA verification and handles 422 duplicate cleanly', function () {
    $data = [
        'status' => 'Active',
        'license_key' => 'LCN-ACDE-FGHJ-KMNP-QRST',
        'features' => ['core'],
    ];
    openssl_sign(CryptoVerifier::deterministicJsonEncode($data), $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    Http::fake([
        'https://licentra.test/api/license/trial' => Http::sequence()
            ->push([
                'message' => 'Trial license successfully generated for 14 days.',
                'license_key' => 'LCN-ACDE-FGHJ-KMNP-QRST',
                'valid_until' => now()->addDays(14)->toDateString(),
                'trial_days' => 14,
                'data' => $data,
                'signature' => base64_encode($rawSig),
            ], 201)
            ->push([
                'message' => 'A trial license has already been issued for this email and product recently.',
            ], 422),
    ]);

    $trial = LicentraLaravel::requestTrial('user@example.com', 'Budi', 'aquanusa');
    expect($trial['license_key'])->toBe('LCN-ACDE-FGHJ-KMNP-QRST');
    expect($trial['trial_days'])->toBe(14);

    expect(fn () => LicentraLaravel::requestTrial('user@example.com', 'Budi', 'aquanusa'))
        ->toThrow(Exception::class, 'already been issued');
});

it('downloads release using server base URL and verifies SHA-256 checksum', function () {
    $binary = 'fake-zip-release-binary-payload';
    $validChecksum = hash('sha256', $binary);

    Http::fake([
        'https://licentra.test/api/releases/download*' => Http::response($binary, 200),
    ]);

    $savePath = sys_get_temp_dir().'/licentra_release_test_'.uniqid().'.zip';

    $ok = LicentraLaravel::downloadRelease('2.0.0', $savePath, 'signed-token', $validChecksum);
    expect($ok)->toBeTrue();
    expect(file_get_contents($savePath))->toBe($binary);
    @unlink($savePath);

    expect(fn () => LicentraLaravel::downloadRelease('2.0.0', $savePath, 'signed-token', str_repeat('0', 64)))
        ->toThrow(Exception::class, 'checksum mismatch');
});

it('rejects unsigned webhooks with 401 when public key is configured', function () {
    Event::fake();

    $response = $this->postJson('/licentra/webhook', [
        'event' => 'license.revoked',
        'data' => ['license_key' => $this->licenseKey, 'status' => 'Revoked'],
    ]);

    $response->assertStatus(401);
    Event::assertNotDispatched(LicenseRevoked::class);
});

it('rejects unsigned activation responses and mismatched replay nonces', function () {
    $mismatchedData = [
        'status' => 'Active',
        'license_key' => $this->licenseKey,
        'nonce' => 'wrong-nonce',
    ];
    openssl_sign(CryptoVerifier::deterministicJsonEncode($mismatchedData), $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    Http::fake([
        'https://licentra.test/api/license/activate' => Http::sequence()
            ->push([
                'message' => 'License activated successfully',
                'data' => ['status' => 'Active', 'license_key' => $this->licenseKey],
            ], 200)
            ->push([
                'data' => $mismatchedData,
                'signature' => base64_encode($rawSig),
            ], 200),
    ]);

    expect(fn () => LicentraLaravel::activate())
        ->toThrow(Exception::class, 'missing required RSA signature');

    expect(fn () => LicentraLaravel::activate())
        ->toThrow(Exception::class, 'nonce replay verification');
});

it('invalidates cached license status and features when server rejects ping with 403', function () {
    $data = [
        'status' => 'Active',
        'license_key' => $this->licenseKey,
        'features' => ['premium'],
    ];
    openssl_sign(CryptoVerifier::deterministicJsonEncode($data), $rawSig, $this->privateKey, OPENSSL_ALGO_SHA256);

    Http::fake([
        'https://licentra.test/api/license/ping' => Http::sequence()
            ->push(['data' => $data, 'signature' => base64_encode($rawSig)], 200)
            ->push(['status' => 'invalid', 'message' => 'License expired or invalid'], 403),
    ]);

    expect(LicentraLaravel::ping())->toBeTrue();
    expect(LicentraLaravel::isLicensed())->toBeTrue();
    expect(LicentraLaravel::hasFeature('premium'))->toBeTrue();

    // Force fresh ping after revocation
    Cache::forget("licentra_ping_{$this->licenseKey}");

    expect(LicentraLaravel::ping())->toBeFalse();
    expect(LicentraLaravel::isLicensed())->toBeFalse();
    expect(LicentraLaravel::hasFeature('premium'))->toBeFalse();
});

it('respects end-of-day valid_until, grace_period_days, and machine/domain bindings for offline licenses', function () {
    // Expired yesterday, but within 3-day grace period => valid
    $gracePayload = [
        'license_key' => $this->licenseKey,
        'valid_until' => date('Y-m-d', strtotime('-1 day')),
        'grace_period_days' => 3,
        'machine_hash' => 'machine-abc',
        'domain' => 'https://www.example.test',
    ];
    openssl_sign(CryptoVerifier::deterministicJsonEncode($gracePayload), $sig1, $this->privateKey, OPENSSL_ALGO_SHA256);
    $graceLic = json_encode(['payload' => $gracePayload, 'signature' => base64_encode($sig1)]);

    $verified = CryptoVerifier::verifyOfflineLicense($graceLic, $this->publicKey, 'machine-abc', 'example.test');
    expect($verified['license_key'])->toBe($this->licenseKey);

    expect(fn () => CryptoVerifier::verifyOfflineLicense($graceLic, $this->publicKey, 'wrong-machine'))
        ->toThrow(RuntimeException::class, 'different machine');

    expect(fn () => CryptoVerifier::verifyOfflineLicense($graceLic, $this->publicKey, 'machine-abc', 'other.test'))
        ->toThrow(RuntimeException::class, 'different domain');

    // Past grace period => expired
    $expiredPayload = [
        'license_key' => $this->licenseKey,
        'valid_until' => date('Y-m-d', strtotime('-5 days')),
        'grace_period_days' => 2,
    ];
    openssl_sign(CryptoVerifier::deterministicJsonEncode($expiredPayload), $sig2, $this->privateKey, OPENSSL_ALGO_SHA256);
    $expiredLic = json_encode(['payload' => $expiredPayload, 'signature' => base64_encode($sig2)]);

    expect(fn () => CryptoVerifier::verifyOfflineLicense($expiredLic, $this->publicKey))
        ->toThrow(RuntimeException::class, 'expired');
});

it('loads RSA public key from configured public_key_path file when public_key env is empty', function () {
    $keyFile = sys_get_temp_dir().'/licentra_pub_'.uniqid().'.pem';
    file_put_contents($keyFile, $this->publicKey);

    config()->set('licentra-laravel.public_key', null);
    config()->set('licentra-laravel.public_key_path', $keyFile);

    $sdk = new Licentra\LicentraLaravel\LicentraLaravel(publicKey: null);
    expect($sdk->getPublicKey())->toBe(trim($this->publicKey));

    @unlink($keyFile);
});
