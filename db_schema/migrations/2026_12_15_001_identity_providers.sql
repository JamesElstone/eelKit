-- eelKit external identity support; existing users remain local.
ALTER TABLE users ADD COLUMN authentication_mode VARCHAR(20) NOT NULL DEFAULT 'local' CHECK (authentication_mode IN ('local','external') AND (authentication_mode = 'local' OR (password_hash IS NULL AND role_id > 0 AND must_change_password = 0)));
CREATE TABLE identity_providers (
 id INTEGER PRIMARY KEY CHECK (id = 1), config_json TEXT NOT NULL,
 policy_version INTEGER NOT NULL DEFAULT 1,
 enabled INTEGER NOT NULL DEFAULT 0 CHECK (enabled IN (0,1)),
 tested_hash VARCHAR(64) DEFAULT NULL, last_import_at VARCHAR(30) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO identity_providers (id, config_json) VALUES (1, '{}');
CREATE TABLE external_identities (
 id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
 provider_id INTEGER NOT NULL DEFAULT 1, FOREIGN KEY (provider_id) REFERENCES identity_providers(id),
 issuer VARBINARY(1024) NOT NULL,
 subject VARBINARY(255) NOT NULL,
 client_id VARBINARY(255) NOT NULL,
 user_id INTEGER NOT NULL UNIQUE, FOREIGN KEY (user_id) REFERENCES users(id),
 first_authenticated_at VARCHAR(30) NOT NULL,
 last_authenticated_at VARCHAR(30) NOT NULL,
 UNIQUE (issuer, subject)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE imported_roles (
 scope_hash VARCHAR(64) NOT NULL,
 id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
 provider_id INTEGER NOT NULL DEFAULT 1, FOREIGN KEY (provider_id) REFERENCES identity_providers(id),
 source_id VARBINARY(255) NOT NULL,
 source_name VARBINARY(255) NOT NULL,
 active_name VARBINARY(255) DEFAULT NULL,
 description TEXT NOT NULL,
 local_role_id INTEGER NOT NULL, FOREIGN KEY (local_role_id) REFERENCES roles(id),
 target_role_id INTEGER NOT NULL, FOREIGN KEY (target_role_id) REFERENCES roles(id),
 priority INTEGER DEFAULT NULL UNIQUE,
 available INTEGER NOT NULL DEFAULT 1 CHECK (available IN (0,1)),
 enabled INTEGER NOT NULL DEFAULT 0 CHECK (enabled IN (0,1)),
 first_seen_at VARCHAR(30) NOT NULL, last_seen_at VARCHAR(30) NOT NULL,
 CHECK (local_role_id > 0 AND target_role_id > 0),
 CHECK ((enabled = 0 AND priority IS NULL) OR (enabled = 1 AND priority IS NOT NULL AND available = 1)),
 UNIQUE (provider_id, scope_hash, source_id), UNIQUE (provider_id, active_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE external_sessions (
 user_id INTEGER PRIMARY KEY, FOREIGN KEY (user_id) REFERENCES users(id),
 identity_id INTEGER NOT NULL, FOREIGN KEY (identity_id) REFERENCES external_identities(id),
 provider_id INTEGER NOT NULL DEFAULT 1, FOREIGN KEY (provider_id) REFERENCES identity_providers(id),
 session_hash VARCHAR(64) NOT NULL, validated_at INTEGER NOT NULL,
 deadline INTEGER NOT NULL, policy_version INTEGER NOT NULL,
 assurance_json TEXT NOT NULL, logout_token TEXT DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE identity_audit (
 id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
 provider_id INTEGER DEFAULT NULL, FOREIGN KEY (provider_id) REFERENCES identity_providers(id),
 actor_user_id INTEGER DEFAULT NULL, FOREIGN KEY (actor_user_id) REFERENCES users(id),
 user_id INTEGER DEFAULT NULL, FOREIGN KEY (user_id) REFERENCES users(id),
 event_type VARCHAR(80) NOT NULL, details_json TEXT NOT NULL,
 correlation_id VARCHAR(32) NOT NULL, occurred_at VARCHAR(30) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE identity_rate_limits (
 scope_hash VARCHAR(64) PRIMARY KEY, window_started INTEGER NOT NULL,
 attempts INTEGER NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
