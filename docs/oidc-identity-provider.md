# OIDC Identity Provider

Configure the integration in **Settings → OIDC Identity Provider** while signed
in with access to that card through eelKit's role/card permissions. Configuration is through the WebUI. The provider
and automatic provisioning are disabled initially; installing the schema does
not connect to or configure an external identity provider.

## Manual setup

> **Warning — session cookie policy:** Before testing OIDC, open **Settings →
> Application Settings → Session cookies** and set **SameSite policy** to **Lax**.
> **Strict** prevents the browser sending eelKit's session cookie on the return
> redirect from an external provider. The pending login cannot be recovered and
> the callback fails, even when **Test Saved Connections** has passed. Keep
> **Secure cookie** on **Auto** for local HTTP development; deployed HTTPS
> installations must use Secure cookies. SameSite **None** is not required for
> eelKit's top-level GET callback.

1. In **Web Environment**, set the explicit External Base Web URL. Local
   `http://eelkit.localhost` development is supported; other deployments require
   HTTPS. Callback hosts never come from request or forwarded headers.
2. Enter the issuer, application client ID and secret yourself. Blank secret
   fields preserve the previous value; clearing a secret is a separate checkbox.
   A private deployment can use an explicit server-side CA bundle path. TLS
   verification is always enabled.
3. Choose the role catalogue source and signed ID-token role claim path. Save
   settings, then use **Test saved connection**. That test checks discovery,
   signing-key availability and the configured catalogue/import access. The
   application secret and actual user claims are verified by a real sign-in;
   a connection test does not claim those have succeeded.
4. Click **Sync roles** to fetch, validate and apply the complete role catalogue
   in one operation. For generic OIDC, this syncs the manually entered catalogue.
   New local roles have no card permissions and their mappings are disabled.
   Imported roles show `oidc:` followed by the original provider role name throughout
   the interface: provider mappings, role selectors, user tables, exports and role
   confirmation messages. The generated hexadecimal identifier stays in the stored
   local name and is hidden from labels. Ordinary local and Admin role labels keep
   their existing behaviour.
5. Grant the required local card permissions on **Roles**. Select positive
   local mapping targets and unique priorities in the identity-provider card;
   lower priority wins when several external roles match. Enable the mappings.
   For a selected non-Admin role that should access every card, enable Developer
   Options and use the red **Allow all for selected role** button beside the role
   dropdown. It opens the existing chicken-check confirmation before saving the
   complete permission change. The button is disabled with Developer Options off
   or Admin selected, and the server enforces the developer setting too. It does
   not change users' role assignments.
6. Explicitly enable first-login provisioning if desired, then enable OIDC
   sign-in. Retain a tested local administrator for recovery.

Saving provider settings disables sign-in and invalidates the connection test
until the saved configuration is retested and enabled. Policy changes invalidate
existing external sessions on their next protected request. Existing local-only
sessions continue to use their existing authentication rules.

