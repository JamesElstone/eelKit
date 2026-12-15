<?php
/** eelKit Framework; Copyright (c) 2026 James Elstone; BSD-3-Clause. */
declare(strict_types=1);

final class OidcTokenValidatorService
{
    public function __construct(private readonly IdentityHttpService $http = new IdentityHttpService(), private readonly ?Closure $clock = null) {}

    public function validate(string $token, array $settings, array $discovery, string $nonce): array
    {
        require_once dirname(__DIR__, 3) . '/third_party/autoload.php';
        if (strlen($token) > 65536 || count(explode('.', $token)) !== 3) { throw new RuntimeException('Invalid ID token.'); }
        $header = json_decode(base64_decode(strtr(explode('.', $token)[0], '-_', '+/'), true) ?: '', true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'RS256' || !is_string($header['kid'] ?? null)
            || strlen($header['kid']) > 255 || isset($header['jku'], $header['x5u']) || isset($header['jwk'])
            || isset($header['crit']) || isset($header['enc'])) { throw new RuntimeException('Unsupported ID token header.'); }
        if (isset($header['jku']) || isset($header['x5u'])) { throw new RuntimeException('Caller-supplied key URLs are forbidden.'); }
        $now = $this->clock === null ? time() : ($this->clock)();
        $jwks = $this->keys($settings, $discovery['jwks_uri'], $header['kid'], $now);
        $keys = [];
        foreach ($jwks['keys'] ?? [] as $key) {
            if (($key['kty'] ?? '') === 'RSA' && ($key['use'] ?? 'sig') === 'sig'
                && ($key['alg'] ?? 'RS256') === 'RS256' && (!isset($key['key_ops']) || in_array('verify', $key['key_ops'], true))) { $keys[] = $key; }
        }
        $leeway = Firebase\JWT\JWT::$leeway;
        $timestamp = Firebase\JWT\JWT::$timestamp;
        try {
            Firebase\JWT\JWT::$leeway = 60;
            Firebase\JWT\JWT::$timestamp = $now;
            $claims = (array)Firebase\JWT\JWT::decode($token, Firebase\JWT\JWK::parseKeySet(['keys' => $keys], 'RS256'));
        } finally { Firebase\JWT\JWT::$leeway = $leeway; Firebase\JWT\JWT::$timestamp = $timestamp; }
        $audiences = is_string($claims['aud'] ?? null) ? [$claims['aud']] : ($claims['aud'] ?? []);
        if (($claims['iss'] ?? '') !== $settings['issuer'] || !is_array($audiences)
            || !in_array($settings['client_id'], $audiences, true)
            || (count($audiences) > 1 && !isset($claims['azp']))
            || (isset($claims['azp']) && $claims['azp'] !== $settings['client_id'])
            || !is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 255
            || !is_int($claims['exp'] ?? null) || $claims['exp'] <= $now - 60
            || !is_int($claims['iat'] ?? null) || $claims['iat'] > $now + 60 || $claims['iat'] > $claims['exp']
            || (isset($claims['nbf']) && (!is_int($claims['nbf']) || $claims['nbf'] > $now + 60))
            || !is_string($claims['nonce'] ?? null) || $nonce === '' || !hash_equals($nonce, $claims['nonce'])) {
            throw new RuntimeException('ID token claims were rejected.');
        }
        return $claims;
    }

    private function keys(array $settings, string $uri, string $kid, int $now): array
    {
        $path = APP_CONFIG . 'oidc-jwks-' . hash('sha256', $settings['issuer'] . $uri) . '.json';
        $handle = fopen($path, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) { throw new RuntimeException('Signing-key cache unavailable.'); }
        try {
            chmod($path, 0600);
            $cached = json_decode(stream_get_contents($handle) ?: '{}', true);
            $known = false;
            foreach ($cached['jwks']['keys'] ?? [] as $key) { if (($key['kid'] ?? '') === $kid) { $known = true; } }
            $age = $now - (int)($cached['at'] ?? 0);
            if ($age >= 300 || (!$known && $age >= 10)) {
                $jwks = $this->http->request($settings, $uri);
                if (!is_array($jwks['keys'] ?? null) || count($jwks['keys']) > 64) { throw new RuntimeException('Invalid signing key set.'); }
                $cached = ['at' => $now, 'jwks' => $jwks];
                rewind($handle); ftruncate($handle, 0);
                if (fwrite($handle, json_encode($cached, JSON_THROW_ON_ERROR)) === false || !fflush($handle)) { throw new RuntimeException('Cannot persist signing-key cache.'); }
            }
            return $cached['jwks'] ?? ['keys' => []];
        } finally { flock($handle, LOCK_UN); fclose($handle); }
    }
}
