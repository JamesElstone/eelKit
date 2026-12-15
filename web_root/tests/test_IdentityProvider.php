<?php
/** eelKit Framework; Copyright (c) 2026 James Elstone; BSD-3-Clause. */
declare(strict_types=1);
require_once __DIR__ . '/testFramework/ServiceClassTestHarness.php';
require_once PROJECT_ROOT . 'third_party/autoload.php';
$identityHarness = new GeneratedServiceClassTestHarness();
$identityFixture = static function (Closure $test): void {
    $sessionBefore = $_SESSION ?? [];
    $configBefore = file_get_contents(AppConfigurationStore::configPath());
    InterfaceDB::beginWriteTransaction();
    try {
        $marker = bin2hex(random_bytes(6));
        InterfaceDB::prepareExecute("INSERT INTO users (display_name,email_address,password_hash,is_active,role_id) VALUES ('OIDC administrator',:email,'unused-test-hash',1,-1)", ['email' => $marker . '@example.test']);
        $actor = InterfaceDB::lastInsertId();
        $role = (new RoleRepository())->createRole('OIDC test ' . $marker);
        $browser = new SessionAuthenticationService();
        $persistent = (new UserSessionService())->startAuthenticatedSession($actor, 'identity-device');
        $browser->completeAuthentication($actor, 'identity-device', $persistent['session_token_hash'], $marker . '@example.test');
        // Explicitly use RequestFramework's real server-header parsing rather than a browser-only fixture.
        $request = new RequestFramework([], [], ['REQUEST_METHOD' => 'GET'], [], ['X-AntiFraud-Client-Device-ID' => 'identity-device']);
        AntiFraudService::instance($request);
        $s = array_replace(IdentityProviderService::defaults(), ['issuer' => 'https://idp.example.test/realms/test', 'client_id' => 'application',
            'roles_claim' => 'resource_access.{client_id}.roles', 'provider_type' => 'keycloak', 'import_client_id' => 'import',
            'client_secret_ref' => (new IdentitySecretStore())->put('application-test-secret'), 'import_secret_ref' => (new IdentitySecretStore())->put('import-test-secret'), 'provision' => true]);
        InterfaceDB::prepareExecute('UPDATE identity_providers SET config_json = :config, enabled = 1, policy_version = 1 WHERE id = 1', ['config' => json_encode($s)]);
        InterfaceDB::prepareExecute('INSERT INTO imported_roles (scope_hash,source_id,source_name,active_name,description,local_role_id,target_role_id,priority,enabled,available,first_seen_at,last_seen_at) VALUES (:scope,:source,:name,:active,:description,:local,:target,1,1,1,:first,:last)', ['scope' => IdentityRoleImportService::scope($s), 'source' => 'source-reader', 'name' => 'reader', 'active' => 'reader', 'description' => '', 'local' => $role, 'target' => $role, 'first' => gmdate(DATE_ATOM), 'last' => gmdate(DATE_ATOM)]);
        AppConfigurationStore::setWebEnvironmentSettings(['base_url_override' => 'http://eelkit.localhost', 'trusted_proxy_ips' => [], 'client_ip_headers' => []]);
        $test($actor, $role, $s, $browser);
    } finally {
        if (InterfaceDB::inTransaction()) { InterfaceDB::rollBack(); }
        file_put_contents(AppConfigurationStore::configPath(), $configBefore); AppConfigurationStore::config(true);
        (new ReflectionProperty(UserAuthenticationService::class, 'userByIdCache'))->setValue(null, []);
        $_SESSION = $sessionBefore;
        AntiFraudService::instance(new RequestFramework([], [], [], [], []));
    }
};

$identityHarness->check(IdentityProviderService::class, 'resolves only exact client-scoped signed roles and denies empty or malformed memberships', function () use ($identityHarness, $identityFixture): void {
    $identityFixture(function ($actor, $role, $s) use ($identityHarness): void {
        $service = new IdentityProviderService();
        $claims = ['resource_access' => ['application' => ['roles' => ['reader']], 'other' => ['roles' => ['admin']]]];
        $identityHarness->assertSame($role, $service->resolveRole($claims, $s)['role_id']);
        foreach ([[], ['resource_access' => ['application' => ['roles' => []]]], ['resource_access' => ['application' => ['roles' => ['Reader']]]], ['resource_access' => ['application' => ['roles' => [42]]]]] as $bad) {
            $denied = false; try { $service->resolveRole($bad, $s); } catch (RuntimeException) { $denied = true; }
            $identityHarness->assertTrue($denied);
        }
        $s['default_role'] = $role;
        $identityHarness->assertSame($role, $service->resolveRole(['resource_access' => ['application' => ['roles' => ['unmapped']]]], $s)['role_id']);
    });
});

