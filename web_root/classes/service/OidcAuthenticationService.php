<?php
/** eelKit Framework; Copyright (c) 2026 James Elstone; BSD-3-Clause. */
declare(strict_types=1);

final class OidcAuthenticationService
{
    public function __construct(
        private readonly IdentityProviderStore $store = new IdentityProviderStore(),
        private readonly IdentityHttpService $http = new IdentityHttpService(),
    ) {}

    public function response(RequestFramework $request, SessionAuthenticationService $browser, string $device): ?ResponseFramework
    {
        $action = (string)$request->input('auth_action', '');
        if (!in_array($action, ['oidc_start', 'oidc_callback', 'oidc_logout', 'oidc_logout_callback'], true)) { return null; }
        $browser->startSession();
        if (!IdentityProviderStore::available()) { return ResponseFramework::html('Identity-provider support requires the database migrations.', 503); }
        $correlation = bin2hex(random_bytes(16));
        $trustedCallback = false;
        $stage = 'request_validation';
        try {
            $ip = (new UserSessionService())->buildRequestMetadata($device)['ip_address'];
            $this->store->limit('oidc-ip:' . $ip, 100, 300);
            if ($action === 'oidc_logout_callback') {
                $logout = $_SESSION['oidc_logout'] ?? []; unset($_SESSION['oidc_logout']);
                $state = $request->query('state');
                if (!is_string($state) || !is_string($logout['state'] ?? null) || !hash_equals($logout['state'], $state) || ($logout['until'] ?? 0) <= time()) { throw new RuntimeException('Invalid logout return transaction.'); }
                return ResponseFramework::redirect(ApplicationUrlFramework::path());
            }
            $provider = $this->store->provider();
            $settings = array_replace(IdentityProviderService::defaults(), $provider['settings']);
            if ($action === 'oidc_logout') { return $this->logout($request, $browser, $device, $settings); }
            if (!(bool)$provider['enabled']) { throw new RuntimeException('External sign-in is disabled.'); }
            if ($action === 'oidc_start') {
                if (!$request->isPost() || !$browser->isValidCsrfToken((string)$request->post('csrf_token', '')) || $device === '') { throw new RuntimeException('Invalid sign-in start request.'); }
                $this->store->limit('oidc-start:' . session_id(), 10, 300);
                $d = $this->http->discovery($settings);
                $transaction = ['state' => bin2hex(random_bytes(32)), 'nonce' => bin2hex(random_bytes(32)),
                    'verifier' => bin2hex(random_bytes(32)), 'device' => $device, 'until' => time() + 300,
                    'policy' => (int)$provider['policy_version'], 'callback' => IdentityProviderService::callbackUri()];
                $_SESSION['oidc_pending'] = $transaction;
                return ResponseFramework::redirect($d['authorization_endpoint'] . (str_contains($d['authorization_endpoint'], '?') ? '&' : '?') . http_build_query([
                    'response_type' => 'code', 'client_id' => $settings['client_id'], 'redirect_uri' => $transaction['callback'],
                    'scope' => 'openid profile email', 'state' => $transaction['state'], 'nonce' => $transaction['nonce'],
                    'code_challenge_method' => 'S256', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $transaction['verifier'], true)), '+/', '-_'), '='),
                ], '', '&', PHP_QUERY_RFC3986));
            }
            $transaction = $_SESSION['oidc_pending'] ?? []; unset($_SESSION['oidc_pending']);
            $this->store->limit('oidc-callback:' . session_id(), 20, 300);
            $state = $request->query('state'); $code = $request->query('code');
            if ($request->isPost() || !is_string($state) || !is_string($code) || $code === '' || strlen($code) > 8192
                || !is_string($transaction['state'] ?? null) || !hash_equals($transaction['state'], $state)
                || ($transaction['until'] ?? 0) <= time() || ($transaction['device'] ?? '') !== $device
                || ($transaction['policy'] ?? 0) !== (int)$provider['policy_version'] || $request->query('error') !== null
                || ($request->query('iss') !== null && $request->query('iss') !== $settings['issuer'])
                || ($transaction['callback'] ?? '') !== IdentityProviderService::callbackUri()) { throw new RuntimeException('Invalid or expired OIDC callback transaction.'); }
            $trustedCallback = true;
            $stage = 'provider_discovery';
            // State is consumed and browser binding checked before any network/code exchange.
            $d = $this->http->discovery($settings);
            $secret = (new IdentitySecretStore())->get($settings['client_secret_ref']);
            $form = ['grant_type' => 'authorization_code', 'client_id' => $settings['client_id'],
                'code' => $code, 'code_verifier' => $transaction['verifier'], 'redirect_uri' => $transaction['callback']];
            $basic = null;
            if ($settings['token_auth_method'] === 'client_secret_post') { $form['client_secret'] = $secret; }
            else { $basic = [$settings['client_id'], $secret]; }
            $stage = 'code_exchange';
            $tokens = $this->http->request($settings, $d['token_endpoint'], $form, null, $basic);
            if (!is_string($tokens['id_token'] ?? null)) { throw new RuntimeException('An ID token was not returned.'); }
            $stage = 'id_token_validation';
            $claims = (new OidcTokenValidatorService($this->http))->validate($tokens['id_token'], $settings, $d, $transaction['nonce']);
            $stage = 'account_resolution';
            $identity = (new ExternalIdentityService($this->store))->provision($claims, $transaction['policy']);
            $assurance = array_intersect_key($claims, ['acr' => true, 'amr' => true]);
            $deadline = min($claims['exp'], time() + $settings['session_max']);
            // No access/refresh tokens are stored. ID token is retained only for RP logout.
            $stage = 'session_creation';
            (new UserSessionService())->finalizeAuthentication($browser, $identity['user_id'], $device, $identity['email'], null, [
                'identity_id' => $identity['identity_id'], 'mapping_id' => $identity['mapping_id'], 'policy_version' => $transaction['policy'],
                'deadline' => $deadline, 'assurance' => $assurance,
                'logout_token' => isset($d['end_session_endpoint']) ? $tokens['id_token'] : null,
            ]);
            unset($tokens);
            return ResponseFramework::redirect(ApplicationUrlFramework::path());
        } catch (Throwable $e) {
            unset($_SESSION['oidc_pending']);
            // Only a valid browser-bound transaction may clear existing authentication; unsolicited GETs cannot force logout.
            if ($trustedCallback) { $browser->logout(); }
            // Map only known fixed messages; never persist arbitrary exception text or token contents.
            $reason = match ($e->getMessage()) {
                'Invalid or expired OIDC callback transaction.' => 'invalid_callback_transaction',
                'A verified eligible identity is required.' => 'verified_email_required',
                'A nonempty application role claim is required.' => 'application_roles_missing',
                'Malformed application role claim.' => 'application_roles_malformed',
                'No eligible local role mapping.' => 'no_matching_role_mapping',
                'External account provisioning is disabled.' => 'account_creation_disabled',
                'Email belongs to an existing account; automatic linking is forbidden.' => 'local_email_conflict',
                'The local external account is not active.' => 'external_account_inactive',
                'ID token claims were rejected.' => 'id_token_claims_rejected',
                default => 'operation_failed',
            };
            try { $this->store->audit('external_operation_failed', null, null, ['operation' => $action, 'category' => get_class($e), 'stage' => $stage, 'reason' => $reason], $correlation); } catch (Throwable) { /* Authentication is still denied when audit storage fails. */ }
            $message = 'OIDC sign-in could not be completed.';
            if ($e instanceof ExternalAccountCreationDisabledException) {
                $appName = trim((string)AppConfigurationStore::get('app_name', 'eelKit Framework'));
                $message = 'New user creation not enabled in ' . ($appName !== '' ? $appName : 'eelKit Framework') . '.';
            }
            return ResponseFramework::html('<p>' . HelperFramework::escape($message) . ' Contact your administrator with reference <code>' . HelperFramework::escape($correlation) . '</code>.</p><p><a href="' . HelperFramework::escape(ApplicationUrlFramework::path()) . '">Return to sign-in</a></p>', 400);
        }
    }

    private function logout(RequestFramework $request, SessionAuthenticationService $browser, string $device, array $settings): ResponseFramework
    {
        if (!$request->isPost() || !$browser->isValidCsrfToken((string)$request->post('csrf_token', ''))) { throw new RuntimeException('Invalid logout request.'); }
        $id = $browser->authenticatedUserId($device); $hash = $browser->authenticatedSessionTokenHash();
        $external = $id > 0 ? InterfaceDB::fetchOne('SELECT s.*, i.issuer, i.client_id FROM external_sessions s JOIN external_identities i ON i.id = s.identity_id WHERE s.user_id = :id AND s.session_hash = :hash', ['id' => $id, 'hash' => $hash]) : null;
        $logoutToken = is_array($external) && $external['issuer'] === $settings['issuer'] && $external['client_id'] === $settings['client_id'] ? $external['logout_token'] : null;
        try {
            (new UserSessionService())->clearAuthenticatedSession($id, $hash);
            if ($id > 0) { InterfaceDB::prepareExecute('DELETE FROM external_sessions WHERE user_id = :id AND session_hash = :hash', ['id' => $id, 'hash' => $hash]); }
        } finally { $browser->logout(); }
        if (!is_string($logoutToken) || $logoutToken === '') { return ResponseFramework::redirect(ApplicationUrlFramework::path()); }
        $d = $this->http->discovery($settings);
        if (!isset($d['end_session_endpoint'])) { return ResponseFramework::redirect(ApplicationUrlFramework::path()); }
        $state = bin2hex(random_bytes(32)); $_SESSION['oidc_logout'] = ['state' => $state, 'until' => time() + 300];
        return ResponseFramework::redirect($d['end_session_endpoint'] . '?' . http_build_query([
            'id_token_hint' => $logoutToken, 'client_id' => $settings['client_id'], 'state' => $state,
            'post_logout_redirect_uri' => IdentityProviderService::callbackUri('oidc_logout_callback'),
        ], '', '&', PHP_QUERY_RFC3986));
    }
}
