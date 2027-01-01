<?php

declare(strict_types=1);

namespace Licentra\LicentraLaravel\Support;

use Exception;
use RuntimeException;

class CryptoVerifier
{
    public static function deterministicJsonEncode(array $data): string
    {
        $sortKeys = static function (array &$arr) use (&$sortKeys): void {
            ksort($arr);
            foreach ($arr as &$value) {
                if (is_array($value)) {
                    $sortKeys($value);
                }
            }
        };

        $sortKeys($data);

        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Verify RSA-256 signature (SHA256withRSA) against data string.
     */
    public static function verifySignature(string $data, string $signature, string $publicKey): bool
    {
        $decodedSignature = base64_decode($signature, true);
        if ($decodedSignature === false) {
            return false;
        }

        $result = openssl_verify($data, $decodedSignature, $publicKey, OPENSSL_ALGO_SHA256);

        return $result === 1;
    }

    /**
     * Verify offline license file content (.lic JSON format).
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public static function verifyOfflineLicense(
        string $jsonContent,
        string $publicKey,
        ?string $expectedMachineHash = null,
        ?string $expectedDomain = null,
    ): array {
        $data = json_decode($jsonContent, true);
        if (! is_array($data) || ! isset($data['payload'], $data['signature'])) {
            throw new RuntimeException('Invalid offline license file format.');
        }

        /** @var array<string, mixed> $payload */
        $payload = $data['payload'];
        /** @var string $signature */
        $signature = $data['signature'];

        $payloadString = self::deterministicJsonEncode($payload);

        if (! self::verifySignature($payloadString, $signature, $publicKey)) {
            throw new RuntimeException('Offline license signature verification failed.');
        }

        // Validate expiration if valid_until exists (date-only strings expire at end of day + grace period)
        if (! empty($payload['valid_until'])) {
            $rawValidUntil = trim((string) $payload['valid_until']);
            $isDateOnly = (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawValidUntil);
            $validUntil = strtotime($isDateOnly ? "{$rawValidUntil} 23:59:59" : $rawValidUntil);
            $graceDays = max(0, (int) ($payload['grace_period_days'] ?? 0));

            if ($validUntil !== false && time() > ($validUntil + ($graceDays * 86400))) {
                throw new RuntimeException('Offline license has expired.');
            }
        }

        // Validate valid_from if exists
        if (! empty($payload['valid_from'])) {
            $validFrom = strtotime((string) $payload['valid_from']);
            if ($validFrom !== false && time() < $validFrom) {
                throw new RuntimeException('Offline license is not yet active.');
            }
        }

        // Validate machine_hash binding when both payload and caller provide one
        if ($expectedMachineHash !== null && ! empty($payload['machine_hash'])) {
            if (! hash_equals((string) $payload['machine_hash'], $expectedMachineHash)) {
                throw new RuntimeException('Offline license is bound to a different machine.');
            }
        }

        // Validate domain binding when both payload and caller provide one
        if ($expectedDomain !== null && ! empty($payload['domain'])) {
            $normalize = static function (string $url): string {
                $parsed = parse_url(mb_strtolower(trim($url)));
                $host = $parsed['host'] ?? $parsed['path'] ?? $url;

                return (string) preg_replace('/^www\./', '', $host);
            };

            if ($normalize((string) $payload['domain']) !== $normalize($expectedDomain)) {
                throw new RuntimeException('Offline license is bound to a different domain.');
            }
        }

        return $payload;
    }

    /**
     * Verify RS256 JWT license token.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public static function verifyJwt(string $jwt, string $publicKey): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new RuntimeException('Invalid JWT format.');
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;

        $decodedHeader = self::base64UrlDecode($headerB64);
        /** @var array<string, mixed>|null $header */
        $header = json_decode($decodedHeader, true);
        if (! is_array($header) || ($header['alg'] ?? null) !== 'RS256') {
            throw new RuntimeException('Unsupported or invalid JWT algorithm.');
        }

        $signatureInput = $headerB64.'.'.$payloadB64;
        $rawSignature = self::base64UrlDecode($sigB64);

        $result = openssl_verify($signatureInput, $rawSignature, $publicKey, OPENSSL_ALGO_SHA256);
        if ($result !== 1) {
            throw new RuntimeException('Invalid JWT signature.');
        }

        $decodedPayload = self::base64UrlDecode($payloadB64);
        /** @var array<string, mixed>|null $payload */
        $payload = json_decode($decodedPayload, true);
        if (! is_array($payload)) {
            throw new RuntimeException('Invalid JWT payload.');
        }

        if (isset($payload['nbf']) && time() < (int) $payload['nbf']) {
            throw new RuntimeException('JWT license token is not yet valid.');
        }

        if (isset($payload['exp']) && time() > (int) $payload['exp']) {
            throw new RuntimeException('JWT license token has expired.');
        }

        return $payload;
    }

    private static function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder !== 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode(strtr($data, '-_', '+/')) ?: '';
    }
}