> **Reminder — test a fresh browser session:** After changing SameSite policy,
> close and reopen the private browser window (or clear eelKit's cookies), then
> start a new sign-in from eelKit. Do not reload an old callback URL: authorization
> codes and pending transactions are single-use. If the audit reports
> `invalid_callback_transaction`, check the cookie policy first; expired or reused
> transactions and other callback validation failures can also cause that code.
> This setup was confirmed against the local Windows installation: changing
> SameSite from Strict to Lax resolved the Keycloak callback failure.

## Compatible OIDC providers

Use a confidential authorization-code client supporting PKCE S256 and RS256
signed ID tokens. Client authentication can use `client_secret_basic` or
`client_secret_post`. Register the exact callback and post-logout URI displayed
in the card; do not register wildcard redirects. The callback is the canonical
application URL with `?auth_action=oidc_callback`; optional provider logout returns
to the same URL with `?auth_action=oidc_logout_callback`.

The application requests `openid profile email`. Tokens must include a valid
subject, issuer, audience, nonce, issued-at and expiry, a verified email with
boolean `email_verified=true`, and a nonempty array of role names at the
configured claim path. Not all providers emit these claims by default: configure
their mappers/client policies accordingly. There is no email-based account
linking or conversion of existing local accounts.

For generic OIDC, enter the catalogue manually as one `stable-id|exact-role-name`
per line. The ID is an administrator-controlled catalogue identity; it is not
proved by the role-name claim. For example:

```text
reader-v1|reader
operator-v1|operator
```

The claim path can be `roles`, `groups`, or a dotted nested path. In a path such
as `resource_access.{client_id}.roles`, `{client_id}` is replaced as one opaque
segment, including when a client ID contains dots. Matching is case-sensitive.
Missing, malformed or empty role claims always deny access, even when a restricted
default role is configured. Prefer an explicit baseline role such as `access`
mapped to restricted permissions. Built-in Admin is never an external target.

## Optional Keycloak role import

Select **Keycloak Admin API**, provide the exact `/realms/REALM` issuer and use
`resource_access.{client_id}.roles` as the role claim path. Configure Keycloak's
client-role mapper to include effective roles in the **ID token**, not just the
access token. Keycloak's Standard Flow is the authorization-code flow; require
PKCE S256 and leave password grants and implicit flow disabled.

Create a separate confidential import service client. The tested built-in grant
is `realm-management/view-clients`. On Keycloak 26.8.2, also assign the built-in
`kc-admin-api` client scope; the importer requests that scope explicitly. Do not
grant realm-admin or user/write privileges. `view-clients` permits viewing other
clients' metadata in the realm, so it is not a single-client permission boundary.

Sync resolves the human-readable client ID to its internal UUID, validates all
pages before changing local data, and applies the snapshot transactionally. Failed/partial
fetches preserve the last catalogue and import timestamp. Repeated imports and
source renames preserve local grants. Missing mappings are disabled; reappearing
roles require explicit re-enablement. A recreated source ID never inherits the
old local role or permissions. Refresh after provider role changes: a standard
role-name token cannot detect deletion/recreation of the same name between imports.

## Sessions, secrets and recovery

External accounts have no local password and cannot acquire one through user
editing, invitations, account completion, password reset or the reset helper.
Their profiles and effective role come from validated provider claims and local
mapping policy. Administrators can suspend local access. Provider login does
not claim that local OTP ran; supplied `acr`/`amr` evidence is retained separately.

External sessions expire at the earlier of ID-token expiry and the configured
maximum (at most 900 seconds). Activity does not extend the deadline; refresh
tokens are discarded. Remote provider revocation is observed at the next OIDC
authentication, not immediately. Local logout remains available during outages.
The current-user card offers a separate provider logout, which may affect other
applications; local authentication is cleared before contacting the provider.

Secrets are stored as immutable protected files under `secure/`, referenced by
database configuration, and never rendered in the WebUI. ID tokens are retained
server-side only for optional provider logout and purged on logout/expiry checks.
Do not distribute protected runtime configuration, databases or backups containing
these values. Configure web-server/reverse-proxy access logs to omit callback
query credentials; the application never writes token/code payloads to its audit.

Disable the provider from local administrator Settings to recover. This preserves
accounts, roles, permissions and history. Do not revert to an older build that
cannot enforce external-only account restrictions. Changing issuer or client
identity disables mappings and invalidates external sessions; identity links are
never automatically moved to the replacement configuration.

## Dependencies and validation

`firebase/php-jwt` 7.3.0 (BSD-3-Clause) is pinned in `composer.lock` and packaged
under `third_party/`. It performs signature/JWK verification; eelKit owns OIDC
transaction, transport and claim policy. Deploy that directory with the framework.
Composer is needed only to reproduce dependencies during development/builds.
No additional third-party compiled PHP extension or web-server module is used.

In-repository tests exercise signed tokens, hostile claims/signatures, callback
binding/replay, external-only provisioning, session revocation/expiry, mapping
validation, secret handling and import lifecycle using isolated database fixtures.
Windows/FreeBSD graphical-browser acceptance against each operator's real provider
is still required. These tests do not claim native FreeBSD acceptance or a
successful connection to an operator's provider before they configure/test it.

## Role display and bulk-permission controls

Imported roles display as `oidc:` followed by the provider role name throughout
role mappings, user/invitation selectors, user tables and exports, and role
confirmation messages. Generated hexadecimal identifiers remain in stored role
names and are hidden from these labels. Stored IDs and permission mappings are
preserved; ordinary local role labels retain their existing behaviour.

The red **Allow all for selected role** button sits beside **Selected Role**.
It requires Developer Options, administrator access and a valid CSRF token. The
existing chicken-check dialog confirms the named role before saving all its
card permissions in one transaction. Cancel leaves permissions unchanged.
Admin's button is disabled because Admin already has all card permissions.
Ordinary dropdown changes do not grant permissions, and stale confirmations
for a different role are rejected. The developer setting is enforced by the
server as well as the UI. User-role assignments are not changed.

Standalone regression checks use fixture data and an in-memory SQLite database:

```sh
php tools/php/testRoleDisplay.php
php tools/php/testRoleAllowAll.php
node tools/js/testChickenCheck.cjs
```
