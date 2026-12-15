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
        if ((int)($context['auth']['role_id'] ?? 0) !== -1) { return '<p>Only a local administrator can configure identity providers.</p>'; }
        $model = $context['services']['identity'] ?? [];
        if (empty($model['ready'])) { return '<p>Identity-provider database changes are not installed. Run <code>php tools/php/setupDb.php --migrate-only</code> on this eelKit installation.</p>'; }
        $s = $model['settings'];
        $html = '<p><strong>Status: ' . ($model['enabled'] ? 'Enabled' : 'Disabled') . '</strong> · Saved connection test: ' . ($model['tested'] ? 'Passed' : 'Required') . '</p>';
        $html .= '<p>Last successful import: ' . self::e((string)($model['last_import_at'] ?? 'Never')) . '. Refresh the catalogue after every provider role change; names do not prove stable source IDs.</p>';
        if ($model['configuration_error'] !== '') { $html .= '<p class="alert error">' . self::e($model['configuration_error']) . '</p>'; }
        $html .= '<p>Register this exact redirect URI in the OIDC application client: <code>' . self::e($model['callback']) . '</code></p>';
        $html .= '<p>Register the same URI with <code>auth_action=oidc_logout_callback</code> for post-logout redirects. Enable authorization-code flow (Standard Flow in Keycloak) and require PKCE S256; leave password grants and implicit flow disabled.</p>';
        $html .= $this->open($context, 'reauth') . '<fieldset class="form-row full settings-fieldset"><legend>Confirm local administrator</legend>'
            . $this->input('admin_password', 'Current local password', '', 'password')
            . $this->input('admin_otp', 'Current OTP (if enabled)', '', 'text')
            . '<button class="button" type="submit">Confirm administrator</button></fieldset></form>';
        $html .= '<p>Confirmation covers sensitive operations for five minutes. Do not enter provider user passwords here.</p>';
        $html .= $this->open($context, 'save') . '<fieldset class="form-row full settings-fieldset"><legend>Provider configuration</legend><div class="form-grid">';
        $html .= '<label class="form-row">Role catalogue adapter<select class="selector-input" name="provider_type"><option value="oidc"' . ($s['provider_type'] === 'oidc' ? ' selected' : '') . '>Generic OIDC (manual catalogue)</option><option value="keycloak"' . ($s['provider_type'] === 'keycloak' ? ' selected' : '') . '>Keycloak Admin API</option></select></label>';
        $html .= '<label class="form-row">Token endpoint client authentication<select class="selector-input" name="token_auth_method"><option value="client_secret_basic"' . ($s['token_auth_method'] === 'client_secret_basic' ? ' selected' : '') . '>client_secret_basic</option><option value="client_secret_post"' . ($s['token_auth_method'] === 'client_secret_post' ? ' selected' : '') . '>client_secret_post</option></select></label>';
        $lines = array_map(static fn($r) => $r['id'] . '|' . $r['name'], $s['manual_roles']);
        $html .= '<div class="form-row full"><label>Generic OIDC role catalogue: one stable-id|exact-role-name per line<textarea class="input" name="manual_roles">' . self::e(implode("\n", $lines)) . '</textarea></label><p class="helper">Use stable administrator-defined IDs; changing an ID creates a new unprivileged local role. Signed claims contain role names, not these catalogue IDs. For Keycloak, leave this blank and import from the Admin API.</p></div>';
        foreach (['label' => 'Display label', 'roles_claim' => 'Signed ID-token role claim path (e.g. roles or resource_access.{client_id}.roles)', 'issuer' => 'Exact HTTPS issuer URL', 'client_id' => 'Application client ID', 'import_client_id' => 'Keycloak read-only import client ID (Keycloak adapter only)', 'ca_bundle' => 'Private CA bundle path on this server (optional)'] as $field => $label) { $html .= $this->input($field, $label, (string)$s[$field]); }
        foreach (['client_secret' => 'Application client secret', 'import_secret' => 'Import client secret'] as $field => $label) {
            $configured = (bool)$s[$field . '_configured'];
            $html .= $this->input($field, $label . ($configured ? ' (configured; blank preserves)' : ' (not configured)'), '', 'password');
            $html .= '<label class="form-row"><input type="checkbox" name="clear_' . $field . '" value="1"> Explicitly clear ' . self::e(strtolower($label)) . '</label>';
        }
        $html .= $this->input('approved_origins', 'Additional approved HTTPS endpoint origins (optional, comma-separated)', implode(', ', $s['approved_origins']));
        $html .= $this->input('session_max', 'External session maximum (30–900 seconds)', (string)$s['session_max'], 'number');
        $html .= '<label class="form-row full"><input type="checkbox" name="provision" value="1"' . ($s['provision'] ? ' checked' : '') . '> Create eligible external-only users at first sign-in</label>';
        $html .= '<div class="form-row"><label>Unmapped-user policy<select class="selector-input" name="default_role"><option value="0">Deny (recommended)</option>';
        foreach ($model['local_roles'] as $role) { $html .= '<option value="' . (int)$role['id'] . '"' . ((int)$role['id'] === (int)$s['default_role'] ? ' selected' : '') . '>Restricted default: ' . self::e($role['role_name']) . '</option>'; }
        $html .= '</select></label></div><p class="helper form-row full">A default admits any otherwise eligible user with a nonempty application-role claim and no enabled match. Missing, malformed and empty claims are always denied. Prefer an explicit baseline client role mapped to restricted permissions.</p>';
        $html .= '<button class="button primary" type="submit">Save provider configuration</button></div></fieldset></form>';
        $html .= '<p>The optional Keycloak importer requires <code>realm-management/view-clients</code> and, on Keycloak 26.8.2, <code>kc-admin-api</code> client scope. This read-only grant can view metadata for other clients in the realm. It must not receive realm-admin, user-management or write privileges.</p>';
        foreach (['test' => 'Test saved connection', 'preview' => 'Fetch role import preview'] as $operation => $label) { $html .= $this->open($context, $operation) . '<button class="button" type="submit">' . $label . '</button></form>'; }
        if (is_array($model['preview'])) {
            $html .= '<fieldset class="settings-fieldset"><legend>Import preview</legend>';
            foreach ($model['preview'] as $kind => $names) { $html .= '<p><strong>' . self::e(ucfirst($kind)) . ' (' . count($names) . '):</strong> ' . self::e(implode(', ', $names)) . '</p>'; }
            $html .= $this->open($context, 'confirm') . '<input type="hidden" name="preview_token" value="' . self::e($model['preview_token']) . '"><button class="button primary" type="submit">Confirm this import snapshot</button></form></fieldset>';
        }
        if ($model['roles'] !== []) {
            $html .= $this->open($context, 'mappings') . '<fieldset class="settings-fieldset"><legend>Imported role mappings</legend><p>Lower priority wins. Enabled priorities must be unique. Grant card permissions separately on the Roles page; importing does not grant access.</p>';
            foreach ($model['roles'] as $role) {
                $prefix = 'mapping[' . (int)$role['id'] . ']';
                $html .= '<div class="form-grid"><p class="form-row full"><strong>' . self::e($role['source_name']) . '</strong> · ' . ($role['available'] ? 'Available' : 'Missing/unavailable') . '<br>' . self::e($role['description']) . '</p>';
                $html .= '<label><input type="checkbox" name="' . $prefix . '[enabled]" value="1"' . ($role['enabled'] ? ' checked' : '') . (!$role['available'] ? ' disabled' : '') . '> Enabled</label>';
                $html .= $this->input($prefix . '[priority]', 'Priority', (string)($role['priority'] ?? ''), 'number');
                $html .= '<label>Local role<select class="selector-input" name="' . $prefix . '[target]">';
                foreach ($model['local_roles'] as $local) { $html .= '<option value="' . (int)$local['id'] . '"' . ((int)$local['id'] === (int)$role['target_role_id'] ? ' selected' : '') . '>' . self::e($local['role_name']) . '</option>'; }
                $html .= '</select></label></div>';
            }
            $html .= '<button class="button primary" type="submit">Save mappings</button></fieldset></form>';
        }
        $html .= '<p><a href="' . self::e(ApplicationUrlFramework::page('roles')) . '">Edit local role/card permissions</a></p>';
        $html .= $this->open($context, $model['enabled'] ? 'disable' : 'enable') . '<button class="button primary" type="submit">' . ($model['enabled'] ? 'Disable OIDC sign-in' : 'Enable OIDC sign-in') . '</button></form>';
        return $html;
    }

    private static function e(string $value): string { return HelperFramework::escape($value); }
    private function open(array $context, string $operation): string
    {
        $html = '<form method="post" action="' . self::e(ApplicationUrlFramework::page('settings')) . '" data-ajax="true" class="form-grid" autocomplete="off"><input type="hidden" name="card_action" value="IdentityProvider"><input type="hidden" name="identity_operation" value="' . $operation . '"><input type="hidden" name="csrf_token" value="' . self::e((string)($context['page']['csrf_token'] ?? '')) . '">';
        foreach ($context['page']['page_cards'] ?? [] as $card) { $html .= '<input type="hidden" name="cards[]" value="' . self::e($card) . '">'; }
        return $html;
    }
    private function input(string $name, string $label, string $value, string $type = 'text'): string
    {
        return '<div class="form-row"><label>' . self::e($label) . '<input class="input" type="' . $type . '" name="' . self::e($name) . '" value="' . self::e($value) . '" autocomplete="' . ($type === 'password' ? 'new-password' : 'off') . '"></label></div>';
    }
}