$identityHarness->check(IdentityProviderService::class, 'supports a generic OIDC role claim without Keycloak Admin API', function () use ($identityHarness, $identityFixture): void {
    $identityFixture(function ($actor, $role, $s) use ($identityHarness): void {
        $s['provider_type'] = 'oidc'; $s['roles_claim'] = 'roles';
        InterfaceDB::prepareExecute('UPDATE imported_roles SET scope_hash = :scope', ['scope' => IdentityRoleImportService::scope($s)]); $s['manual_roles'] = [['id' => 'id', 'name' => 'reader', 'description' => 'Configured role']];
        $identityHarness->assertSame($role, (new IdentityProviderService())->resolveRole(['roles' => ['reader']], $s)['role_id']);
        $http = new IdentityHttpService(static function (): never { throw new RuntimeException('Unexpected provider network request'); });
        $identityHarness->assertSame($s['manual_roles'], (new IdentityRoleImportService(http: $http))->snapshot($s));
    });
});

$identityHarness->check(ExternalIdentityService::class, 'provisions one positive-role external-only identity and rejects local credentials and suspension', function () use ($identityHarness, $identityFixture): void {
    $identityFixture(function ($actor, $role, $s, $browser) use ($identityHarness): void {
        $claims = ['iss' => $s['issuer'], 'sub' => 'OpaqueSubject', 'email' => 'external-' . bin2hex(random_bytes(5)) . '@example.test', 'email_verified' => true, 'name' => 'External user', 'resource_access' => ['application' => ['roles' => ['reader']]]];
        $service = new ExternalIdentityService();
        $first = $service->provision($claims, 1); $second = $service->provision($claims, 1);
        $identityHarness->assertSame($first['user_id'], $second['user_id']);
        $user = (new UserAuthenticationService())->userById($first['user_id']);
        $identityHarness->assertSame($role, (int)$user['role_id']);
        $identityHarness->assertSame('external', $user['authentication_mode']);
        $identityHarness->assertSame(null, InterfaceDB::fetchColumn('SELECT password_hash FROM users WHERE id = :id', ['id' => $first['user_id']]));
        $identityHarness->assertSame(false, (new UserAuthenticationService())->authenticateByEmailAddress($claims['email'], 'anything'));
        $identityHarness->assertSame(false, (new UserAuthenticationService())->setPasswordDirectly($first['user_id'], 'Valid Password 1!')['success']);
        $differentSubject = $claims; $differentSubject['sub'] = 'opaquesubject';
        $denied = false; try { $service->provision($differentSubject, 1); } catch (RuntimeException) { $denied = true; }
        $identityHarness->assertTrue($denied);
        InterfaceDB::prepareExecute('UPDATE users SET is_active = 0 WHERE id = :id', ['id' => $first['user_id']]);
        $denied = false; try { $service->provision($claims, 1); } catch (RuntimeException) { $denied = true; }
        $identityHarness->assertTrue($denied);
    });
});

$identityHarness->check(UserSessionService::class, 'external sessions enforce fixed expiry and provider policy version', function () use ($identityHarness, $identityFixture): void {
    $identityFixture(function ($actor, $role, $s, $browser) use ($identityHarness): void {
        $claims = ['iss' => $s['issuer'], 'sub' => bin2hex(random_bytes(8)), 'email' => bin2hex(random_bytes(5)) . '@example.test', 'email_verified' => true, 'roles' => [], 'resource_access' => ['application' => ['roles' => ['reader']]]];
        $identity = (new ExternalIdentityService())->provision($claims, 1);
        $sessions = new UserSessionService();
        $result = $sessions->finalizeAuthentication($browser, $identity['user_id'], 'identity-device', $claims['email'], null, ['identity_id' => $identity['identity_id'], 'policy_version' => 1, 'deadline' => time() + 60]);
        $identityHarness->assertSame(true, $sessions->validateAuthenticatedSession($identity['user_id'], $result['session_token_hash'], 'identity-device')['valid']);
        (new IdentityProviderStore())->bumpPolicy();
        $identityHarness->assertSame(false, $sessions->validateAuthenticatedSession($identity['user_id'], $result['session_token_hash'], 'identity-device')['valid']);
        InterfaceDB::execute('UPDATE identity_providers SET policy_version = 1 WHERE id = 1');
        InterfaceDB::prepareExecute('UPDATE external_sessions SET deadline = :at WHERE user_id = :id', ['at' => time() - 1, 'id' => $identity['user_id']]);
        $identityHarness->assertSame(false, $sessions->validateAuthenticatedSession($identity['user_id'], $result['session_token_hash'], 'identity-device')['valid']);
    });
});

