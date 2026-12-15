<?php
/** eelKit Framework; Copyright (c) 2026 James Elstone; BSD-3-Clause. */
declare(strict_types=1);

final class IdentityProviderService
{
    public function __construct(
        private readonly IdentityProviderStore $store = new IdentityProviderStore(),
        private readonly IdentityHttpService $http = new IdentityHttpService(),
        private readonly IdentitySecretStore $secrets = new IdentitySecretStore(),
    ) {}

    public function requireAdmin(int $actor, bool $recent = true): array
    {
        $session = new SessionAuthenticationService();
        $device = (string)AntiFraudService::instance()->requestValue('Client-Device-ID');
        $user = InterfaceDB::fetchOne('SELECT * FROM users WHERE id = :id', ['id' => $actor]);
        if ($actor <= 0 || $session->authenticatedUserId($device) !== $actor || !is_array($user)
            || (int)$user['role_id'] !== -1 || (int)$user['is_active'] !== 1
            || ($user['account_status'] ?? 'active') !== 'active' || ($user['authentication_mode'] ?? 'local') !== 'local'
            || !hash_equals((string)($user['current_session_token_hash'] ?? ''), $session->authenticatedSessionTokenHash())) {
            throw new RuntimeException('A signed-in local administrator is required.');
        }
        $proof = $_SESSION['identity_provider_reauth'] ?? [];
        if ($recent && (($proof['user'] ?? 0) !== $actor || ($proof['hash'] ?? '') !== $session->authenticatedSessionTokenHash() || ($proof['until'] ?? 0) <= time())) {
            throw new RuntimeException('Confirm your local administrator password and OTP before changing identity settings.');
        }
        return $user;
    }

    public function reauthenticate(int $actor, string $password, string $code): void
    {
        $this->requireAdmin($actor, false);
        $this->store->limit('reauth:' . $actor, 5, 300);
        $user = (new UserAuthenticationService())->authenticateByUserId($actor, $password);
        $otp = new OtpService();
        if (!is_array($user) || (($otp->isOTPenabled($actor) || (int)($user['otp_required'] ?? 1) === 1)
            && (!$otp->isOTPenabled($actor) || !$otp->checkOTP($actor, $code)))) {
            unset($_SESSION['identity_provider_reauth']);
            throw new RuntimeException('Administrator reauthentication was rejected.');
        }
        $_SESSION['identity_provider_reauth'] = ['user' => $actor, 'hash' => (new SessionAuthenticationService())->authenticatedSessionTokenHash(), 'until' => time() + 300];
        $this->store->audit('administrator_reauthenticated', $actor);
    }

    public static function defaults(): array
    {
        return ['label' => 'OIDC', 'provider_type' => 'oidc', 'roles_claim' => 'roles', 'manual_roles' => [], 'token_auth_method' => 'client_secret_basic', 'issuer' => '', 'client_id' => '', 'import_client_id' => '',
            'client_secret_ref' => '', 'import_secret_ref' => '', 'ca_bundle' => '', 'approved_origins' => [],
            'provision' => false, 'default_role' => 0, 'session_max' => 900];
    }

    public function settings(): array { return array_replace(self::defaults(), $this->store->provider()['settings']); }

