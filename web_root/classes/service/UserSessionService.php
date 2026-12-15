<?php
/**
 * eelKit Framework
 * Copyright (c) 2026 James Elstone
 * Licensed under the BSD 3-Clause License
 * See LICENSE file for details.
 */
declare(strict_types=1);

final class UserSessionService
{
    public function finalizeAuthentication(
        SessionAuthenticationService $browser, int $userId, string $deviceId,
        string $email, ?array $mfa = null, ?array $external = null, ?Closure $audit = null
    ): array {
        $session = null;
        try {
            $transaction = $external === null ? InterfaceDB::transaction(...) : InterfaceDB::writeTransaction(...);
            $session = $transaction(function () use ($userId, $deviceId, $email, $external, $audit): array {
                if ($external !== null) {
                    $provider = (new IdentityProviderStore())->provider(true);
                    if (!(bool)$provider['enabled'] || (int)$provider['policy_version'] !== $external['policy_version'] || $external['deadline'] <= time()) { throw new RuntimeException('External authentication expired or policy changed.'); }
                }
                $user = InterfaceDB::fetchOne('SELECT * FROM users WHERE id = :id', ['id' => $userId]);
                if (!is_array($user) || (int)$user['is_active'] !== 1 || ($user['account_status'] ?? 'active') !== 'active'
                    || (($user['authentication_mode'] ?? 'local') === 'external') !== ($external !== null)) { throw new RuntimeException('Account is not eligible for this authentication method.'); }
                $result = $this->startAuthenticatedSession($userId, $deviceId, $email);
                if (IdentityProviderStore::available()) {
                    InterfaceDB::prepareExecute('DELETE FROM external_sessions WHERE user_id = :id', ['id' => $userId]);
                    if ($external !== null) {
                        InterfaceDB::prepareExecute('INSERT INTO external_sessions (user_id, identity_id, session_hash, validated_at, deadline, policy_version, assurance_json, logout_token) VALUES (:user, :identity, :hash, :at, :deadline, :version, :assurance, :logout)', [
                            'user' => $userId, 'identity' => $external['identity_id'], 'hash' => $result['session_token_hash'], 'at' => time(),
                            'deadline' => $external['deadline'], 'version' => $external['policy_version'],
                            'assurance' => json_encode($external['assurance'] ?? [], JSON_THROW_ON_ERROR), 'logout' => $external['logout_token'] ?? null,
                        ]);
                        (new IdentityProviderStore())->audit('external_login_succeeded', null, $userId, ['mapping_id' => $external['mapping_id'] ?? null, 'role_id' => (int)$user['role_id']]);
                    }
                }
                if ($audit !== null) { $audit($result); }
                return $result;
            });
            $browser->completeAuthentication($userId, $deviceId, $session['session_token_hash'], $email, $mfa);
            return $session;
        } catch (Throwable $e) {
            $browser->logout();
            if (is_array($session)) { $this->clearAuthenticatedSession($userId, $session['session_token_hash'], 'forced_logout', 'Authentication finalization failed.'); }
            throw $e;
        }
    }

    public function __construct(
        private readonly UserHistoryStore $userHistoryStore = new UserHistoryStore(),
    ) {
    }

