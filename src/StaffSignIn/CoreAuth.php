<?php

namespace Inly\CoreWeb\StaffSignIn;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * core-auth as this site's OpenID provider: the authorize link, the code
 * redeemed for an id_token on the site's client, and that id_token checked
 * against core-auth's published keys. Only ES256, the one algorithm
 * core-auth signs with.
 */
class CoreAuth
{
    /** Seconds of clock difference tolerated on exp, nbf and iat. */
    private const LEEWAY = 60;

    private const JWKS_CACHE_SECONDS = 600;

    public function issuer(): string
    {
        return rtrim((string) config('core-web.staff_sign_in.issuer'), '/');
    }

    public function clientId(): string
    {
        return (string) config('core-web.staff_sign_in.client_id');
    }

    /** Both halves of the site's client, without which there is no staff sign-in here. */
    public function configured(): bool
    {
        return $this->issuer() !== '' && $this->clientId() !== '' && (string) config('core-web.staff_sign_in.client_secret') !== '';
    }

    /** @param array{state: string, nonce: string, challenge: string} $request */
    public function authorizeUrl(string $redirectUri, array $request): string
    {
        return $this->issuer().'/oidc/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirectUri,
            'scope' => 'openid email profile',
            'state' => $request['state'],
            'nonce' => $request['nonce'],
            'code_challenge' => $request['challenge'],
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The code redeemed on the site's client, HTTP Basic as RFC 6749 §2.3.1
     * writes it (each half form-encoded). Returns the raw id_token.
     */
    public function redeem(string $code, string $redirectUri, string $verifier): string
    {
        try {
            $response = Http::asForm()
                ->timeout($this->timeout())
                ->withBasicAuth(urlencode($this->clientId()), urlencode((string) config('core-web.staff_sign_in.client_secret')))
                ->post($this->issuer().'/oidc/token', [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $redirectUri,
                    'code_verifier' => $verifier,
                ]);
        } catch (Throwable $e) {
            throw new RuntimeException('core-auth did not answer: '.$e->getMessage(), previous: $e);
        }

        $idToken = $response->json('id_token');

        if ($response->status() === 400 && $response->json('error') === 'invalid_grant') {
            throw new CodeRefused('core-auth refused the code: HTTP '.$response->status().' '.(string) $response->json('error'));
        }

        if (! $response->successful() || ! is_string($idToken)) {
            throw new RuntimeException('core-auth refused the code: HTTP '.$response->status().' '.(string) $response->json('error'));
        }

        return $idToken;
    }

    /**
     * The id_token's claims once its signature, issuer, audience, lifetime
     * and nonce hold; null when any does not.
     *
     * @return array<string, mixed>|null
     */
    public function verify(string $idToken, string $nonce): ?array
    {
        $parts = explode('.', $idToken);

        if (count($parts) !== 3) {
            return null;
        }

        [$encodedHeader, $encodedClaims, $encodedSignature] = $parts;
        $header = self::decodeJson($encodedHeader);
        $claims = self::decodeJson($encodedClaims);
        $signature = self::base64UrlDecode($encodedSignature);

        if ($header === null || $claims === null || $signature === null || ($header['alg'] ?? null) !== 'ES256' || ! is_string($header['kid'] ?? null)) {
            return null;
        }

        $key = $this->publicKey($header['kid']);

        if ($key === null || strlen($signature) !== 64) {
            return null;
        }

        if (openssl_verify($encodedHeader.'.'.$encodedClaims, self::derSignature($signature), $key, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }

        return $this->claimsHold($claims, $nonce) ? $claims : null;
    }

    /** @param array<string, mixed> $claims */
    private function claimsHold(array $claims, string $nonce): bool
    {
        $now = time();

        return ($claims['iss'] ?? null) === $this->issuer()
            && ($claims['aud'] ?? null) === $this->clientId()
            && is_int($claims['exp'] ?? null) && $claims['exp'] > $now - self::LEEWAY
            && (! isset($claims['nbf']) || (is_int($claims['nbf']) && $claims['nbf'] <= $now + self::LEEWAY))
            && (! isset($claims['iat']) || (is_int($claims['iat']) && $claims['iat'] <= $now + self::LEEWAY))
            && is_string($claims['nonce'] ?? null) && hash_equals($nonce, $claims['nonce']);
    }

    /**
     * The key core-auth signed with, from its JWKS. An unknown key id reads
     * the set again once, since core-auth publishes its next key before it
     * signs with it; a forged kid cannot make it read more often than that.
     */
    private function publicKey(string $kid): mixed
    {
        $cacheKey = 'core-web:staff-sign-in:jwks:'.sha1($this->issuer());
        $keys = Cache::get($cacheKey);

        if (! is_array($keys) || ! isset($keys[$kid])) {
            if (Cache::has($cacheKey.':fresh') && is_array($keys)) {
                return null;
            }

            $keys = $this->fetchKeys();
            Cache::put($cacheKey, $keys, self::JWKS_CACHE_SECONDS);
            Cache::put($cacheKey.':fresh', true, 60);
        }

        $pem = $keys[$kid] ?? null;

        return is_string($pem) ? openssl_pkey_get_public($pem) ?: null : null;
    }

    /** @return array<string, string> kid => PEM, P-256 signing keys only */
    private function fetchKeys(): array
    {
        try {
            $response = Http::timeout($this->timeout())->acceptJson()->get($this->issuer().'/oidc/jwks');
        } catch (Throwable $e) {
            throw new RuntimeException('core-auth did not publish its keys: '.$e->getMessage(), previous: $e);
        }

        if (! $response->successful() || ! is_array($response->json('keys'))) {
            throw new RuntimeException('core-auth did not publish its keys: HTTP '.$response->status());
        }

        $keys = [];

        foreach ($response->json('keys') as $jwk) {
            if (! is_array($jwk) || ($jwk['kty'] ?? null) !== 'EC' || ($jwk['crv'] ?? null) !== 'P-256' || ! is_string($jwk['kid'] ?? null) || (isset($jwk['use']) && $jwk['use'] !== 'sig')) {
                continue;
            }

            $x = self::base64UrlDecode((string) ($jwk['x'] ?? ''));
            $y = self::base64UrlDecode((string) ($jwk['y'] ?? ''));

            if ($x === null || $y === null || strlen($x) !== 32 || strlen($y) !== 32) {
                continue;
            }

            $keys[$jwk['kid']] = self::pem($x, $y);
        }

        return $keys;
    }

    /** A P-256 point as a SubjectPublicKeyInfo PEM: the fixed DER prefix for id-ecPublicKey on prime256v1, then the uncompressed point. */
    private static function pem(string $x, string $y): string
    {
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200')."\x04".$x.$y;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    /** JWS carries r and s as 32 bytes each; OpenSSL wants an ASN.1 SEQUENCE of two INTEGERs. */
    private static function derSignature(string $raw): string
    {
        $integer = function (string $bytes): string {
            $bytes = ltrim($bytes, "\x00");

            if ($bytes === '' || ord($bytes[0]) > 0x7F) {
                $bytes = "\x00".$bytes;
            }

            return "\x02".chr(strlen($bytes)).$bytes;
        };

        $sequence = $integer(substr($raw, 0, 32)).$integer(substr($raw, 32));

        return "\x30".chr(strlen($sequence)).$sequence;
    }

    /** @return array<string, mixed>|null */
    private static function decodeJson(string $segment): ?array
    {
        $json = self::base64UrlDecode($segment);
        $decoded = $json === null ? null : json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }

    private static function base64UrlDecode(string $segment): ?string
    {
        if ($segment === '' || preg_match('/^[A-Za-z0-9_-]+$/', $segment) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr($segment, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    private function timeout(): int
    {
        return max(1, (int) config('core-web.staff_sign_in.timeout', 10));
    }
}
