<?php
/** eelKit Framework; Copyright (c) 2026 James Elstone; BSD-3-Clause. */
declare(strict_types=1);

final class _identity_providerCard extends CardBaseFramework
{
    public function key(): string { return 'identity_provider'; }
    public function title(): string { return 'OIDC Identity Provider'; }
    public function helper(array $context): string { return 'Keep a local administrator account. Your OIDC provider authenticates users; eelKit controls their local permissions.'; }
    public function invalidationFacts(): array { return ['identity.provider', 'roles', 'users']; }
    public function services(): array
    {
        return [['key' => 'identity', 'service' => IdentityProviderService::class, 'method' => 'dashboard', 'params' => [':auth.user_id']]];
    }

    public function render(array $context): string
    {
        $model = $context['services']['identity'] ?? [];
        if (empty($model['ready'])) { return '<p>Identity-provider database changes are not installed. Run <code>php tools/php/setupDb.php --migrate-only</code> on this eelKit installation.</p>'; }
        $s = $model['settings'];
        $html = '<div class="grid-stats">
            <div class="card stat-card">
                <div class="eyebrow">Status</div>
                <div class="stat-value">' . ($model['enabled'] ? 'Enabled' : 'Disabled') . '</div>
                ' . $this->open($context, $model['enabled'] ? 'disable' : 'enable', 'actions-row') . '<button class="button primary" type="submit">' . ($model['enabled'] ? 'Disable OIDC Sign-In' : 'Enable OIDC Sign-In') . '</button></form>
            </div>
            <div class="card stat-card">
                <div class="eyebrow">Saved Connection Test</div>
                <div class="stat-value">' . ($model['tested'] ? 'Passed' : 'Required') . '</div>
                ' . $this->open($context, 'test', 'actions-row') . '<button class="button primary" type="submit">Test Saved Connections</button></form>
            </div>
            <div class="card stat-card">
                <div class="eyebrow">Last Successful Import</div>
                <div class="stat-value preformatted-panel">' . self::e((string)($model['last_import_at'] ?? 'Never')) . '</div>
                ' . $this->open($context, 'sync', 'actions-row') . '<button class="button primary" type="submit">Sync Roles</button></form>
            </div>
            <div class="card stat-card">
                <div class="eyebrow">Authorization Flow</div>
                <div class="stat-value">Code + PKCE S256</div>
                <div class="stat-foot">Enable authorization-code flow (Standard Flow in Keycloak). Leave password grants and implicit flow disabled.</div>
            </div>
        </div>
        <div class="grid-stats form-grid">
            <div class="card stat-card">
                <div class="eyebrow">Sign-in redirect URI</div>
                <p><code class="preformatted-panel">' . self::e($model['callback']) . '</code></p>
                <div class="stat-foot">Register this exact redirect URI in the OIDC application client.</div>
            </div>
            <div class="card stat-card">
                <div class="eyebrow">Post-logout redirect URI</div>
                <p><code class="preformatted-panel">' . self::e(str_replace('auth_action=oidc_callback', 'auth_action=oidc_logout_callback', $model['callback'])) . '</code></p>
                <div class="stat-foot">Register this exact URI for post-logout redirects.</div>
            </div>
        </div>';
        if ($model['configuration_error'] !== '') { $html .= '<p class="alert error">' . self::e($model['configuration_error']) . '</p>'; }
        $html .= $this->open($context, 'save') . '<fieldset class="form-row full settings-fieldset identity-provider-configuration"><legend>Provider configuration</legend><div class="form-grid">';
        $html .= '<label class="form-row">Role catalogue adapter<select class="selector-input" name="provider_type" data-no-submit-on-change="true"><option value="oidc"' . ($s['provider_type'] === 'oidc' ? ' selected' : '') . '>Generic OIDC (manual catalogue)</option><option value="keycloak"' . ($s['provider_type'] === 'keycloak' ? ' selected' : '') . '>Keycloak Admin API</option></select></label>';
        $html .= '<label class="form-row">Token endpoint client authentication<select class="selector-input" name="token_auth_method"><option value="client_secret_basic"' . ($s['token_auth_method'] === 'client_secret_basic' ? ' selected' : '') . '>client_secret_basic</option><option value="client_secret_post"' . ($s['token_auth_method'] === 'client_secret_post' ? ' selected' : '') . '>client_secret_post</option></select></label>';
        $lines = array_map(static fn($r) => $r['id'] . '|' . $r['name'], $s['manual_roles']);
        $html .= '<div class="form-row full" data-visible-when-field="provider_type" data-visible-when-value="oidc"' . ($s['provider_type'] !== 'oidc' ? ' hidden' : '') . '><label>Generic OIDC role catalogue: one stable-id|exact-role-name per line<textarea class="input" name="manual_roles">' . self::e(implode("\n", $lines)) . '</textarea></label><p class="helper">Use stable administrator-defined IDs; changing an ID creates a new unprivileged local role. Signed claims contain role names, not these catalogue IDs. For Keycloak, leave this blank and import from the Admin API.</p></div>';
        $keycloakField = '<div data-visible-when-field="provider_type" data-visible-when-value="keycloak"' . ($s['provider_type'] !== 'keycloak' ? ' hidden' : '') . '>';
        foreach (['label' => 'Display label', 'roles_claim' => 'Signed ID-token role claim path (e.g. roles or resource_access.{client_id}.roles)', 'issuer' => 'Exact HTTPS issuer URL', 'client_id' => 'Application client ID', 'import_client_id' => 'Keycloak read-only import client ID (Keycloak adapter only)', 'ca_bundle' => 'Private CA bundle path on this server (optional, e.g. ca-bundle.pem)'] as $field => $label) {
            $input = $this->input($field, $label, (string)$s[$field]);
            $html .= $field === 'import_client_id' ? $keycloakField . $input . '</div>' : $input;
        }
        foreach (['client_secret' => 'Application client secret', 'import_secret' => 'Import client secret'] as $field => $label) {
            $configured = (bool)$s[$field . '_configured'];
            $input = $this->input($field, $label . ($configured ? ' (configured; blank preserves)' : ' (not configured)'), '', 'password');
            $html .= $field === 'import_secret' ? $keycloakField . $input . '</div>' : $input;
        }
        $html .= $this->input('approved_origins', 'Additional approved HTTPS endpoint origins (optional, comma-separated)', implode(', ', $s['approved_origins']));
        $html .= $this->input('session_max', 'External session maximum (30–900 seconds)', (string)$s['session_max'], 'number');
        $html .= '<div class="card stat-card form-row full"><div class="eyebrow">Configuration options</div><div class="checkbox-row">';
        foreach (['client_secret' => 'Application client secret', 'import_secret' => 'Import client secret'] as $field => $label) {
            $visibility = $field === 'import_secret' ? ' data-visible-when-field="provider_type" data-visible-when-value="keycloak"' . ($s['provider_type'] !== 'keycloak' ? ' hidden' : '') : '';
            $html .= '<label class="checkbox-item"' . $visibility . '><input type="checkbox" name="clear_' . $field . '" value="1"><span>Explicitly clear ' . self::e(strtolower($label)) . '</span></label>';
        }
        $html .= '<label class="checkbox-item"><input type="checkbox" name="provision" value="1"' . ($s['provision'] ? ' checked' : '') . '><span>Create eligible external-only users at first sign-in</span></label></div></div>';
        $html .= '<div class="card stat-card form-row full"><label class="form-row">Unmapped User Policy<select class="selector-input" name="default_role"><option value="0">Deny (recommended)</option>';
        foreach ($model['local_roles'] as $role) { $html .= '<option value="' . (int)$role['id'] . '"' . ((int)$role['id'] === (int)$s['default_role'] ? ' selected' : '') . '>Restricted default: ' . self::e(HelperFramework::roleDisplayName($role['role_name'])) . '</option>'; }
        $html .= '</select></label></div>';
        $html .= '<button class="button primary" type="submit">Save Provider Configuration</button></div></fieldset></form>';
        $html .= '<p data-visible-when-field="provider_type" data-visible-when-value="keycloak"' . ($s['provider_type'] !== 'keycloak' ? ' hidden' : '') . '>The optional Keycloak importer requires <code>realm-management/view-clients</code> and, on Keycloak 26.8.2, <code>kc-admin-api</code> client scope. This read-only grant can view metadata for other clients in the realm. It must not receive realm-admin, user-management or write privileges.</p>';
        $html .= $this->open($context, 'mappings') . '<fieldset class="form-row full settings-fieldset"><legend>Imported role mappings</legend><p>Lower priority wins. Enabled priorities must be unique. Grant card permissions separately on the Roles page; importing does not grant access.</p>';
        $html .= $this->roleMappingsTable($model)->render($context);
        if ($model['roles'] !== []) { $html .= '<button class="button primary" type="submit">Save Mappings</button>'; }
        $html .= '</fieldset></form>';
        $html .= '<p><a class="button success" href="' . self::e(ApplicationUrlFramework::page('roles')) . '">Edit local role/card permissions</a></p>';
        return $html;
    }

