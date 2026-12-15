<?php
/** eelKit Framework; Copyright (c) 2026 James Elstone; BSD-3-Clause. */
declare(strict_types=1);

final class IdentityProviderStore
{
    public static function available(): bool
    {
        return InterfaceDB::tableExists('identity_providers')
            && InterfaceDB::columnExists('users', 'authentication_mode')
            && InterfaceDB::tableExists('external_sessions');
    }

    public function provider(bool $lock = false): array
    {
        $row = InterfaceDB::fetchOne('SELECT * FROM identity_providers WHERE id = 1'
            . ($lock && InterfaceDB::driverName() !== 'sqlite' ? ' FOR UPDATE' : ''));
        if (!is_array($row)) { throw new RuntimeException('Identity provider schema is not ready.'); }
        $row['settings'] = json_decode($row['config_json'], true, 32, JSON_THROW_ON_ERROR);
        return $row;
    }

    public function audit(string $event, ?int $actor = null, ?int $user = null, array $details = [], ?string $correlation = null): void
    {
        InterfaceDB::prepareExecute('INSERT INTO identity_audit (provider_id, actor_user_id, user_id, event_type, details_json, correlation_id, occurred_at) VALUES (1, :actor, :user, :event, :details, :correlation, :at)', [
            'actor' => $actor, 'user' => $user, 'event' => $event,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'correlation' => $correlation ?? bin2hex(random_bytes(16)), 'at' => gmdate(DATE_ATOM),
        ]);
    }

    public function roles(): array
    {
        return InterfaceDB::fetchAll('SELECT i.*, r.role_name AS target_role_name FROM imported_roles i LEFT JOIN roles r ON r.id = i.target_role_id ORDER BY i.source_name, i.id');
    }

    public function bumpPolicy(): void
    {
        InterfaceDB::execute('UPDATE identity_providers SET policy_version = policy_version + 1 WHERE id = 1');
    }

    public function limit(string $scope, int $maximum, int $seconds = 60): void
    {
        InterfaceDB::writeTransaction(function () use ($scope, $maximum, $seconds): void {
            $this->provider(true);
            $hash = hash('sha256', $scope);
            $row = InterfaceDB::fetchOne('SELECT * FROM identity_rate_limits WHERE scope_hash = :hash', ['hash' => $hash]);
            $now = time();
            if (!is_array($row)) {
                InterfaceDB::prepareExecute('INSERT INTO identity_rate_limits (scope_hash, window_started, attempts) VALUES (:hash, :at, 1)', ['hash' => $hash, 'at' => $now]);
            } elseif ((int)$row['window_started'] <= $now - $seconds) {
                InterfaceDB::prepareExecute('UPDATE identity_rate_limits SET window_started = :at, attempts = 1 WHERE scope_hash = :hash', ['hash' => $hash, 'at' => $now]);
            } elseif ((int)$row['attempts'] >= $maximum) {
                throw new RuntimeException('Please wait before retrying this operation.');
            } else {
                InterfaceDB::prepareExecute('UPDATE identity_rate_limits SET attempts = attempts + 1 WHERE scope_hash = :hash', ['hash' => $hash]);
            }
            InterfaceDB::prepareExecute('DELETE FROM identity_rate_limits WHERE window_started < :cutoff', ['cutoff' => $now - 86400]);
        });
    }
}
