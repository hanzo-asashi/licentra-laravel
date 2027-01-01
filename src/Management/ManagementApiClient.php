<?php

declare(strict_types=1);

namespace Licentra\LicentraLaravel\Management;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Licentra\LicentraLaravel\Exceptions\LicentraApiException;

class ManagementApiClient
{
    private string $baseUrl;

    private string $apiToken;

    private bool $verifySsl;

    private int $timeoutSeconds;

    public function __construct(
        string $baseUrl,
        string $apiToken = '',
        bool $verifySsl = true,
        int $timeoutSeconds = 15,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiToken = trim($apiToken);
        $this->verifySsl = $verifySsl;
        $this->timeoutSeconds = max(1, $timeoutSeconds);
    }

    /**
     * Return a cloned client configured with a different Sanctum Bearer token.
     */
    public function withToken(string $apiToken): self
    {
        $clone = clone $this;
        $clone->apiToken = trim($apiToken);

        return $clone;
    }

    /**
     * Return a cloned client with a custom HTTP timeout in seconds.
     */
    public function timeout(int $seconds): self
    {
        $clone = clone $this;
        $clone->timeoutSeconds = max(1, $seconds);

        return $clone;
    }

    /**
     * Inspect authenticated user, available API scopes, and active token abilities.
     *
     * GET /api/v1/auth/abilities
     *
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    public function abilities(): array
    {
        return $this->decodeResponse(
            $this->request()->get($this->endpoint('/auth/abilities'))
        );
    }

    /**
     * List licenses with optional filters (customer_id, product_id, status, search, per_page, page).
     *
     * GET /api/v1/licenses
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    public function listLicenses(array $filters = []): array
    {
        return $this->decodeResponse(
            $this->request()->get($this->endpoint('/licenses'), $this->cleanQuery($filters))
        );
    }

    /**
     * Provision a new license (requires admin token with `licenses:create` scope).
     *
     * POST /api/v1/licenses
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    public function createLicense(array $payload): array
    {
        return $this->decodeResponse(
            $this->request()->post($this->endpoint('/licenses'), $payload)
        );
    }

    /**
     * Retrieve a single license by numeric ID or license key.
     *
     * GET /api/v1/licenses/{license}
     *
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    public function getLicense(int|string $licenseKeyOrId): array
    {
        $identifier = rawurlencode((string) $licenseKeyOrId);

        return $this->decodeResponse(
            $this->request()->get($this->endpoint("/licenses/{$identifier}"))
        );
    }

    /**
     * Update an existing license by numeric ID or license key.
     *
     * PATCH /api/v1/licenses/{license}
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    public function updateLicense(int|string $licenseKeyOrId, array $payload): array
    {
        $identifier = rawurlencode((string) $licenseKeyOrId);

        return $this->decodeResponse(
            $this->request()->patch($this->endpoint("/licenses/{$identifier}"), $payload)
        );
    }

    /**
     * Revoke a license by numeric ID or license key (requires `licenses:revoke` scope).
     *
     * POST /api/v1/licenses/{license}/revoke
     *
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    public function revokeLicense(int|string $licenseKeyOrId): array
    {
        $identifier = rawurlencode((string) $licenseKeyOrId);

        return $this->decodeResponse(
            $this->request()->post($this->endpoint("/licenses/{$identifier}/revoke"))
        );
    }

    /**
     * Suspend a license by numeric ID or license key (requires `licenses:revoke` scope).
     *
     * POST /api/v1/licenses/{license}/suspend
     *
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    public function suspendLicense(int|string $licenseKeyOrId): array
    {
        $identifier = rawurlencode((string) $licenseKeyOrId);

        return $this->decodeResponse(
            $this->request()->post($this->endpoint("/licenses/{$identifier}/suspend"))
        );
    }

    /**
     * Reactivate a license by numeric ID or license key (requires `licenses:update` scope).
     *
     * POST /api/v1/licenses/{license}/reactivate
     *
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    public function reactivateLicense(int|string $licenseKeyOrId): array
    {
        $identifier = rawurlencode((string) $licenseKeyOrId);

        return $this->decodeResponse(
            $this->request()->post($this->endpoint("/licenses/{$identifier}/reactivate"))
        );
    }

    /**
     * List products with optional filters (search, per_page, page).
     *
     * GET /api/v1/products
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    public function listProducts(array $filters = []): array
    {
        return $this->decodeResponse(
            $this->request()->get($this->endpoint('/products'), $this->cleanQuery($filters))
        );
    }

    /**
     * Retrieve a single product by numeric ID or slug.
     *
     * GET /api/v1/products/{product}
     *
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    public function getProduct(int|string $slugOrId): array
    {
        $identifier = rawurlencode((string) $slugOrId);

        return $this->decodeResponse(
            $this->request()->get($this->endpoint("/products/{$identifier}"))
        );
    }

    /**
     * List customers with optional filters (search, per_page, page).
     *
     * GET /api/v1/customers
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    public function listCustomers(array $filters = []): array
    {
        return $this->decodeResponse(
            $this->request()->get($this->endpoint('/customers'), $this->cleanQuery($filters))
        );
    }

    /**
     * Retrieve a single customer by numeric ID.
     *
     * GET /api/v1/customers/{customer}
     *
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    public function getCustomer(int $customerId): array
    {
        return $this->decodeResponse(
            $this->request()->get($this->endpoint("/customers/{$customerId}"))
        );
    }

    private function endpoint(string $path): string
    {
        return "{$this->baseUrl}/api/v1/".ltrim($path, '/');
    }

    /**
     * @throws LicentraApiException
     */
    private function request(): PendingRequest
    {
        if ($this->apiToken === '') {
            throw new LicentraApiException(
                'Licentra Management API token is not configured. Set LICENTRA_API_TOKEN or pass a token to management().',
                401
            );
        }

        return Http::withOptions(['verify' => $this->verifySsl])
            ->timeout($this->timeoutSeconds)
            ->acceptJson()
            ->asJson()
            ->withToken($this->apiToken);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function cleanQuery(array $query): array
    {
        return array_filter(
            $query,
            static fn (mixed $value): bool => $value !== null && $value !== ''
        );
    }

    /**
     * @return array<string, mixed>
     *
     * @throws LicentraApiException
     */
    private function decodeResponse(Response $response): array
    {
        $decoded = $response->json();
        /** @var array<string, mixed> $body */
        $body = is_array($decoded) ? $decoded : [];

        if ($response->failed()) {
            $message = is_string($body['message'] ?? null) && $body['message'] !== ''
                ? $body['message']
                : "Licentra Management API request failed with HTTP {$response->status()}.";

            /** @var array<string, mixed> $errors */
            $errors = is_array($body['errors'] ?? null) ? $body['errors'] : [];

            throw new LicentraApiException(
                message: $message,
                statusCode: $response->status(),
                errors: $errors,
                responseBody: $body,
            );
        }

        return $body;
    }
}