    public static function callbackUri(string $action = 'oidc_callback'): string
    {
        $base = (string)AppConfigurationStore::get('invitation.base_url_override', '');
        if ($base === '') { throw new RuntimeException('Set an explicit External Base Web URL in Web Environment first.'); }
        $base = ApplicationUrlFramework::normalisePublicBaseUrl($base);
        $p = parse_url($base);
        $host = strtolower($p['host'] ?? '');
        if (($p['scheme'] ?? '') !== 'https' && !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) && !str_ends_with($host, '.localhost')) {
            throw new RuntimeException('The canonical external URL must use HTTPS (loopback development is allowed).');
        }
        return $base . '/?auth_action=' . rawurlencode($action);
    }

    public function dashboard(int $actor): array
    {
        $this->requireAdmin($actor, false);
        if (!IdentityProviderStore::available()) { return ['ready' => false]; }
        $p = $this->store->provider(); $s = $this->settings();
        $s['client_secret_configured'] = $s['client_secret_ref'] !== '';
        $s['import_secret_configured'] = $s['import_secret_ref'] !== '';
        unset($s['client_secret_ref'], $s['import_secret_ref']);
        try { $callback = self::callbackUri(); $error = ''; } catch (Throwable $e) { $callback = ''; $error = $e->getMessage(); }
        return ['ready' => true, 'settings' => $s, 'enabled' => (bool)$p['enabled'],
            'tested' => $p['tested_hash'] === self::fingerprint($this->settings()), 'last_import_at' => $p['last_import_at'],
            'callback' => $callback, 'configuration_error' => $error, 'roles' => $this->store->roles(),
            'local_roles' => (new RoleRepository())->listRoles(),
            'preview' => $_SESSION['identity_import_preview']['summary'] ?? null,
            'preview_token' => $_SESSION['identity_import_preview']['token'] ?? '',
            'reauth_until' => $_SESSION['identity_provider_reauth']['until'] ?? 0];
    }

    public static function fingerprint(array $settings): string { return hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR)); }

    public function save(int $actor, array $input): void
    {
        $this->requireAdmin($actor);
        $previous = $this->settings(); $s = $previous;
        foreach (['label', 'issuer', 'client_id', 'import_client_id', 'ca_bundle', 'roles_claim', 'provider_type', 'token_auth_method'] as $field) { $s[$field] = trim((string)($input[$field] ?? '')); }
        if ($s['label'] === '' || strlen($s['label']) > 80 || $s['issuer'] === '' || strlen($s['issuer']) > 1024) { throw new InvalidArgumentException('Provide a label and the exact HTTPS issuer URL.'); }
        IdentityHttpService::origin($s['issuer']);
        $issuer = parse_url($s['issuer']);
        if (isset($issuer['query']) || ($s['provider_type'] === 'keycloak' && !preg_match('#/realms/[^/]+$#D', $issuer['path'] ?? ''))) { throw new InvalidArgumentException('Use the exact Keycloak /realms/REALM issuer URL.'); }
        foreach ($s['provider_type'] === 'keycloak' ? ['client_id', 'import_client_id'] : ['client_id'] as $field) { if ($s[$field] === '' || strlen($s[$field]) > 255) { throw new InvalidArgumentException('Both client identifiers are required (maximum 255 bytes).'); } }
        if ($s['provider_type'] === 'keycloak' && $s['client_id'] === $s['import_client_id']) { throw new InvalidArgumentException('Use a separate client for read-only role import.'); }
        if (!in_array($s['provider_type'], ['oidc', 'keycloak'], true) || !in_array($s['token_auth_method'], ['client_secret_basic', 'client_secret_post'], true)) { throw new InvalidArgumentException('Invalid OIDC adapter or client authentication method.'); }
        if ($s['roles_claim'] === '' || strlen($s['roles_claim']) > 255 || preg_match('/[\x00-\x20]/', $s['roles_claim'])) { throw new InvalidArgumentException('Specify a signed ID-token role claim path.'); }
        $s['manual_roles'] = [];
        if ($s['provider_type'] === 'oidc') {
            foreach (preg_split('/[\r\n]+/', (string)($input['manual_roles'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
                $parts = explode('|', trim($line), 2);
                if (count($parts) !== 2 || trim($parts[0]) === '' || trim($parts[1]) === '' || strlen(trim($parts[0])) > 255 || strlen(trim($parts[1])) > 255) { throw new InvalidArgumentException('Each role catalogue line must be stable-id|exact-role-name (maximum 255 bytes each).'); }
                $s['manual_roles'][] = ['id' => trim($parts[0]), 'name' => trim($parts[1]), 'description' => 'Administrator-defined OIDC role'];
            }
            if (count($s['manual_roles']) > 5000) { throw new InvalidArgumentException('Too many catalogue roles.'); }
            $ids = array_column($s['manual_roles'], 'id'); $names = array_column($s['manual_roles'], 'name');
            if (count(array_unique($ids)) !== count($ids) || count(array_unique($names)) !== count($names)) { throw new InvalidArgumentException('Role catalogue IDs and names must be unique.'); }
        }
        $s['approved_origins'] = [];
        foreach (preg_split('/[\r\n,]+/', (string)($input['approved_origins'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $origin) { $s['approved_origins'][] = IdentityHttpService::origin(trim($origin)); }
        $s['approved_origins'] = array_values(array_unique($s['approved_origins']));
        if ($s['ca_bundle'] !== '' && (!is_file($s['ca_bundle']) || !is_readable($s['ca_bundle']))) { throw new InvalidArgumentException('CA bundle must be a readable server-side PEM file.'); }
        $s['provision'] = !empty($input['provision']);
        $s['session_max'] = filter_var($input['session_max'] ?? 900, FILTER_VALIDATE_INT);
        if ($s['session_max'] === false || $s['session_max'] < 30 || $s['session_max'] > 900) { throw new InvalidArgumentException('External session maximum must be between 30 and 900 seconds.'); }
        $s['default_role'] = (int)($input['default_role'] ?? 0);
        if ($s['default_role'] !== 0 && ($s['default_role'] <= 0 || (new RoleRepository())->roleById($s['default_role']) === null)) { throw new InvalidArgumentException('Choose a positive restricted default role or deny.'); }
        foreach (['client_secret_ref' => 'client_secret', 'import_secret_ref' => 'import_secret'] as $reference => $field) {
            if (!empty($input['clear_' . $field])) { $s[$reference] = ''; }
            elseif (($input[$field] ?? '') !== '') { $s[$reference] = $this->secrets->put((string)$input[$field]); }
        }
        self::callbackUri();
        InterfaceDB::writeTransaction(function () use ($actor, $s, $previous): void {
            $current = $this->store->provider(true);
            if (self::fingerprint(array_replace(self::defaults(), $current['settings'])) !== self::fingerprint($previous)) { throw new RuntimeException('Configuration changed; reload before saving.'); }
            if ($s['issuer'] !== $previous['issuer'] || $s['client_id'] !== $previous['client_id'] || $s['provider_type'] !== $previous['provider_type']) {
                InterfaceDB::execute('UPDATE imported_roles SET enabled = 0, priority = NULL, available = 0, active_name = NULL');
            }
            InterfaceDB::prepareExecute('UPDATE identity_providers SET config_json = :config, enabled = 0, tested_hash = NULL, policy_version = policy_version + 1 WHERE id = 1', ['config' => json_encode($s, JSON_THROW_ON_ERROR)]);
            $this->store->audit('configuration_updated', $actor, null, ['secret_replaced' => $s['client_secret_ref'] !== $previous['client_secret_ref'], 'import_secret_replaced' => $s['import_secret_ref'] !== $previous['import_secret_ref']]);
        });
        unset($_SESSION['identity_import_preview']);
    }

    public function testConnection(int $actor): void
    {
        $this->requireAdmin($actor); $this->store->limit('import:' . $actor, 10, 300);
        $s = $this->settings(); $fingerprint = self::fingerprint($s);
        $d = $this->http->discovery($s); $keys = $this->http->request($s, $d['jwks_uri']);
        if (empty($keys['keys'])) { throw new RuntimeException('No signing keys were discovered.'); }
        $this->secrets->get($s['client_secret_ref']);
        (new IdentityRoleImportService($this->store, $this->http, $this->secrets))->snapshot($s);
        InterfaceDB::writeTransaction(function () use ($actor, $fingerprint): void {
            $p = $this->store->provider(true);
            if (self::fingerprint(array_replace(self::defaults(), $p['settings'])) !== $fingerprint) { throw new RuntimeException('Configuration changed; test again.'); }
            InterfaceDB::prepareExecute('UPDATE identity_providers SET tested_hash = :hash WHERE id = 1', ['hash' => $fingerprint]);
            $this->store->audit('connection_test_passed', $actor);
        });
    }

    public function setEnabled(int $actor, bool $enabled): void
    {
        $this->requireAdmin($actor);
        InterfaceDB::writeTransaction(function () use ($actor, $enabled): void {
            $p = $this->store->provider(true); $s = array_replace(self::defaults(), $p['settings']);
            if ($enabled && ($p['tested_hash'] !== self::fingerprint($s)
                || ((int)InterfaceDB::fetchColumn('SELECT COUNT(*) FROM imported_roles WHERE enabled = 1 AND available = 1') === 0 && $s['default_role'] === 0))) {
                throw new RuntimeException('Test the saved configuration and enable a positive role mapping before enabling sign-in.');
            }
            if ($enabled) { self::callbackUri(); }
            InterfaceDB::prepareExecute('UPDATE identity_providers SET enabled = :enabled, policy_version = policy_version + 1 WHERE id = 1', ['enabled' => $enabled ? 1 : 0]);
            $this->store->audit($enabled ? 'provider_enabled' : 'provider_disabled', $actor);
        });
    }

    public function saveMappings(int $actor, array $mappings): void
    {
        $this->requireAdmin($actor);
        InterfaceDB::writeTransaction(function () use ($actor, $mappings): void {
            $this->store->provider(true);
            $roles = $this->store->roles();
            InterfaceDB::execute('UPDATE imported_roles SET enabled = 0, priority = NULL');
            $priorities = [];
            foreach ($roles as $role) {
                $entry = $mappings[(string)$role['id']] ?? [];
                $target = (int)($entry['target'] ?? $role['target_role_id']);
                if ($target <= 0 || (new RoleRepository())->roleById($target) === null) { throw new RuntimeException('Mappings must target an existing positive local role.'); }
                $enabled = !empty($entry['enabled']);
                $priority = $enabled ? filter_var($entry['priority'] ?? null, FILTER_VALIDATE_INT) : null;
                if ($enabled && (!(bool)$role['available'] || $priority === false || $priority === null || isset($priorities[$priority]))) { throw new RuntimeException('Enabled mappings require available roles and unique integer priorities.'); }
                if ($enabled) { $priorities[$priority] = true; }
                InterfaceDB::prepareExecute('UPDATE imported_roles SET target_role_id = :target, enabled = :enabled, priority = :priority WHERE id = :id', ['target' => $target, 'enabled' => (int)$enabled, 'priority' => $priority, 'id' => $role['id']]);
            }
            $this->store->bumpPolicy(); $this->store->audit('mappings_updated', $actor);
        });
    }

    public function resolveRole(array $claims, array $settings): array
    {
        $names = $claims;
        // {client_id} is one opaque segment, even when a client ID contains dots.
        foreach (explode('.', $settings['roles_claim']) as $segment) {
            if ($segment === '{client_id}') { $segment = $settings['client_id']; }
            if (is_object($names)) { $names = (array)$names; }
            $names = is_array($names) ? ($names[$segment] ?? null) : null;
        }
        if (!is_array($names) || !array_is_list($names) || $names === [] || count($names) > 1024) { throw new RuntimeException('A nonempty application role claim is required.'); }
        foreach ($names as $name) { if (!is_string($name) || $name === '' || strlen($name) > 255) { throw new RuntimeException('Malformed application role claim.'); } }
        $matches = array_filter($this->store->roles(), static fn($r) => $r['scope_hash'] === IdentityRoleImportService::scope($settings) && (int)$r['enabled'] === 1 && (int)$r['available'] === 1 && in_array($r['source_name'], $names, true));
        usort($matches, static fn($a, $b) => (int)$a['priority'] <=> (int)$b['priority']);
        $id = (int)($matches[0]['target_role_id'] ?? $settings['default_role']);
        if ($id <= 0 || (new RoleRepository())->roleById($id) === null) { throw new RuntimeException('No eligible local role mapping.'); }
        return ['role_id' => $id, 'mapping_id' => $matches[0]['id'] ?? null];
    }
}
