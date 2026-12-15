<?php
/** eelKit Framework; Copyright (c) 2026 James Elstone; BSD-3-Clause. */
declare(strict_types=1);

final class IdentityHttpService
{
    public function __construct(private readonly ?Closure $transport = null) {}

    public static function origin(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || empty($p['host'])
            || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Identity provider endpoints require HTTPS without credentials or fragments.');
        }
        return 'https://' . strtolower($p['host']) . ':' . ($p['port'] ?? 443);
    }

    public function request(array $settings, string $url, ?array $form = null, ?string $bearer = null, ?array $basic = null): array
    {
        $origin = self::origin($url);
        $approved = array_merge([self::origin($settings['issuer'])], $settings['approved_origins'] ?? []);
        if (!in_array($origin, $approved, true)) { throw new RuntimeException('Identity endpoint origin is not approved.'); }
        if ($this->transport !== null) { return ($this->transport)($settings, $url, $form, $bearer, $basic); }
        if (!extension_loaded('curl')) { throw new RuntimeException('PHP cURL support is required for OIDC.'); }
        $ch = curl_init($url);
        $body = '';
        $headers = ['Accept: application/json'];
        if ($form !== null) { $headers[] = 'Content-Type: application/x-www-form-urlencoded'; }
        if ($bearer !== null) { $headers[] = 'Authorization: Bearer ' . $bearer; }
        if ($basic !== null) { $headers[] = 'Authorization: Basic ' . base64_encode(urlencode($basic[0]) . ':' . urlencode($basic[1])); }
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 1048576) { return 0; }
                $body .= $chunk; return strlen($chunk);
            },
        ]);
        if (($settings['ca_bundle'] ?? '') !== '') { curl_setopt($ch, CURLOPT_CAINFO, $settings['ca_bundle']); }
        if ($form !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form, '', '&', PHP_QUERY_RFC3986)); }
        if (curl_exec($ch) === false) { throw new RuntimeException('OIDC TLS/network request failed (cURL ' . curl_errno($ch) . ').'); }
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($status < 200 || $status >= 300) { throw new RuntimeException('OIDC endpoint returned HTTP ' . $status . '. Check TLS, client credentials, scopes and permissions.'); }
        $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) { throw new RuntimeException('Invalid OIDC response.'); }
        return $decoded;
    }

    public function discovery(array $settings): array
    {
        $d = $this->request($settings, rtrim($settings['issuer'], '/') . '/.well-known/openid-configuration');
        if (($d['issuer'] ?? '') !== $settings['issuer']
            || !in_array('S256', $d['code_challenge_methods_supported'] ?? [], true)) {
            throw new RuntimeException('Discovery issuer or mandatory PKCE S256 support does not match.');
        }
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            if (!is_string($d[$key] ?? null) || !in_array(self::origin($d[$key]), array_merge([self::origin($settings['issuer'])], $settings['approved_origins'] ?? []), true)) {
                throw new RuntimeException('Discovery contains an unapproved endpoint.');
            }
        }
        if (isset($d['end_session_endpoint'])) {
            if (!in_array(self::origin($d['end_session_endpoint']), array_merge([self::origin($settings['issuer'])], $settings['approved_origins'] ?? []), true)) { throw new RuntimeException('Unapproved logout endpoint.'); }
        }
        return $d;
    }
}
