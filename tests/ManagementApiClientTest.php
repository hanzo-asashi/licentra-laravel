<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Licentra\LicentraLaravel\Exceptions\LicentraApiException;
use Licentra\LicentraLaravel\Facades\LicentraLaravel;

beforeEach(function () {
    config()->set('licentra-laravel.url', 'https://licentra.test');
    config()->set('licentra-laravel.api_token', 'test-sanctum-token');
    config()->set('licentra-laravel.verify_ssl', false);
});

it('fetches authenticated token abilities via /api/v1/auth/abilities', function () {
    Http::fake([
        'https://licentra.test/api/v1/auth/abilities' => Http::response([
            'user' => ['id' => 1, 'email' => 'admin@licentra.test', 'customer_id' => null],
            'available_scopes' => ['licenses:read' => 'Melihat Lisensi (licenses:read)'],
            'token_scopes' => ['licenses:read', 'products:read'],
        ], 200),
    ]);

    $result = LicentraLaravel::management()->abilities();

    expect($result['token_scopes'])->toBe(['licenses:read', 'products:read']);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://licentra.test/api/v1/auth/abilities'
            && $request->hasHeader('Authorization', 'Bearer test-sanctum-token');
    });
});

it('supports full license management lifecycle endpoints via /api/v1/licenses', function () {
    Http::fake([
        'https://licentra.test/api/v1/licenses?*' => Http::response([
            'data' => [['id' => 10, 'license_key' => 'LCN-ACDE-FGHJ-KMNP-QRST', 'status' => 'Active']],
            'meta' => ['current_page' => 1, 'per_page' => 10, 'total' => 1],
        ], 200),
        'https://licentra.test/api/v1/licenses' => Http::response([
            'data' => ['id' => 11, 'license_key' => 'LCN-NEW2-3456-79AC-DEFG', 'status' => 'Active'],
        ], 201),
        'https://licentra.test/api/v1/licenses/LCN-NEW2-3456-79AC-DEFG' => Http::sequence()
            ->push(['data' => ['id' => 11, 'license_key' => 'LCN-NEW2-3456-79AC-DEFG', 'status' => 'Active']], 200)
            ->push(['data' => ['id' => 11, 'license_key' => 'LCN-NEW2-3456-79AC-DEFG', 'auto_renew' => true]], 200),
        'https://licentra.test/api/v1/licenses/LCN-NEW2-3456-79AC-DEFG/suspend' => Http::response([
            'data' => ['id' => 11, 'status' => 'Suspended'],
        ], 200),
        'https://licentra.test/api/v1/licenses/LCN-NEW2-3456-79AC-DEFG/reactivate' => Http::response([
            'data' => ['id' => 11, 'status' => 'Active'],
        ], 200),
        'https://licentra.test/api/v1/licenses/LCN-NEW2-3456-79AC-DEFG/revoke' => Http::response([
            'data' => ['id' => 11, 'status' => 'Revoked'],
        ], 200),
    ]);

    $client = LicentraLaravel::management();

    $list = $client->listLicenses(['status' => 'Active', 'per_page' => 10, 'search' => null]);
    expect($list['data'])->toHaveCount(1);

    $created = $client->createLicense(['product_id' => 1, 'max_machines' => 3]);
    $key = $created['data']['license_key'];
    expect($key)->toBe('LCN-NEW2-3456-79AC-DEFG');

    expect($client->getLicense($key)['data']['id'])->toBe(11);
    expect($client->updateLicense($key, ['auto_renew' => true])['data']['auto_renew'])->toBeTrue();
    expect($client->suspendLicense($key)['data']['status'])->toBe('Suspended');
    expect($client->reactivateLicense($key)['data']['status'])->toBe('Active');
    expect($client->revokeLicense($key)['data']['status'])->toBe('Revoked');

    Http::assertSent(fn (Request $r): bool => $r->method() === 'PATCH'
        && $r->url() === 'https://licentra.test/api/v1/licenses/LCN-NEW2-3456-79AC-DEFG'
        && $r['auto_renew'] === true);
});

it('fetches products and customers via /api/v1/products and /api/v1/customers', function () {
    Http::fake([
        'https://licentra.test/api/v1/products?*' => Http::response([
            'data' => [['id' => 1, 'slug' => 'aquanusa-ai', 'name' => 'AquaNusa AI']],
        ], 200),
        'https://licentra.test/api/v1/products/aquanusa-ai' => Http::response([
            'data' => ['id' => 1, 'slug' => 'aquanusa-ai', 'name' => 'AquaNusa AI'],
        ], 200),
        'https://licentra.test/api/v1/customers?*' => Http::response([
            'data' => [['id' => 5, 'name' => 'PT Nusantara']],
        ], 200),
        'https://licentra.test/api/v1/customers/5' => Http::response([
            'data' => ['id' => 5, 'name' => 'PT Nusantara'],
        ], 200),
    ]);

    $client = LicentraLaravel::management()->withToken('custom-override-token');

    expect($client->listProducts(['search' => 'aqua'])['data'][0]['slug'])->toBe('aquanusa-ai');
    expect($client->getProduct('aquanusa-ai')['data']['id'])->toBe(1);
    expect($client->listCustomers(['search' => 'Nusantara'])['data'][0]['id'])->toBe(5);
    expect($client->getCustomer(5)['data']['name'])->toBe('PT Nusantara');

    Http::assertSent(fn (Request $r): bool => $r->hasHeader('Authorization', 'Bearer custom-override-token'));
});

it('throws LicentraApiException when token is missing or server returns 403/422 errors', function () {
    config()->set('licentra-laravel.api_token', null);

    expect(fn () => LicentraLaravel::management()->abilities())
        ->toThrow(LicentraApiException::class, 'token is not configured');

    Http::fake([
        'https://licentra.test/api/v1/licenses' => Http::response([
            'message' => 'The product id field is required.',
            'errors' => ['product_id' => ['The product id field is required.']],
        ], 422),
    ]);

    try {
        LicentraLaravel::management('valid-token')->createLicense([]);
        test()->fail('Expected LicentraApiException to be thrown.');
    } catch (LicentraApiException $e) {
        expect($e->statusCode)->toBe(422);
        expect($e->errors)->toHaveKey('product_id');
        expect($e->getMessage())->toBe('The product id field is required.');
    }
});