    public function tables(array $context): array
    {
        return [$this->roleMappingsTable($context['services']['identity'] ?? [])];
    }

    private function roleMappingsTable(array $model): TableFramework
    {
        return TableFramework::make('identity_provider_mappings', $model['roles'] ?? [])
            ->exports(false)
            ->empty('No roles have been synced yet. Click Sync Roles to load the role catalogue, then configure mappings and priorities here.')
            ->column('source_name', 'Provider role',
                html: static fn(array $role): string => self::e(HelperFramework::roleDisplayName((string)$role['source_name'], true)),
                export: static fn(array $role): string => HelperFramework::roleDisplayName((string)$role['source_name'], true))
            ->textColumn('description', 'Description')
            ->column('available', 'Status', html: static fn(array $role): string => $role['available'] ? 'Available' : 'Missing/unavailable')
            ->column('enabled', 'Enabled', html: static fn(array $role): string => '<input type="checkbox" aria-label="Enable mapping for ' . self::e(HelperFramework::roleDisplayName($role['source_name'], true)) . '" name="mapping[' . (int)$role['id'] . '][enabled]" value="1"' . ($role['enabled'] ? ' checked' : '') . (!$role['available'] ? ' disabled' : '') . '>')
            ->column('priority', 'Priority', html: static fn(array $role): string => '<input class="input" type="number" aria-label="Priority for ' . self::e(HelperFramework::roleDisplayName($role['source_name'], true)) . '" name="mapping[' . (int)$role['id'] . '][priority]" value="' . self::e((string)($role['priority'] ?? '')) . '">')
            ->column('target_role_id', 'Local role', html: static function (array $role) use ($model): string {
                $html = '<select class="selector-input" aria-label="Local role for ' . self::e(HelperFramework::roleDisplayName($role['source_name'], true)) . '" name="mapping[' . (int)$role['id'] . '][target]">';
                foreach ($model['local_roles'] ?? [] as $local) {
                    $html .= '<option value="' . (int)$local['id'] . '"' . ((int)$local['id'] === (int)$role['target_role_id'] ? ' selected' : '') . '>' . self::e(HelperFramework::roleDisplayName($local['role_name'])) . '</option>';
                }
                return $html . '</select>';
            });
    }

    private static function e(string $value): string { return HelperFramework::escape($value); }
    private function open(array $context, string $operation, string $class = 'form-grid'): string
    {
        $html = '<form method="post" action="' . self::e(ApplicationUrlFramework::page('settings')) . '" data-ajax="true" class="' . self::e($class) . '" autocomplete="off"><input type="hidden" name="card_action" value="IdentityProvider"><input type="hidden" name="identity_operation" value="' . $operation . '"><input type="hidden" name="csrf_token" value="' . self::e((string)($context['page']['csrf_token'] ?? '')) . '">';
        foreach ($context['page']['page_cards'] ?? [] as $card) { $html .= '<input type="hidden" name="cards[]" value="' . self::e($card) . '">'; }
        return $html;
    }
    private function input(string $name, string $label, string $value, string $type = 'text'): string
    {
        return '<div class="form-row"><label>' . self::e($label) . '<input class="input" type="' . $type . '" name="' . self::e($name) . '" value="' . self::e($value) . '" autocomplete="' . ($type === 'password' ? 'new-password' : 'off') . '"></label></div>';
    }
}
