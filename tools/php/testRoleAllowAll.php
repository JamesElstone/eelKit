<?php
// Isolated permission/action tests. Never connects to application account databases.
declare(strict_types=1);
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/\\');
$_SERVER = ['SCRIPT_NAME'=>'/index.php','HTTP_HOST'=>'fixture.localhost','REQUEST_METHOD'=>'POST'];
require $root . '/web_root/classes/bootstrap.php';
set_exception_handler(static function (Throwable $e): void { fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n"); exit(1); });
$defaults = (new ReflectionMethod(AppConfigurationStore::class, 'defaults'))->invoke(null);
$defaults['developer_options'] = true;
(new ReflectionProperty(AppConfigurationStore::class, 'config'))->setValue(null, $defaults);
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
(new ReflectionProperty(InterfaceDB::class, 'connection'))->setValue(null, $db);
$db->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, role_name TEXT, created_at TEXT, updated_at TEXT);
    CREATE TABLE users (id INTEGER PRIMARY KEY, role_id INTEGER, authentication_mode TEXT);
    CREATE TABLE role_card_permissions (role_id INTEGER, card_key TEXT, PRIMARY KEY (role_id,card_key));');
$name = 'OIDC 0123456789abcdef · Reader <Ops> "quoted"';
$insert = $db->prepare('INSERT INTO roles (id,role_name) VALUES (?,?)');
$insert->execute([7,$name]); $insert->execute([8,'Other role']);
foreach ([101=>-1,102=>8] as $id=>$role) {
    UserAuthenticationService::primeUserByIdCache(['id'=>$id,'role_id'=>$role,'mobile_number'=>'','authentication_mode'=>'local']);
}
$hasIdentity = class_exists(IdentityProviderStore::class);
if ($hasIdentity) {
    $db->exec('CREATE TABLE identity_providers (id INTEGER PRIMARY KEY, policy_version INTEGER);
        INSERT INTO identity_providers VALUES (1,10);
        CREATE TABLE external_sessions (id INTEGER PRIMARY KEY);
        CREATE TABLE identity_audit (provider_id INTEGER,actor_user_id INTEGER,user_id INTEGER,
            event_type TEXT,details_json TEXT,correlation_id TEXT,occurred_at TEXT);');
}
function assertBulk(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } }
$service = new RoleAssignmentService();
$keys = $service->allKnownCardKeys();
assertBulk(count($keys)>2, 'Expected server-discovered cards.');
$seed = $db->prepare('INSERT INTO role_card_permissions VALUES (?,?)');
$seed->execute([7,$keys[0]]); $seed->execute([8,$keys[0]]);
$count = static fn(int $role): int => (int)$db->query('SELECT COUNT(*) FROM role_card_permissions WHERE role_id='.$role)->fetchColumn();
foreach ([[0,7],[102,7],[101,0],[101,999999],[101,RoleAssignmentService::ADMIN_ROLE_ID]] as [$actor,$role]) {
    assertBulk(empty($service->allowAllCardsForRole($actor,$role)['success']), 'Unauthorised or invalid bulk request was accepted.');
    assertBulk($count(7)===1 && $count(8)===1, 'Rejected request changed permissions.');
}
$defaults['developer_options'] = false;
(new ReflectionProperty(AppConfigurationStore::class, 'config'))->setValue(null,$defaults);
assertBulk(empty($service->allowAllCardsForRole(101,7)['success']) && $count(7)===1 && $count(8)===1, 'Developer Options gate did not protect permissions.');
$defaults['developer_options'] = true;
(new ReflectionProperty(AppConfigurationStore::class, 'config'))->setValue(null,$defaults);
$failKey = $db->quote($keys[count($keys)-1]);
$db->exec("CREATE TRIGGER fail_bulk BEFORE INSERT ON role_card_permissions WHEN NEW.role_id=7 AND NEW.card_key=$failKey BEGIN SELECT RAISE(ABORT,'fixture failure'); END;");
try { $service->allowAllCardsForRole(101,7); throw new RuntimeException('Expected injected database failure.'); }
catch (PDOException $e) { assertBulk(str_contains($e->getMessage(),'fixture failure'), 'Unexpected database error.'); }
assertBulk($count(7)===1 && $count(8)===1, 'Failed batch did not roll back.');
if ($hasIdentity) {
    assertBulk((int)$db->query('SELECT policy_version FROM identity_providers')->fetchColumn()===10, 'Failed batch changed identity policy.');
}
$db->exec('DROP TRIGGER fail_bulk');
foreach ([1,2] as $attempt) {
    $result = $service->allowAllCardsForRole(101,7);
    assertBulk(!empty($result['success']) && $result['allowed_card_count']===count($keys), 'Bulk grant failed.');
    assertBulk($count(7)===count($keys) && $count(8)===1, 'Bulk grant duplicated rows or changed another role.');
}
if ($hasIdentity) {
    assertBulk((int)$db->query('SELECT policy_version FROM identity_providers')->fetchColumn()===12, 'Policy must advance once per bulk action.');
    assertBulk((int)$db->query('SELECT COUNT(*) FROM identity_audit')->fetchColumn()===2, 'Bulk actions must have one audit each.');
}
require $root . '/web_root/content/cards/role_assignment.php';
$context = ['page'=>['csrf_token'=>'fixture-csrf','page_cards'=>['role_assignment']], 'services'=>['roles_dashboard'=>[
    'roles'=>[['id'=>RoleAssignmentService::ADMIN_ROLE_ID,'role_name'=>'Admin'],['id'=>7,'role_name'=>$name]], 'selected_role_id'=>7,'matrix_rows'=>$service->permissionMatrixForRole(7),
]]];
$html = (new _role_assignmentCard())->render($context);
$dom = new DOMDocument(); @$dom->loadHTML($html);
$xpath = new DOMXPath($dom);
$button = $xpath->query('//button[@data-chicken-check="true"]')->item(0);
assertBulk($button instanceof DOMElement, 'Chicken-check button was not rendered.');
assertBulk($button->getAttribute('class')==='button danger' && $button->getAttribute('data-chicken-button-class')==='button danger', 'Action and confirmation must both be red.');
assertBulk(trim($button->textContent)==='Allow all for selected role' && !$button->hasAttribute('disabled'), 'Enabled developer action does not clearly target the selected role.');
assertBulk($button->getAttribute('data-chicken-message')==='Set every card to Allowed for oidc:Reader <Ops> "quoted"?', 'Confirmation label is not safely preserved.');
$form = $button->parentNode;
assertBulk($form instanceof DOMElement && $form->getAttribute('data-ajax')==='true', 'Form does not use existing AJAX/chicken-check handling.');
assertBulk($xpath->query('.//select[@id="roles-role-selector"]',$form)->length===1, 'Button is not beside Selected Role in the same toolbar form.');
assertBulk($xpath->query('.//select[@name="role_id"]/option[@value="7" and @selected]',$form)->length===1, 'Bulk action is not bound to the selected dropdown value.');
assertBulk($button->getAttribute('name')==='action' && $button->getAttribute('value')==='roles-allow-all-cards', 'Bulk action must be selected only by its submit button.');
foreach (['action'=>'roles-select-role','allow_all_role_id'=>'7','csrf_token'=>'fixture-csrf'] as $field=>$value) {
    assertBulk($xpath->query('.//input[@name="'.$field.'" and @value="'.$value.'"]',$form)->length===1, 'Missing protected form field: '.$field);
}
assertBulk(!str_contains($html,'0123456789abcdef'), 'Confirmation leaks the stored role identifier.');
$defaults['developer_options'] = false;
(new ReflectionProperty(AppConfigurationStore::class, 'config'))->setValue(null,$defaults);
$disabledDom = new DOMDocument(); @$disabledDom->loadHTML((new _role_assignmentCard())->render($context));
$disabledButton = (new DOMXPath($disabledDom))->query('//button[@data-chicken-check="true"]')->item(0);
assertBulk($disabledButton instanceof DOMElement && $disabledButton->hasAttribute('disabled'), 'Action must be disabled when Developer Options is off.');
$defaults['developer_options'] = true;
(new ReflectionProperty(AppConfigurationStore::class, 'config'))->setValue(null,$defaults);
$context['services']['roles_dashboard']['selected_role_id']=RoleAssignmentService::ADMIN_ROLE_ID;
$adminDom = new DOMDocument(); @$adminDom->loadHTML((new _role_assignmentCard())->render($context));
$adminButton = (new DOMXPath($adminDom))->query('//button[@data-chicken-check="true"]')->item(0);
assertBulk($adminButton instanceof DOMElement && $adminButton->hasAttribute('disabled'), 'Admin bulk button must stay visible but disabled.');

// Exercise the real page-action administrator and CSRF gates with fixture sessions.
$sessionDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eelkit-bulk-'.bin2hex(random_bytes(6));
mkdir($sessionDir,0700); session_save_path($sessionDir);
register_shutdown_function(static function () use ($sessionDir): void {
    if (session_status()===PHP_SESSION_ACTIVE) { session_write_close(); }
    foreach (glob($sessionDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) { unlink($file); }
    rmdir($sessionDir);
});
(new SessionAuthenticationService())->startSession();
$_SESSION['auth.device_id']='bulk-fixture-device'; $_SESSION['auth.csrf_token']='fixture-csrf';
require $root . '/web_root/content/pages/roles.php';
$page = new _roles();
$action = new ReflectionMethod(_roles::class,'handlePageAction');
$pageServices = new PageServiceFramework(new AppService(sys_get_temp_dir()));
$db->exec('DELETE FROM role_card_permissions WHERE role_id=7');
foreach ([[0,'fixture-csrf'],[102,'fixture-csrf'],[101,'wrong-csrf']] as [$actor,$csrf]) {
    $_SESSION['auth.user_id']=$actor;
    $request = new RequestFramework([],['action'=>['roles-select-role','roles-allow-all-cards'],'role_id'=>7,'allow_all_role_id'=>7,'csrf_token'=>$csrf],$_SERVER,[],['X-AntiFraud-Client-Device-ID'=>'bulk-fixture-device']);
    AntiFraudService::instance($request);
    $result = $action->invoke($page,$request,$pageServices);
    assertBulk(!$result->isSuccess() && $count(7)===0, 'Page action bypassed its administrator/CSRF gate.');
}
$_SESSION['auth.user_id']=101;
$defaults['developer_options'] = false;
(new ReflectionProperty(AppConfigurationStore::class, 'config'))->setValue(null,$defaults);
$forged = new RequestFramework([],['action'=>['roles-select-role','roles-allow-all-cards'],'role_id'=>7,'allow_all_role_id'=>7,'csrf_token'=>'fixture-csrf','developer_options'=>1],$_SERVER,[],['X-AntiFraud-Client-Device-ID'=>'bulk-fixture-device']);
AntiFraudService::instance($forged);
assertBulk(!$action->invoke($page,$forged,$pageServices)->isSuccess() && $count(7)===0, 'Posted flags bypassed the server-side Developer Options gate.');
$defaults['developer_options'] = true;
(new ReflectionProperty(AppConfigurationStore::class, 'config'))->setValue(null,$defaults);
$selectRequest = new RequestFramework([],['action'=>'roles-select-role','role_id'=>8,'allow_all_role_id'=>7,'csrf_token'=>'fixture-csrf'],$_SERVER,[],['X-AntiFraud-Client-Device-ID'=>'bulk-fixture-device']);
AntiFraudService::instance($selectRequest);
assertBulk($action->invoke($page,$selectRequest,$pageServices)->isSuccess() && $count(7)===0 && $count(8)===1, 'Changing the role dropdown triggered a bulk grant.');
$stale = new RequestFramework([],['action'=>['roles-select-role','roles-allow-all-cards'],'role_id'=>8,'allow_all_role_id'=>7,'csrf_token'=>'fixture-csrf'],$_SERVER,[],['X-AntiFraud-Client-Device-ID'=>'bulk-fixture-device']);
AntiFraudService::instance($stale);
assertBulk(!$action->invoke($page,$stale,$pageServices)->isSuccess() && $count(7)===0 && $count(8)===1, 'Stale confirmation affected a different selected role.');
$request = new RequestFramework([],['action'=>['roles-select-role','roles-allow-all-cards'],'role_id'=>7,'allow_all_role_id'=>7,'csrf_token'=>'fixture-csrf'],$_SERVER,[],['X-AntiFraud-Client-Device-ID'=>'bulk-fixture-device']);
AntiFraudService::instance($request);
$result = $action->invoke($page,$request,$pageServices);
assertBulk($result->isSuccess() && $count(7)===count($keys), 'Confirmed page action did not allow every card.');
assertBulk($result->query()['role_id']===7 && in_array('role.assignment',$result->changedFacts(),true), 'Action did not retain selection or invalidate the role card.');
echo "PASS: bulk grant, repeat/idempotence, role isolation, rollback and administrator/CSRF enforcement.\n";
echo "PASS: existing chicken-check form wiring, escaped role label, Admin protection and selected-role refresh.\n";
echo "PASS: red selected-role action, disabled UI and server-side Developer Options enforcement.\n";
echo "PASS: dropdown-adjacent button, ordinary selection leaves permissions unchanged, and stale confirmation is rejected.\n";
if ($hasIdentity) { echo "PASS: one OIDC policy change and audit record per bulk action.\n"; }
