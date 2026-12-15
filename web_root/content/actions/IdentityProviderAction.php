<?php
/** eelKit Framework; Copyright (c) 2026 James Elstone; BSD-3-Clause. */
declare(strict_types=1);

final class IdentityProviderAction implements ActionInterfaceFramework
{
    public function handle(RequestFramework $request, PageServiceFramework $services): ActionResultFramework
    {
        $browser = new SessionAuthenticationService(); $browser->startSession();
        $device = (string)AntiFraudService::instance()->requestValue('Client-Device-ID');
        $actor = $browser->authenticatedUserId($device);
        try {
            if (!$request->isPost() || !$browser->isValidCsrfToken((string)$request->post('csrf_token', ''))) { throw new RuntimeException('The security token expired. Reload the page.'); }
            if (!IdentityProviderStore::available()) { throw new RuntimeException('Run the eelKit identity-provider database migration first.'); }
            $service = new IdentityProviderService();
            $operation = (string)$request->post('identity_operation', '');
            switch ($operation) {
                case 'reauth': $service->reauthenticate($actor, (string)$request->post('admin_password', ''), (string)$request->post('admin_otp', '')); $message = 'Administrator confirmed for five minutes.'; break;
                case 'save': $service->save($actor, $request->postValues()); $message = 'Provider settings saved. Sign-in is disabled until the saved settings are tested and enabled.'; break;
                case 'test': $service->testConnection($actor); $message = 'Discovery, signing keys and the configured role catalogue passed. The application client secret and role claim are verified during the first real sign-in.'; break;
                case 'preview': (new IdentityRoleImportService())->preview($actor); $message = 'Complete role snapshot fetched. Review and confirm the preview.'; break;
                case 'confirm': (new IdentityRoleImportService())->confirm($actor, (string)$request->post('preview_token', '')); $message = 'Role catalogue imported. New mappings have no permissions and are disabled.'; break;
                case 'mappings': $service->saveMappings($actor, (array)$request->post('mapping', [])); $message = 'Role mappings updated; existing external sessions will require sign-in again.'; break;
                case 'enable': $service->setEnabled($actor, true); $message = 'OIDC sign-in enabled.'; break;
                case 'disable': $service->setEnabled($actor, false); $message = 'OIDC sign-in disabled; external sessions are invalid on their next request.'; break;
                default: throw new RuntimeException('Unknown identity-provider operation.');
            }
            return ActionResultFramework::success(['identity.provider', 'roles', 'users'], [['type' => 'success', 'message' => $message]]);
        } catch (Throwable $e) {
            // HTTP exceptions contain only safe endpoint status/category, never response bodies.
            $safe = get_class($e) === RuntimeException::class || $e instanceof InvalidArgumentException ? $e->getMessage() : 'Identity-provider operation failed. Check the configuration and server diagnostics.';
            return new ActionResultFramework(false, ['identity.provider'], [['type' => 'error', 'message' => $safe]]);
        }
    }
}