$identityHarness->check(OidcAuthenticationService::class, 'rejects unsolicited or wrong-state callbacks before any provider request', function () use ($identityHarness, $identityFixture): void {
    $identityFixture(function ($actor, $role, $s, $browser) use ($identityHarness): void {
        $calls = 0;
        $http = new IdentityHttpService(static function () use (&$calls): array { ++$calls; return []; });
        $_SESSION['oidc_pending'] = ['state' => 'expected', 'device' => 'identity-device', 'until' => time() + 60, 'policy' => 1, 'callback' => IdentityProviderService::callbackUri()];
        $request = new RequestFramework(['auth_action' => 'oidc_callback', 'state' => 'wrong', 'code' => 'not-exchanged'], [], ['REQUEST_METHOD' => 'GET'], [], []);
        $response = (new OidcAuthenticationService(http: $http))->response($request, $browser, 'identity-device');
        $identityHarness->assertSame(400, $response->statusCode());
        $identityHarness->assertSame(0, $calls);
        $identityHarness->assertSame(false, isset($_SESSION['oidc_pending']));
        // An unsolicited GET must not become a CSRF logout of an existing local session.
        $identityHarness->assertSame($actor, $browser->authenticatedUserId('identity-device'));
    });
});

$identityHarness->check(IdentityHttpService::class, 'rejects unsafe discovery origins and mandatory PKCE downgrades', function () use ($identityHarness): void {
    $s = array_replace(IdentityProviderService::defaults(), ['issuer' => 'https://idp.example.test']);
    foreach (['http://idp.example.test/keys', 'https://user:password@idp.example.test/keys', 'https://foreign.example.test/keys'] as $url) {
        $denied = false; try { (new IdentityHttpService(static fn() => []))->request($s, $url); } catch (RuntimeException|InvalidArgumentException) { $denied = true; }
        $identityHarness->assertTrue($denied);
    }
    $denied = false;
    try { (new IdentityHttpService(static fn() => ['issuer' => $s['issuer'], 'code_challenge_methods_supported' => ['plain']]))->discovery($s); } catch (RuntimeException) { $denied = true; }
    $identityHarness->assertTrue($denied);
});

