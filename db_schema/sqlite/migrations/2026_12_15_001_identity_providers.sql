-- eelKit external identity support; existing users remain local.
ALTER TABLE users ADD COLUMN authentication_mode VARCHAR(20) NOT NULL DEFAULT 'local' CHECK (authentication_mode IN ('local','external') AND (authentication_mode = 'local' OR (password_hash IS NULL AND role_id > 0 AND must_change_password = 0)));
CREATE TABLE identity_providers (
 id INTEGER PRIMARY KEY CHECK (id = 1), config_json TEXT NOT NULL,
 policy_version INTEGER NOT NULL DEFAULT 1,
 enabled INTEGER NOT NULL DEFAULT 0 CHECK (enabled IN (0,1)),
 tested_hash VARCHAR(64) DEFAULT NULL, last_import_at VARCHAR(30) DEFAULT NULL
);
INSERT INTO identity_providers (id, config_json) VALUES (1, '{}');
CREATE TABLE external_identities (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 provider_id INTEGER NOT NULL DEFAULT 1 REFERENCES identity_providers(id),
 issuer TEXT COLLATE BINARY NOT NULL CHECK (length(CAST(issuer AS BLOB)) <= 1024),
 subject TEXT COLLATE BINARY NOT NULL CHECK (length(CAST(subject AS BLOB)) <= 255),
 client_id TEXT COLLATE BINARY NOT NULL CHECK (length(CAST(client_id AS BLOB)) <= 255),
 user_id INTEGER NOT NULL UNIQUE REFERENCES users(id),
 first_authenticated_at VARCHAR(30) NOT NULL,
 last_authenticated_at VARCHAR(30) NOT NULL,
 UNIQUE (issuer, subject)
);
CREATE TABLE imported_roles (
 scope_hash VARCHAR(64) NOT NULL,
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 provider_id INTEGER NOT NULL DEFAULT 1 REFERENCES identity_providers(id),
 source_id TEXT COLLATE BINARY NOT NULL CHECK (length(CAST(source_id AS BLOB)) <= 255),
 source_name TEXT COLLATE BINARY NOT NULL CHECK (length(CAST(source_name AS BLOB)) <= 255),
 active_name TEXT COLLATE BINARY DEFAULT NULL CHECK (active_name IS NULL OR length(CAST(active_name AS BLOB)) <= 255),
 description TEXT NOT NULL,
 local_role_id INTEGER NOT NULL REFERENCES roles(id),
 target_role_id INTEGER NOT NULL REFERENCES roles(id),
 priority INTEGER DEFAULT NULL UNIQUE,
 available INTEGER NOT NULL DEFAULT 1 CHECK (available IN (0,1)),
 enabled INTEGER NOT NULL DEFAULT 0 CHECK (enabled IN (0,1)),
 first_seen_at VARCHAR(30) NOT NULL, last_seen_at VARCHAR(30) NOT NULL,
 CHECK (local_role_id > 0 AND target_role_id > 0),
 CHECK ((enabled = 0 AND priority IS NULL) OR (enabled = 1 AND priority IS NOT NULL AND available = 1)),
 UNIQUE (provider_id, scope_hash, source_id), UNIQUE (provider_id, active_name)
);
CREATE TABLE external_sessions (
 user_id INTEGER PRIMARY KEY REFERENCES users(id),
 identity_id INTEGER NOT NULL REFERENCES external_identities(id),
 provider_id INTEGER NOT NULL DEFAULT 1 REFERENCES identity_providers(id),
 session_hash VARCHAR(64) NOT NULL, validated_at INTEGER NOT NULL,
 deadline INTEGER NOT NULL, policy_version INTEGER NOT NULL,
 assurance_json TEXT NOT NULL, logout_token TEXT DEFAULT NULL
);
CREATE TABLE identity_audit (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 provider_id INTEGER DEFAULT NULL REFERENCES identity_providers(id),
 actor_user_id INTEGER DEFAULT NULL REFERENCES users(id),
 user_id INTEGER DEFAULT NULL REFERENCES users(id),
 event_type VARCHAR(80) NOT NULL, details_json TEXT NOT NULL,
 correlation_id VARCHAR(32) NOT NULL, occurred_at VARCHAR(30) NOT NULL
);
CREATE TABLE identity_rate_limits (
 scope_hash VARCHAR(64) PRIMARY KEY, window_started INTEGER NOT NULL,
 attempts INTEGER NOT NULL
);