    public function buildRequestMetadata(?string $deviceId = null): array
    {
        $resolvedDeviceId = trim((string)$deviceId);
        if ($resolvedDeviceId === '') {
            $resolvedDeviceId = trim((string)AntiFraudService::instance()->requestValue('Client-Device-ID'));
        }

        $userAgent = trim((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if (mb_strlen($userAgent) > 1000) {
            $userAgent = mb_substr($userAgent, 0, 1000);
        }

        return [
            'device_id' => $resolvedDeviceId,
            'ip_address' => $this->currentIpAddress(),
            'user_agent' => $userAgent,
            'browser_label' => $this->browserLabelFromUserAgent($userAgent),
        ];
    }

    public function startAuthenticatedSession(int $userId, string $deviceId, ?string $attemptedEmailAddress = null): array
    {
        if ($userId <= 0) {
            throw new RuntimeException('A valid user id is required to start an authenticated session.');
        }

        $metadata = $this->buildRequestMetadata($deviceId);
        $existingSession = $this->loadCurrentSessionRow($userId);
        $sessionTokenHash = hash('sha256', bin2hex(random_bytes(32)));

        InterfaceDB::prepareExecute(
            'UPDATE users
             SET current_session_token_hash = :current_session_token_hash,
                 current_session_started_at = CURRENT_TIMESTAMP,
                 current_session_last_seen_at = CURRENT_TIMESTAMP,
                 current_session_device_id = :current_session_device_id,
                 current_session_ip_address = :current_session_ip_address,
                 current_session_user_agent = :current_session_user_agent,
                 current_session_browser_label = :current_session_browser_label,
                 last_login_at = CURRENT_TIMESTAMP,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id',
            [
                'id' => $userId,
                'current_session_token_hash' => $sessionTokenHash,
                'current_session_device_id' => $metadata['device_id'] !== '' ? $metadata['device_id'] : null,
                'current_session_ip_address' => $metadata['ip_address'] !== '' ? $metadata['ip_address'] : null,
                'current_session_user_agent' => $metadata['user_agent'] !== '' ? $metadata['user_agent'] : null,
                'current_session_browser_label' => $metadata['browser_label'] !== '' ? $metadata['browser_label'] : null,
            ]
        );

        if (is_array($existingSession) && trim((string)($existingSession['current_session_token_hash'] ?? '')) !== '') {
            $this->userHistoryStore->recordLogonEvent(
                $userId,
                $attemptedEmailAddress,
                'session_replaced',
                true,
                'A newer sign-in replaced this session.',
                (string)$existingSession['current_session_token_hash'],
                $this->metadataFromUserRow($existingSession)
            );
        }

        return [
            'session_token_hash' => $sessionTokenHash,
            'metadata' => $metadata,
            'replaced_session' => $this->replacementSessionDetails($existingSession),
        ];
    }

    public function validateAuthenticatedSession(int $userId, string $sessionTokenHash, string $deviceId): array
    {
        if (IdentityProviderStore::available()) { InterfaceDB::prepareExecute('DELETE FROM external_sessions WHERE deadline <= :now', ['now' => time()]); }
        if ($userId <= 0 || trim($sessionTokenHash) === '') {
            return [
                'valid' => false,
                'logout_notice' => $this->buildLogoutNotice(null),
            ];
        }

        $row = $this->loadCurrentSessionRow($userId);

        if (
            !is_array($row)
            || (int)($row['is_active'] ?? 0) !== 1
            || (string)($row['account_status'] ?? 'active') !== 'active'
        ) {
            return [
                'valid' => false,
                'logout_notice' => $this->buildLogoutNotice(null),
            ];
        }

        $currentHash = trim((string)($row['current_session_token_hash'] ?? ''));
        $currentDeviceId = trim((string)($row['current_session_device_id'] ?? ''));

        if (($row['authentication_mode'] ?? 'local') === 'external') {
            $external = InterfaceDB::fetchOne('SELECT s.*, p.enabled, p.policy_version AS current_policy, i.issuer, i.client_id, p.config_json FROM external_sessions s JOIN identity_providers p ON p.id = s.provider_id JOIN external_identities i ON i.id = s.identity_id AND i.user_id = s.user_id WHERE s.user_id = :id', ['id' => $userId]);
            $settings = is_array($external) ? json_decode($external['config_json'], true, 32, JSON_THROW_ON_ERROR) : [];
            if (!is_array($external) || !(bool)$external['enabled'] || (int)$external['deadline'] <= time()
                || (int)$external['policy_version'] !== (int)$external['current_policy']
                || !hash_equals($external['session_hash'], $sessionTokenHash)
                || $external['issuer'] !== ($settings['issuer'] ?? '') || $external['client_id'] !== ($settings['client_id'] ?? '')) {
                return ['valid' => false, 'logout_notice' => $this->buildLogoutNotice(null)];
            }
        }

        if ($currentHash === '' || !hash_equals($currentHash, $sessionTokenHash) || $currentDeviceId !== trim($deviceId)) {
            return [
                'valid' => false,
                'logout_notice' => $this->buildLogoutNotice($row),
            ];
        }

        InterfaceDB::prepareExecute(
            'UPDATE users
             SET current_session_last_seen_at = CURRENT_TIMESTAMP,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id
               AND current_session_token_hash = :current_session_token_hash',
            [
                'id' => $userId,
                'current_session_token_hash' => $sessionTokenHash,
            ]
        );

        $row['current_session_last_seen_at'] = date('Y-m-d H:i:s');
        UserAuthenticationService::primeUserByIdCache($row);

        return [
            'valid' => true,
            'logout_notice' => null,
        ];
    }

    public function clearAuthenticatedSession(
        int $userId,
        string $sessionTokenHash,
        string $eventType = 'logout',
        ?string $reason = null
    ): void {
        if ($userId <= 0 || trim($sessionTokenHash) === '') {
            return;
        }

        $row = $this->loadCurrentSessionRow($userId);
        if (!is_array($row)) {
            return;
        }

        $currentHash = trim((string)($row['current_session_token_hash'] ?? ''));
        if ($currentHash === '' || !hash_equals($currentHash, $sessionTokenHash)) {
            return;
        }

        $this->userHistoryStore->recordLogonEvent(
            $userId,
            (string)($row['email_address'] ?? ''),
            $eventType,
            true,
            $reason ?? ($eventType === 'forced_logout'
                ? 'The session was ended because a newer sign-in became active.'
                : 'The user signed out.'),
            $sessionTokenHash,
            $this->metadataFromUserRow($row)
        );

        InterfaceDB::prepareExecute(
            'UPDATE users
             SET current_session_token_hash = NULL,
                 current_session_started_at = NULL,
                 current_session_last_seen_at = NULL,
                 current_session_device_id = NULL,
                 current_session_ip_address = NULL,
                 current_session_user_agent = NULL,
                 current_session_browser_label = NULL,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id
               AND current_session_token_hash = :current_session_token_hash',
            [
                'id' => $userId,
                'current_session_token_hash' => $sessionTokenHash,
            ]
        );
        if (IdentityProviderStore::available()) { InterfaceDB::prepareExecute('DELETE FROM external_sessions WHERE user_id = :id AND session_hash = :hash', ['id' => $userId, 'hash' => $sessionTokenHash]); }
    }

    private function buildLogoutNotice(?array $currentSessionRow): array
    {
        if (is_array($currentSessionRow) && trim((string)($currentSessionRow['current_session_token_hash'] ?? '')) !== '') {
            $browser = trim((string)($currentSessionRow['current_session_browser_label'] ?? ''));
            $ipAddress = trim((string)($currentSessionRow['current_session_ip_address'] ?? ''));
            $description = 'another browser session';

            if ($browser !== '' && $ipAddress !== '') {
                $description = $browser . ' with remote IP ' . $ipAddress;
            } elseif ($browser !== '') {
                $description = $browser;
            } elseif ($ipAddress !== '') {
                $description = 'remote IP ' . $ipAddress;
            }

            return [
                'type' => 'error',
                'message' => 'You have been logged out due to a new logon session on '
                    . $description
                    . '. If this was not you, sign in again, review your account history and change your password.',
            ];
        }

        return [
            'type' => 'error',
            'message' => 'Your signed-in session is no longer active. Please sign in again.',
        ];
    }

    private function replacementSessionDetails(?array $row): ?array
    {
        if (!is_array($row) || trim((string)($row['current_session_token_hash'] ?? '')) === '') {
            return null;
        }

        return [
            'browser_label' => trim((string)($row['current_session_browser_label'] ?? '')),
            'ip_address' => trim((string)($row['current_session_ip_address'] ?? '')),
            'device_id' => trim((string)($row['current_session_device_id'] ?? '')),
        ];
    }

    private function loadCurrentSessionRow(int $userId): ?array
    {
        $row = InterfaceDB::fetchOne(
            'SELECT
                id,
                display_name,
                email_address,
                mobile_number,
                password_hash,
                ' . (InterfaceDB::columnExists('users', 'authentication_mode') ? 'authentication_mode,' : "'local' AS authentication_mode,") . '
                is_active,
                role_id,
                current_session_token_hash,
                current_session_started_at,
                current_session_last_seen_at,
                current_session_device_id,
                current_session_ip_address,
                current_session_user_agent,
                current_session_browser_label,
                last_login_at,
                password_changed_at,
                account_completed_at,
                must_change_password,
                otp_required,
                account_status,
                created_at,
                updated_at
             FROM users
             WHERE id = :id
             LIMIT 1',
            ['id' => $userId]
        );

        return is_array($row) ? $row : null;
    }

    private function metadataFromUserRow(array $row): array
    {
        return [
            'device_id' => trim((string)($row['current_session_device_id'] ?? '')),
            'ip_address' => trim((string)($row['current_session_ip_address'] ?? '')),
            'user_agent' => trim((string)($row['current_session_user_agent'] ?? '')),
            'browser_label' => trim((string)($row['current_session_browser_label'] ?? '')),
        ];
    }

    private function currentIpAddress(): string
    {
        return (new ReverseProxyService())->clientIpAddress(RequestFramework::fromGlobals());
    }

    private function browserLabelFromUserAgent(string $userAgent): string
    {
        $userAgent = trim($userAgent);

        if ($userAgent === '') {
            return '';
        }

        foreach ([
            'Edg/' => 'Microsoft Edge',
            'OPR/' => 'Opera',
            'Firefox/' => 'Firefox',
            'Chrome/' => 'Chrome',
            'Version/' => str_contains($userAgent, 'Safari/') ? 'Safari' : null,
        ] as $needle => $label) {
            if ($label !== null && str_contains($userAgent, $needle)) {
                return $label;
            }
        }

        if (preg_match('/^([A-Za-z0-9\-_]+)/', $userAgent, $matches) === 1) {
            return mb_substr($matches[1], 0, 255);
        }

        return mb_substr($userAgent, 0, 255);
    }
}
