<?php
/** eelKit Framework; Copyright (c) 2026 James Elstone; BSD-3-Clause. */
declare(strict_types=1);

final class IdentityRoleImportService
{
    public function __construct(
        private readonly IdentityProviderStore $store = new IdentityProviderStore(),
        private readonly IdentityHttpService $http = new IdentityHttpService(),
        private readonly IdentitySecretStore $secrets = new IdentitySecretStore(),
    ) {}

    public static function scope(array $s): string { return hash('sha256', $s['issuer'] . "\0" . $s['client_id'] . "\0" . ($s['provider_type'] ?? 'oidc')); }

    public function snapshot(array $s): array
    {
        if (($s['provider_type'] ?? 'oidc') !== 'keycloak') { return $s['manual_roles'] ?? []; }
        $d = $this->http->discovery($s);
        $token = $this->http->request($s, $d['token_endpoint'], ['grant_type' => 'client_credentials', 'client_id' => $s['import_client_id'], 'client_secret' => $this->secrets->get($s['import_secret_ref']), 'scope' => 'kc-admin-api']);
        if (!is_string($token['access_token'] ?? null)) { throw new RuntimeException('Import service token was not returned.'); }
        $position = strrpos($s['issuer'], '/realms/');
        if ($position === false) { throw new RuntimeException('Invalid Keycloak realm issuer.'); }
        $realm = substr($s['issuer'], $position + 8);
        $base = substr($s['issuer'], 0, $position) . '/admin/realms/' . rawurlencode(rawurldecode($realm));
        $clients = $this->http->request($s, $base . '/clients?' . http_build_query(['clientId' => $s['client_id'], 'max' => 2]), null, $token['access_token']);
        if (!array_is_list($clients) || count($clients) !== 1 || ($clients[0]['clientId'] ?? '') !== $s['client_id'] || !is_string($clients[0]['id'] ?? null)) { throw new RuntimeException('The import account could not resolve exactly one application client.'); }
        $uuid = $clients[0]['id']; $roles = []; $names = []; $complete = false;
        for ($first = 0; $first <= 5000; $first += 100) {
            $page = $this->http->request($s, $base . '/clients/' . rawurlencode($uuid) . '/roles?first=' . $first . '&max=100&briefRepresentation=false', null, $token['access_token']);
            if (!array_is_list($page) || count($page) > 100) { throw new RuntimeException('Malformed role import page.'); }
            foreach ($page as $role) {
                if (!is_array($role) || !is_string($role['id'] ?? null) || $role['id'] === '' || strlen($role['id']) > 255
                    || !is_string($role['name'] ?? null) || $role['name'] === '' || strlen($role['name']) > 255
                    || isset($roles[$role['id']]) || isset($names[$role['name']])
                    || (($role['containerId'] ?? $uuid) !== $uuid) || (($role['clientRole'] ?? true) !== true)
                    || (isset($role['description']) && !is_string($role['description']))) { throw new RuntimeException('Duplicate, malformed or out-of-scope role in import.'); }
                $roles[$role['id']] = ['id' => $role['id'], 'name' => $role['name'], 'description' => mb_substr($role['description'] ?? '', 0, 4000)];
                $names[$role['name']] = true;
            }
            if (count($roles) > 5000) { throw new RuntimeException('Role import exceeds the 5000-role limit.'); }
            if (count($page) < 100) { $complete = true; break; }
        }
        if (!$complete) { throw new RuntimeException('Role import did not complete.'); }
        return array_values($roles);
    }

    public function sync(int $actor): int
    {
        $service = new IdentityProviderService($this->store, $this->http, $this->secrets);
        $service->requireCardAccess($actor);
        $this->store->limit('import:' . $actor, 10, 300);
        $provider = $this->store->provider();
        $settings = array_replace(IdentityProviderService::defaults(), $provider['settings']);
        $fingerprint = IdentityProviderService::fingerprint($settings);
        $version = (int)$provider['policy_version'];
        // Fetch and validate every page before changing the catalogue or local grants.
        $roles = $this->snapshot($settings);
        InterfaceDB::writeTransaction(function () use ($roles, $actor, $fingerprint, $version, $service): void {
            $service->requireCardAccess($actor);
            $p = $this->store->provider(true); $s = array_replace(IdentityProviderService::defaults(), $p['settings']);
            if ($fingerprint !== IdentityProviderService::fingerprint($s) || $version !== (int)$p['policy_version']) {
                throw new RuntimeException('Provider policy changed during sync; try again.');
            }
            $scope = self::scope($s); $existing = [];
            foreach ($this->store->roles() as $role) { if ($role['scope_hash'] === $scope) { $existing[$role['source_id']] = $role; } }
            InterfaceDB::execute('UPDATE imported_roles SET active_name = NULL');
            $seen = []; $changed = false; $now = gmdate(DATE_ATOM);
            foreach ($roles as $role) {
                $seen[$role['id']] = true; $old = $existing[$role['id']] ?? null;
                if ($old === null) {
                    $name = 'OIDC ' . substr(hash('sha256', $scope . $role['id']), 0, 16) . ' · ' . mb_substr($role['name'], 0, 180);
                    $local = (new RoleRepository())->createRole($name);
                    if ($local <= 0) { throw new RuntimeException('Cannot create an imported local role.'); }
                    InterfaceDB::prepareExecute('INSERT INTO imported_roles (scope_hash, source_id, source_name, active_name, description, local_role_id, target_role_id, first_seen_at, last_seen_at) VALUES (:scope, :source, :name, :active, :description, :local, :target, :first, :last)', [
                        'scope' => $scope, 'source' => $role['id'], 'name' => $role['name'], 'active' => $role['name'], 'description' => $role['description'], 'local' => $local, 'target' => $local, 'first' => $now, 'last' => $now,
                    ]); $changed = true;
                } else {
                    $changed = $changed || $old['source_name'] !== $role['name'] || (int)$old['available'] !== 1;
                    InterfaceDB::prepareExecute('UPDATE imported_roles SET source_name = :name, active_name = :active, description = :description, available = 1, last_seen_at = :at WHERE id = :id', ['name' => $role['name'], 'active' => $role['name'], 'description' => $role['description'], 'at' => $now, 'id' => $old['id']]);
                    // Reappearance stays disabled because the missing pass already disabled it.
                }
            }
            foreach ($existing as $source => $old) {
                if (!isset($seen[$source])) {
                    $changed = $changed || (int)$old['available'] === 1;
                    InterfaceDB::prepareExecute('UPDATE imported_roles SET available = 0, enabled = 0, priority = NULL WHERE id = :id', ['id' => $old['id']]);
                }
            }
            InterfaceDB::prepareExecute('UPDATE identity_providers SET last_import_at = :at WHERE id = 1', ['at' => $now]);
            if ($changed) { $this->store->bumpPolicy(); }
            $this->store->audit('roles_synced', $actor, null, ['count' => count($roles), 'authorization_changed' => $changed]);
        });
        return count($roles);
    }
}
