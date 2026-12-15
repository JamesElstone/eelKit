<?php
// Read-only rendering checks; uses fixture role data, not application accounts.
declare(strict_types=1);
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/\\');
require $root . '/web_root/classes/bootstrap.php';
// Render fixtures with in-memory defaults, without creating a runtime app.php.
$defaults = (new ReflectionMethod(AppConfigurationStore::class, 'defaults'))->invoke(null);
(new ReflectionProperty(AppConfigurationStore::class, 'config'))->setValue(null, $defaults);
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
    exit(1);
});
$connection = new ReflectionProperty(InterfaceDB::class, 'connection');
$previousConnection = $connection->getValue();
$fixture = new PDO('sqlite::memory:');
$connection->setValue(null, $fixture);
register_shutdown_function(static fn() => $connection->setValue(null, $previousConnection));
require $root . '/web_root/content/cards/role_assignment.php';
function checkDisplay(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
}
$stored = 'OIDC 0123456789abcdef · Reader <Ops>';
checkDisplay(HelperFramework::roleDisplayName($stored) === 'oidc:Reader <Ops>', 'Imported provider label has the wrong prefix.');
checkDisplay(HelperFramework::roleDisplayName('OIDC training') === 'OIDC training', 'Ordinary local role name changed.');
checkDisplay(HelperFramework::roleDisplayName('Reader <Ops>', true) === 'oidc:Reader <Ops>', 'Provider catalogue label has no OIDC prefix.');
$roles = [
    ['id'=>7,'role_name'=>$stored],
    ['id'=>8,'role_name'=>'OIDC fedcba9876543210 · Reader <Ops>'],
    ['id'=>9,'role_name'=>'OIDC training'],
];
$context = ['page'=>['csrf_token'=>'display-check'],'services'=>['roles_dashboard'=>[
    'roles'=>$roles,'selected_role_id'=>7,'matrix_rows'=>[],
]]];
$html = (new _role_assignmentCard())->render($context);
checkDisplay(!str_contains($html, '0123456789abcdef') && !str_contains($html, 'fedcba9876543210'), 'Internal identifier leaked into role-assignment HTML.');
checkDisplay(str_contains($html, '<option value="7" selected>oidc:Reader &lt;Ops&gt;</option>'), 'Selected role ID or escaped label changed.');
checkDisplay(str_contains($html, '<option value="8">oidc:Reader &lt;Ops&gt;</option>'), 'Same-name provider roles lost their distinct IDs.');
checkDisplay($roles[0]['role_name'] === $stored, 'Stored role name was modified.');
echo "PASS: role-assignment labels, distinct IDs, selected role and HTML escaping.\n";
require $root . '/web_root/content/cards/add_user.php';
$createContext = ['page'=>['csrf_token'=>'display-check'],'services'=>[
    'password_policy'=>'Example policy',
    'invite_availability'=>['available'=>true,'smtp_ready'=>true,'sms_ready'=>true],
    'current_users_dashboard'=>['roles'=>$roles],
]];
$html = (new _add_userCard())->render($createContext);
checkDisplay(!str_contains($html, '0123456789abcdef') && !str_contains($html, 'fedcba9876543210'), 'Internal identifier leaked into create/invite selectors.');
checkDisplay(str_contains($html, '<option value="7">oidc:Reader &lt;Ops&gt;</option>'), 'User-creation role selector does not use the OIDC label.');
checkDisplay(str_contains($html, '<option value="9">OIDC training</option>'), 'Ordinary local role label changed.');
echo "PASS: user-creation/invitation role options preserve IDs and hide internal identifiers.\n";
require $root . '/web_root/content/cards/current_users.php';
$currentCard = new _current_usersCard();
$usersContext = ['services'=>['current_users_dashboard'=>[
    'roles'=>$roles,'current_user'=>['id'=>99],
    'current_users'=>[
        ['id'=>21,'role_id'=>7,'authentication_mode'=>'local'],
        ['id'=>22,'role_id'=>7,'authentication_mode'=>'external'],
    ],
]]];
$userRows = (new ReflectionMethod(_current_usersCard::class, 'rows'))->invoke($currentCard, $usersContext);
checkDisplay($userRows[0]['role_label'] === 'oidc:Reader <Ops>', 'User-table export row contains an internal role name.');
$select = new ReflectionMethod(_current_usersCard::class, 'roleSelectHtml');
$html = $select->invoke($currentCard, $usersContext, $userRows[0]);
checkDisplay(str_contains($html, '<option value="7" selected>oidc:Reader &lt;Ops&gt;</option>'), 'Existing-user selector lost its role ID, selection or escaped OIDC label.');
checkDisplay(!str_contains($html, '0123456789abcdef'), 'Existing-user selector exposes an internal identifier.');
if (is_file($root . '/web_root/classes/service/ExternalIdentityService.php')) {
    $html = $select->invoke($currentCard, $usersContext, $userRows[1]);
    checkDisplay(str_contains($html, 'OIDC managed') && str_contains($html, 'oidc:Reader &lt;Ops&gt;'), 'Managed external-user role label is inconsistent.');
}
echo "PASS: current-user selectors, managed labels and export rows use the same OIDC names.\n";
$fixture->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, role_name TEXT, created_at TEXT, updated_at TEXT)');
$insert = $fixture->prepare('INSERT INTO roles (id, role_name) VALUES (?, ?)');
$insert->execute([7, $stored]);
$insert->execute([9, 'local reader']);
try {
    $connection->setValue(null, $fixture);
    $service = new RoleAssignmentService();
    checkDisplay($service->displayRoleName(7) === 'oidc:Reader <Ops>', 'Role confirmation changed the OIDC prefix or provider-name case.');
    checkDisplay($service->displayRoleName(9) === 'Local Reader', 'Ordinary local-role confirmation changed.');
    checkDisplay($service->displayRoleName(RoleAssignmentService::ADMIN_ROLE_ID) === 'Admin', 'Built-in Admin label changed.');
} finally {
    $connection->setValue(null, $previousConnection);
}
echo "PASS: confirmation labels retain oidc: casing and preserve local/Admin labels.\n";
if (is_file($root . '/web_root/content/cards/identity_provider.php')) {
    require $root . '/web_root/content/cards/identity_provider.php';
    $settings = IdentityProviderService::defaults();
    $settings['client_secret_configured'] = false;
    $settings['import_secret_configured'] = false;
    $settings['default_role'] = 7;
    $html = (new _identity_providerCard())->render(['auth'=>['role_id'=>-1],'page'=>['csrf_token'=>'display-check'],'services'=>['identity'=>[
        'ready'=>true,'enabled'=>false,'tested'=>false,'settings'=>$settings,
        'callback'=>'http://eelkit.localhost/?auth_action=oidc_callback','configuration_error'=>'',
        'preview'=>null,'preview_token'=>'','reauth_until'=>0,
        'local_roles'=>$roles,'roles'=>[['id'=>41,'source_name'=>'Reader <Ops>','description'=>'',
            'available'=>1,'enabled'=>0,'priority'=>null,'target_role_id'=>7]],
    ]]]);
    checkDisplay(!str_contains($html, '0123456789abcdef') && !str_contains($html, 'fedcba9876543210'), 'Internal identifier leaked into identity-provider HTML.');
    checkDisplay(str_contains($html, '<option value="7" selected>oidc:Reader &lt;Ops&gt;</option>'), 'Mapping target ID or escaped label changed.');
    checkDisplay(str_contains($html, 'Restricted default: oidc:Reader &lt;Ops&gt;'), 'Default-role selector still shows an internal name.');
    checkDisplay(str_contains($html, 'Enable mapping for oidc:Reader &lt;Ops&gt;'), 'Accessible mapping label omits the OIDC prefix.');
    echo "PASS: imported mappings and default-role selector show escaped provider labels.\n";
}
