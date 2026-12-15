<?php
/** eelKit Framework; Copyright (c) 2026 James Elstone; BSD-3-Clause. */
declare(strict_types=1);

final class ExternalIdentityService
{
    public function __construct(private readonly IdentityProviderStore $store = new IdentityProviderStore()) {}

    public function descriptions(int $actor): array
    {
        if (!IdentityProviderStore::available()) { return []; }
        $session = new SessionAuthenticationService();
        $device = (string)AntiFraudService::instance()->requestValue('Client-Device-ID');
        if ($session->authenticatedUserId($device) !== $actor || !(new UserManagementService())->canManageUsers($actor)) { return []; }
        $users = [];
        foreach (InterfaceDB::fetchAll('SELECT user_id, issuer, client_id, subject FROM external_identities') as $row) { $users[(int)$row['user_id']] = $row; }
        foreach (InterfaceDB::fetchAll("SELECT a.user_id, a.details_json FROM identity_audit a JOIN (SELECT user_id, MAX(id) AS id FROM identity_audit WHERE user_id IS NOT NULL AND event_type IN ('external_user_provisioned','external_login_succeeded','effective_role_changed') GROUP BY user_id) latest ON latest.id = a.id") as $audit) {
            if (isset($users[(int)$audit['user_id']])) { $users[(int)$audit['user_id']]['decision'] = json_decode($audit['details_json'], true, 32, JSON_THROW_ON_ERROR); }
        }
        return $users;
    }

    /** Called only after the server-side token validator has authenticated these claims. */
    public function provision(array $claims, int $expectedVersion): array
    {
        return InterfaceDB::writeTransaction(function () use ($claims, $expectedVersion): array {
            $provider = $this->store->provider(true);
            $s = array_replace(IdentityProviderService::defaults(), $provider['settings']);
            if (!(bool)$provider['enabled'] || (int)$provider['policy_version'] !== $expectedVersion || ($claims['iss'] ?? '') !== $s['issuer']) { throw new RuntimeException('Provider configuration changed during sign-in.'); }
            if (!is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 255
                || ($claims['email_verified'] ?? false) !== true || !is_string($claims['email'] ?? null)
                || strlen($claims['email']) > 254 || !filter_var($claims['email'], FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('A verified eligible identity is required.'); }
            $role = (new IdentityProviderService($this->store))->resolveRole($claims, $s);
            $link = InterfaceDB::fetchOne('SELECT * FROM external_identities WHERE issuer = :issuer AND subject = :subject', ['issuer' => $s['issuer'], 'subject' => $claims['sub']]);
            $email = strtolower(trim($claims['email']));
            $name = mb_substr(trim((string)($claims['name'] ?? $claims['preferred_username'] ?? $email)), 0, 255);
            if ($name === '') { $name = $email; }
            if (is_array($link)) {
                if ($link['client_id'] !== $s['client_id']) { throw new RuntimeException('Identity belongs to a previous provider client configuration.'); }
                $user = InterfaceDB::fetchOne('SELECT * FROM users WHERE id = :id', ['id' => $link['user_id']]);
                if (!is_array($user) || (int)$user['is_active'] !== 1 || $user['account_status'] !== 'active' || $user['authentication_mode'] !== 'external') { throw new RuntimeException('The local external account is not active.'); }
                $collision = InterfaceDB::fetchOne('SELECT id FROM users WHERE email_address = :email AND id <> :id', ['email' => $email, 'id' => $user['id']]);
                if (is_array($collision)) { throw new RuntimeException('External account profile conflicts with an existing account.'); }
                InterfaceDB::prepareExecute('UPDATE users SET display_name = :name, email_address = :email, role_id = :role WHERE id = :id', ['name' => $name, 'email' => $email, 'role' => $role['role_id'], 'id' => $user['id']]);
                if ((int)$user['role_id'] !== $role['role_id']) { $this->store->audit('effective_role_changed', null, (int)$user['id'], ['old_role_id' => (int)$user['role_id'], 'new_role_id' => $role['role_id'], 'mapping_id' => $role['mapping_id']]); }
                $id = (int)$user['id']; $identity = (int)$link['id'];
            } else {
                if (!$s['provision']) { throw new ExternalAccountCreationDisabledException('External account provisioning is disabled.'); }
                if (is_array(InterfaceDB::fetchOne('SELECT id FROM users WHERE email_address = :email', ['email' => $email]))) { throw new RuntimeException('Email belongs to an existing account; automatic linking is forbidden.'); }
                InterfaceDB::prepareExecute("INSERT INTO users (display_name, email_address, password_hash, role_id, authentication_mode, otp_required, must_change_password, is_active, account_status, account_completed_at) VALUES (:name, :email, NULL, :role, 'external', 0, 0, 1, 'active', CURRENT_TIMESTAMP)", ['name' => $name, 'email' => $email, 'role' => $role['role_id']]);
                $id = InterfaceDB::lastInsertId();
                InterfaceDB::prepareExecute('INSERT INTO external_identities (issuer, subject, client_id, user_id, first_authenticated_at, last_authenticated_at) VALUES (:issuer, :subject, :client, :user, :first, :last)', ['issuer' => $s['issuer'], 'subject' => $claims['sub'], 'client' => $s['client_id'], 'user' => $id, 'first' => gmdate(DATE_ATOM), 'last' => gmdate(DATE_ATOM)]);
                $identity = InterfaceDB::lastInsertId();
                $this->store->audit('external_user_provisioned', null, $id, ['role_id' => $role['role_id'], 'mapping_id' => $role['mapping_id']]);
            }
            InterfaceDB::prepareExecute('UPDATE external_identities SET last_authenticated_at = :at WHERE id = :id', ['at' => gmdate(DATE_ATOM), 'id' => $identity]);
            UserAuthenticationService::forgetUserByIdCache($id);
            return ['user_id' => $id, 'identity_id' => $identity, 'email' => $email, 'role_id' => $role['role_id'], 'mapping_id' => $role['mapping_id']];
        });
    }
}