$identityHarness->check(OidcTokenValidatorService::class, 'validates real RSA signatures and rejects forged signatures and required claim failures', function () use ($identityHarness): void {
    $config = APP_CONFIG . 'identity-test-openssl.cnf'; file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\nCN=eelkit-test\n");
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'config' => $config]);
    if ($key === false) { throw new RuntimeException('Cannot generate the token-validation test key.'); }
    $details = openssl_pkey_get_details($key);
    $b64 = static fn(string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
    $jwks = ['keys' => [['kid' => 'eelkit-test-key', 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e'])]]];
    $s = array_replace(IdentityProviderService::defaults(), ['issuer' => 'https://tokens-' . bin2hex(random_bytes(4)) . '.example.test', 'client_id' => 'application']);
    $d = ['jwks_uri' => $s['issuer'] . '/keys']; $now = time();
    $claims = ['iss' => $s['issuer'], 'sub' => 'subject', 'aud' => 'application', 'azp' => 'application', 'iat' => $now, 'exp' => $now + 300, 'nonce' => 'expected'];
    $http = new IdentityHttpService(static fn() => $jwks);
    $validator = new OidcTokenValidatorService($http, static fn(): int => $now);
    $sign = static fn($c) => Firebase\JWT\JWT::encode($c, $key, 'RS256', 'eelkit-test-key');
    $identityHarness->assertSame('subject', $validator->validate($sign($claims), $s, $d, 'expected')['sub']);
    foreach (['iss' => 'https://wrong.example.test', 'aud' => 'other', 'azp' => 'other', 'nonce' => 'other', 'iat' => $now + 61, 'exp' => $now - 61, 'nbf' => $now + 61] as $field => $value) {
        $bad = $claims; $bad[$field] = $value; $denied = false;
        try { $validator->validate($sign($bad), $s, $d, 'expected'); } catch (Throwable) { $denied = true; }
        $identityHarness->assertTrue($denied);
    }
    foreach (['exp', 'nonce', 'iat'] as $field) {
        $bad = $claims; unset($bad[$field]); $denied = false;
        try { $validator->validate($sign($bad), $s, $d, 'expected'); } catch (Throwable) { $denied = true; }
        $identityHarness->assertTrue($denied);
    }
    $parts = explode('.', $sign($claims)); $parts[2] = $b64(random_bytes(256)); $denied = false;
    try { $validator->validate(implode('.', $parts), $s, $d, 'expected'); } catch (Throwable) { $denied = true; }
    $identityHarness->assertTrue($denied);
});

$identityHarness->check(IdentityProviderService::class, 'uses the card permission for delegated configuration and keeps secret fields write-only', function () use ($identityHarness, $identityFixture): void {
    $identityFixture(function ($actor, $role, $s) use ($identityHarness): void {
        InterfaceDB::prepareExecute('UPDATE users SET role_id = :role WHERE id = :actor', ['role' => $role, 'actor' => $actor]);
        (new RoleRepository())->allowCardForRole($role, 'identity_provider');
        $service = new IdentityProviderService();
        $input = $s; $input['approved_origins'] = ''; $input['client_secret'] = ''; $input['import_secret'] = '';
        $service->save($actor, $input);
        $identityHarness->assertSame($s['client_secret_ref'], $service->settings()['client_secret_ref']);
        $model = $service->dashboard($actor);
        $identityHarness->assertSame(false, isset($model['settings']['client_secret_ref']));
        $identityHarness->assertSame(true, $model['settings']['client_secret_configured']);
        $card = new _identity_providerCard();
        $html = $card->render(['auth' => ['user_id' => $actor, 'role_id' => $role], 'page' => ['csrf_token' => 'fixture', 'page_cards' => ['identity_provider']], 'services' => ['identity' => $model]]);
        $identityHarness->assertSame('OIDC Identity Provider', $card->title());
        $identityHarness->assertSame(false, str_contains($html, 'application-test-secret'));
        $identityHarness->assertTrue(str_contains($html, 'Generic OIDC (manual catalogue)'));
        $identityHarness->assertTrue(str_contains($html, 'Sync Roles'));
        $identityHarness->assertSame(false, str_contains($html, 'admin_password'));
        $identityHarness->assertSame(false, str_contains($html, 'preview_token'));
        (new RoleRepository())->denyCardForRole($role, 'identity_provider');
        $denied = false; try { $service->save($actor, $input); } catch (RuntimeException) { $denied = true; }
        $identityHarness->assertTrue($denied);
    });
});

$identityHarness->check(IdentityRoleImportService::class, 'preserves grants on rename, disables missing roles and isolates recreated source IDs', function () use ($identityHarness, $identityFixture): void {
    $identityFixture(function ($actor, $role, $s) use ($identityHarness): void {
        $roles = [['id' => 'source-reader', 'name' => 'renamed-reader', 'containerId' => 'client-uuid', 'clientRole' => true]];
        $http = new IdentityHttpService(static function ($settings, $url) use (&$roles): array {
            if (str_contains($url, '/.well-known/')) { return ['issuer' => $settings['issuer'], 'code_challenge_methods_supported' => ['S256'], 'authorization_endpoint' => $settings['issuer'] . '/auth', 'token_endpoint' => $settings['issuer'] . '/token', 'jwks_uri' => $settings['issuer'] . '/keys']; }
            if (str_ends_with($url, '/token')) { return ['access_token' => 'fixture-service-token']; }
            if (str_contains($url, '/clients?')) { return [['id' => 'client-uuid', 'clientId' => 'application']]; }
            if (str_contains($url, '/roles?')) { return $roles; }
            throw new RuntimeException('Unexpected fixture endpoint.');
        });
        (new RoleRepository())->allowCardForRole($role, 'current_users');
        $import = new IdentityRoleImportService(http: $http);
        $apply = static function () use ($import, $actor): void { $import->sync($actor); };
        $apply();
        $current = InterfaceDB::fetchOne('SELECT * FROM imported_roles WHERE source_id = :source', ['source' => 'source-reader']);
        $identityHarness->assertSame('renamed-reader', $current['source_name']);
        $identityHarness->assertSame($role, (int)$current['target_role_id']);
        $identityHarness->assertTrue(in_array('current_users', (new RoleRepository())->allowedCardKeysForRole($role), true));
        $roles = []; $apply();
        $current = InterfaceDB::fetchOne('SELECT * FROM imported_roles WHERE source_id = :source', ['source' => 'source-reader']);
        $identityHarness->assertSame(0, (int)$current['enabled']);
        $roles = [['id' => 'source-reader', 'name' => 'renamed-reader']]; $apply();
        $current = InterfaceDB::fetchOne('SELECT * FROM imported_roles WHERE source_id = :source', ['source' => 'source-reader']);
        $identityHarness->assertSame(1, (int)$current['available']); $identityHarness->assertSame(0, (int)$current['enabled']);
        $roles = [['id' => 'recreated-reader', 'name' => 'renamed-reader']]; $apply();
        $replacement = InterfaceDB::fetchOne('SELECT * FROM imported_roles WHERE source_id = :source', ['source' => 'recreated-reader']);
        $identityHarness->assertSame(0, (int)$replacement['enabled']);
        $identityHarness->assertTrue((int)$replacement['local_role_id'] !== $role);
        $identityHarness->assertSame([], (new RoleRepository())->allowedCardKeysForRole((int)$replacement['local_role_id']));
    });
});

$identityHarness->check(IdentityProviderService::class, 'mapping validation rolls back invalid administrator targets and duplicate priorities', function () use ($identityHarness, $identityFixture): void {
    $identityFixture(function ($actor, $role, $s) use ($identityHarness): void {
        $id = (int)InterfaceDB::fetchColumn('SELECT id FROM imported_roles LIMIT 1');
        $denied = false;
        try { (new IdentityProviderService())->saveMappings($actor, [$id => ['target' => -1, 'enabled' => 1, 'priority' => 1]]); } catch (RuntimeException) { $denied = true; }
        $identityHarness->assertTrue($denied);
        $identityHarness->assertSame(1, (int)InterfaceDB::fetchColumn('SELECT enabled FROM imported_roles WHERE id = :id', ['id' => $id]));
        InterfaceDB::prepareExecute('INSERT INTO imported_roles (scope_hash,source_id,source_name,active_name,description,local_role_id,target_role_id,first_seen_at,last_seen_at) VALUES (:scope,:source,:name,:active,:description,:local,:target,:first,:last)', ['scope' => IdentityRoleImportService::scope($s), 'source' => 'other-id', 'name' => 'writer', 'active' => 'writer', 'description' => '', 'local' => $role, 'target' => $role, 'first' => gmdate(DATE_ATOM), 'last' => gmdate(DATE_ATOM)]);
        $other = InterfaceDB::lastInsertId(); $denied = false;
        try { (new IdentityProviderService())->saveMappings($actor, [$id => ['target' => $role, 'enabled' => 1, 'priority' => 1], $other => ['target' => $role, 'enabled' => 1, 'priority' => 1]]); } catch (RuntimeException) { $denied = true; }
        $identityHarness->assertTrue($denied);
        $identityHarness->assertSame(1, (int)InterfaceDB::fetchColumn('SELECT enabled FROM imported_roles WHERE id = :id', ['id' => $id]));
        $identityHarness->assertSame(0, (int)InterfaceDB::fetchColumn('SELECT enabled FROM imported_roles WHERE id = :id', ['id' => $other]));
    });
});

$identityHarness->check(IdentityProviderService::class, 'allows an external account with the card permission to change provider settings', function () use ($identityHarness, $identityFixture): void {
    $identityFixture(function ($actor, $role, $s, $browser) use ($identityHarness): void {
        (new RoleRepository())->allowCardForRole($role, 'identity_provider');
        $claims = ['iss' => $s['issuer'], 'sub' => bin2hex(random_bytes(8)), 'email' => bin2hex(random_bytes(5)) . '@example.test', 'email_verified' => true, 'resource_access' => ['application' => ['roles' => ['reader']]]];
        $identity = (new ExternalIdentityService())->provision($claims, 1);
        (new UserSessionService())->finalizeAuthentication($browser, $identity['user_id'], 'identity-device', $claims['email'], null, ['identity_id' => $identity['identity_id'], 'policy_version' => 1, 'deadline' => time() + 300]);
        $service = new IdentityProviderService();
        $identityHarness->assertSame(true, $service->dashboard($identity['user_id'])['ready']);
        $service->setEnabled($identity['user_id'], false);
        $identityHarness->assertSame(0, (int)(new IdentityProviderStore())->provider()['enabled']);
    });
});

$identityHarness->check(IdentityRoleImportService::class, 'failed paginated sync leaves the catalogue, local roles and last successful import intact', function () use ($identityHarness, $identityFixture): void {
    $identityFixture(function ($actor, $role, $s) use ($identityHarness): void {
        $before = (new IdentityProviderStore())->roles();
        $localRoles = InterfaceDB::tableRowCount('roles');
        $http = new IdentityHttpService(static function ($settings, $url): array {
            if (str_contains($url, '/.well-known/')) { return ['issuer' => $settings['issuer'], 'code_challenge_methods_supported' => ['S256'], 'authorization_endpoint' => $settings['issuer'] . '/auth', 'token_endpoint' => $settings['issuer'] . '/token', 'jwks_uri' => $settings['issuer'] . '/keys']; }
            if (str_ends_with($url, '/token')) { return ['access_token' => 'fixture-service-token']; }
            if (str_contains($url, '/clients?')) { return [['id' => 'client-uuid', 'clientId' => 'application']]; }
            if (str_contains($url, '/roles?first=0&')) { return array_map(static fn($n) => ['id' => 'source-' . $n, 'name' => 'role-' . $n], range(1, 100)); }
            throw new RuntimeException('Second role page failed.');
        });
        $denied = false;
        try { (new IdentityRoleImportService(http: $http))->sync($actor); } catch (RuntimeException) { $denied = true; }
        $identityHarness->assertTrue($denied);
        $identityHarness->assertSame($before, (new IdentityProviderStore())->roles());
        $identityHarness->assertSame($localRoles, InterfaceDB::tableRowCount('roles'));
        $identityHarness->assertSame(null, (new IdentityProviderStore())->provider()['last_import_at']);
    });
});

$identityHarness->check(IdentityProviderAction::class, 'card access does not bypass the existing CSRF protection', function () use ($identityHarness, $identityFixture): void {
    $identityFixture(function ($actor, $role) use ($identityHarness): void {
        InterfaceDB::prepareExecute('UPDATE users SET role_id = :role WHERE id = :id', ['role' => $role, 'id' => $actor]);
        (new RoleRepository())->allowCardForRole($role, 'identity_provider');
        $request = new RequestFramework([], ['identity_operation' => 'disable', 'csrf_token' => 'forged'], ['REQUEST_METHOD' => 'POST'], [], []);
        $result = (new IdentityProviderAction())->handle($request, new PageServiceFramework(new AppService(APP_ROOT . 'tests/tmp')));
        $identityHarness->assertSame(false, $result->isSuccess());
        $identityHarness->assertSame(1, (int)(new IdentityProviderStore())->provider()['enabled']);
    });
});

$identityHarness->check(OidcAuthenticationService::class, 'completes a browser-bound code callback using a signed ID token and consumes it once', function () use ($identityHarness, $identityFixture): void {
    $identityFixture(function ($actor, $role, $s, $browser) use ($identityHarness): void {
        $s['issuer'] = 'https://callback-' . bin2hex(random_bytes(5)) . '.example.test';
        InterfaceDB::prepareExecute('UPDATE identity_providers SET config_json = :settings WHERE id = 1', ['settings' => json_encode($s)]);
        InterfaceDB::prepareExecute('UPDATE imported_roles SET scope_hash = :scope', ['scope' => IdentityRoleImportService::scope($s)]);
        $config = APP_CONFIG . 'identity-callback-openssl.cnf'; file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\nCN=eelkit-test\n");
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'config' => $config]);
        if ($key === false) { throw new RuntimeException('Cannot create callback test signing key.'); }
        $details = openssl_pkey_get_details($key); $b64 = static fn($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $jwks = ['keys' => [['kid' => 'callback-key', 'kty' => 'RSA', 'alg' => 'RS256', 'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e'])]]];
        $claims = ['iss' => $s['issuer'], 'sub' => 'external-subject', 'aud' => 'application', 'azp' => 'application', 'iat' => time(), 'exp' => time() + 300, 'nonce' => 'expected-nonce', 'email' => bin2hex(random_bytes(5)) . '@example.test', 'email_verified' => true, 'resource_access' => ['application' => ['roles' => ['reader']]]];
        $token = Firebase\JWT\JWT::encode($claims, $key, 'RS256', 'callback-key'); $exchanges = 0;
        $http = new IdentityHttpService(static function ($settings, $url, $form = null) use ($jwks, &$token, &$exchanges, $identityHarness): array {
            if (str_contains($url, '/.well-known/')) { return ['issuer' => $settings['issuer'], 'code_challenge_methods_supported' => ['S256'], 'authorization_endpoint' => $settings['issuer'] . '/auth', 'token_endpoint' => $settings['issuer'] . '/token', 'jwks_uri' => $settings['issuer'] . '/keys']; }
            if (str_ends_with($url, '/keys')) { return $jwks; }
            if (str_ends_with($url, '/token')) { ++$exchanges; $identityHarness->assertSame('expected-verifier', $form['code_verifier']); return ['id_token' => $token, 'access_token' => 'discard-me', 'refresh_token' => 'never-store-me']; }
            throw new RuntimeException('Unexpected callback test endpoint.');
        });
        $_SESSION['oidc_pending'] = ['state' => 'expected-state', 'nonce' => 'expected-nonce', 'verifier' => 'expected-verifier', 'device' => 'identity-device', 'until' => time() + 60, 'policy' => 1, 'callback' => IdentityProviderService::callbackUri()];
        $request = new RequestFramework(['auth_action' => 'oidc_callback', 'state' => 'expected-state', 'code' => 'one-time-code'], [], ['REQUEST_METHOD' => 'GET'], [], []);
        $service = new OidcAuthenticationService(http: $http); $response = $service->response($request, $browser, 'identity-device');
        $identityHarness->assertSame(303, $response->statusCode());
        $identityHarness->assertSame('/', $response->headerValue('Location'));
        $identityHarness->assertSame(1, $exchanges);
        $identityHarness->assertTrue($browser->authenticatedUserId('identity-device') !== $actor);
        $session = InterfaceDB::fetchOne('SELECT * FROM external_sessions WHERE user_id = :id', ['id' => $browser->authenticatedUserId('identity-device')]);
        $identityHarness->assertSame($claims['exp'], (int)$session['deadline']);
        $identityHarness->assertSame(false, str_contains(json_encode($_SESSION), 'never-store-me'));
        $identityHarness->assertSame(400, $service->response($request, $browser, 'identity-device')->statusCode());
        $identityHarness->assertSame(1, $exchanges);
        $s['provision'] = false;
        InterfaceDB::prepareExecute('UPDATE identity_providers SET config_json = :settings WHERE id = 1', ['settings' => json_encode($s)]);
        AppConfigurationStore::set('app_name', 'Example <App> & Co');
        $claims['sub'] = 'new-disabled-subject';
        $token = Firebase\JWT\JWT::encode($claims, $key, 'RS256', 'callback-key');
        $_SESSION['oidc_pending'] = ['state' => 'expected-state', 'nonce' => 'expected-nonce', 'verifier' => 'expected-verifier', 'device' => 'identity-device', 'until' => time() + 60, 'policy' => 1, 'callback' => IdentityProviderService::callbackUri()];
        $response = $service->response($request, $browser, 'identity-device');
        $identityHarness->assertSame(400, $response->statusCode());
        $identityHarness->assertTrue(str_contains($response->body(), 'New user creation not enabled in Example &lt;App&gt; &amp; Co.'));
        $audit = json_decode((string)InterfaceDB::fetchColumn("SELECT details_json FROM identity_audit WHERE event_type = 'external_operation_failed' ORDER BY id DESC LIMIT 1"), true, 32, JSON_THROW_ON_ERROR);
        $identityHarness->assertSame('account_resolution', $audit['stage']);
        $identityHarness->assertSame('account_creation_disabled', $audit['reason']);
        $identityHarness->assertSame(false, str_contains(json_encode($audit), $token));
        $identityHarness->assertSame(0, (int)InterfaceDB::fetchColumn('SELECT COUNT(*) FROM external_identities WHERE subject = :subject', ['subject' => $claims['sub']]));
        $identityHarness->assertSame(0, $browser->authenticatedUserId('identity-device'));
    });
});
