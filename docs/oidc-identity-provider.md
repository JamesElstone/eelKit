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
   settings, then use **Test Saved Connections**. That test checks discovery,
   signing-key availability and the configured catalogue/import access. The
   application secret and actual user claims are verified by a real sign-in;
   a connection test does not claim those have succeeded.
4. Click **Sync Roles** to fetch, validate and apply the complete role catalogue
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

## Full Keycloak setup walkthrough

This walkthrough records the setup used for the successful Windows eelKit
browser sign-in against Keycloak hosted on FreeBSD. All configuration is through
the Keycloak Admin Console and eelKit WebUI. Replace these example values for
another installation:

| Item | Example |
|---|---|
| eelKit base URL | `http://eelkit.localhost/` |
| Keycloak realm | `sandpit-test` |
| Realm issuer | `https://keycloak-freebsd.lab.elstone.net:8443/realms/sandpit-test` |
| User sign-in client | `eelkit` |
| Role-import service client | `eelkit-role-import` |
| Application client roles | `reader`, `editor` |

### 1. Prepare eelKit's URL and session cookies

Keep a working local administrator session open throughout setup.

1. In **Settings → Web Environment**, set **External Base Web URL** to
   `http://eelkit.localhost/` for this local installation.
2. In **Settings → Application Settings → Session cookies**, set **SameSite
   policy** to **Lax** and save. Leave **Secure cookie** on **Auto** for local
   HTTP; use Secure cookies for deployed HTTPS installations.
3. After changing the cookie policy, close and reopen the private browser window
   used for testing so that it receives a fresh session cookie.

> **Warning:** SameSite **Strict** was the cause of the callback failure in the
> tested setup. A passing connection test does not check browser cookie behaviour.
> Do this step before the first browser sign-in; see the warning under Manual setup.

### 2. Create the user sign-in client

Select **sandpit-test** in the Keycloak realm selector. A console URL such as
`/admin/master/console/#/sandpit-test/clients` still selects the `sandpit-test`
realm; the console's `/master/` prefix is not the application's realm issuer.

Open **Clients → Create client**. Choose **OpenID Connect**, enter client ID
`eelkit`, then click **Next**. On **Capability config**, set:

| Option | Setting |
|---|---|
| Client authentication | On |
| Authorization | Off |
| Standard flow | On |
| Direct access grants | Off |
| Implicit flow | Off |
| Service account roles | Off |
| Standard Token Exchange | Off |
| JWT Authorization Grant | Off |
| OAuth 2.0 Device Authorization Grant | Off |
| OIDC CIBA Grant | Off |
| Require PKCE | On; require S256 if a method selector is available |
| Require DPoP bound tokens | Off |

Click **Next** and enter the login settings:

| Field | Value |
|---|---|
| Root URL | `http://eelkit.localhost/` |
| Home URL | `http://eelkit.localhost/` |
| Valid redirect URIs | `http://eelkit.localhost/?auth_action=oidc_callback` |
| Valid post logout redirect URIs | `http://eelkit.localhost/?auth_action=oidc_logout_callback` |
| Web origins | Leave blank; eelKit performs the OIDC exchange in server-side PHP |

Use the exact redirect URIs displayed by eelKit, without wildcards. Save the
client. Ensure its ID-token signature algorithm is **RS256**, and leave ID-token
encryption disabled. If PKCE is configured under advanced settings in your
Keycloak version, require **S256** there.

Open **Credentials**. Keep **Client Authenticator** as **Client Id and Secret**;
**Allowed authentication method: Any** supports the setup below. Copy **Client
Secret** directly into eelKit's **Application client secret** field. The
**Registration access token** is not needed. Do not paste either client secret
into documentation, chat or source control.

### 3. Create client roles, assign a user and add the ID-token mapper

Under **Clients → eelkit → Roles**, click **Create role**, enter `reader` and
save. Repeat to create `editor`. Each form creates one role. These must be
application **client roles**, rather than unrelated realm roles.

Under **Users → your test user → Role mapping → Assign role**, filter by clients
and assign **eelkit → reader** (or another application role). For a new test user,
also configure their login credentials under **Credentials**.

Under the user's **Details**, enter a valid email and set **Email verified** to
**On** once the address has been verified, then save. The tested example was
`test-user@example.internal`. Use an email that does not already belong to a
local eelKit account: eelKit does not link accounts by email.

Under **Clients → eelkit → Client scopes**, confirm **email** is assigned as a
**Default** scope. Its email and email-verified mappers must include claims in the
ID token. eelKit requests `openid profile email` automatically.

For the role mapper, open **Clients → eelkit → Client scopes → eelkit-dedicated →
Mappers**. If it displays **No mappers**, click **Configure a new mapper**.
Otherwise use **Add mapper → By configuration**. Select **User Client Role** and
enter:

| Mapper field | Value |
|---|---|
| Name | `eelkit-client-roles` |
| Client ID | Click **Select client** and choose `eelkit` |
| Client Role prefix | Leave blank |
| Multivalued | On |
| Token Claim Name | `resource_access.eelkit.roles` |
| Claim JSON Type | String |
| Add to ID token | On |
| Add to access token | Off |
| Add to lightweight access token | Off |
| Add to userinfo | Off |
| Add to token introspection | Off |

Save. Use the literal client ID in this mapper's claim name. In eelKit, use
`resource_access.{client_id}.roles`; eelKit substitutes `{client_id}` itself.
Multivalued must stay On so a single role is still represented as an array.
The relevant ID-token claims should have this shape:

```json
{
  "email": "test-user@example.internal",
  "email_verified": true,
  "resource_access": {
    "eelkit": {
      "roles": ["reader"]
    }
  }
}
```

This is an illustrative claim fragment, not a complete token. Keycloak's
[User Client Role mapper reference](https://www.keycloak.org/admin-api/protocol-mappers)
describes the mapper fields. If you restrict role scope mappings, ensure the
application roles are included in the client's effective scope.

### 4. Create the read-only role-import client

Create another **OpenID Connect** client in the same realm, with client ID
`eelkit-role-import`. On **Capability config**, set **Client authentication** and
**Service account roles** to **On**. Set **Authorization**, **Standard flow**,
**Direct access grants**, **Implicit flow**, all other grants, **Require PKCE**
and **Require DPoP bound tokens** to **Off**. Leave the login URL fields blank
and save.

1. Open this client's **Service account roles → Assign role**.
2. Filter by clients, find **realm-management**, and assign **view-clients only**.
   Do **not** assign `manage-realm`, `realm-admin` or user/write-management roles.
3. Open **Client scopes → Add client scope**, select **kc-admin-api**, and add it
   as **Default**. eelKit also requests this scope explicitly. This was required
   in the tested Keycloak 26.8.2 lab; see Keycloak's
   [Admin REST API access requirements](https://www.keycloak.org/docs/latest/server_admin/index.html#_accessing_admin_rest_api).
4. Open **Credentials**, keep **Client Id and Secret** and **Allowed
   authentication method: Any**, and copy this client's secret into eelKit's
   **Import client secret** field.

> **Permission boundary:** `view-clients` allows reading metadata for other
> clients in the realm. It is not limited to the `eelkit` client. The importer
> must remain a separate service client with its own secret.

### 5. Trust the Keycloak HTTPS certificate

If Keycloak's certificate already chains to a CA trusted by PHP, leave **Private
CA bundle path on this server** blank. PHP's trust configuration may differ from
the browser's, particularly on Windows.

For an internal CA, obtain the root CA certificate and any required issuing
intermediates in PEM/Base-64 format. For a truly self-signed server certificate,
use that certificate as the explicit trust anchor. Verify it through a trusted
channel before trusting it. The hostname and certificate validity dates must
still be correct.

Save the certificate bundle on the machine running eelKit, for example:

```text
C:\Users\James\Documents\eelKit\secure\keycloak-ca-bundle.pem
```

The file contains one or more `-----BEGIN CERTIFICATE-----` blocks, not private
keys, and must be readable by the PHP/web-server account. Enter its absolute path
in eelKit's CA bundle field. On FreeBSD, use the equivalent server-side path.
TLS verification stays enabled. A cURL 60 error indicates certificate
verification failed; it does not necessarily mean the client secret is wrong.

### 6. Save the provider settings in eelKit

Open **Settings → OIDC Identity Provider** and enter:

| Field | Example value |
|---|---|
| Role catalogue adapter | Keycloak Admin API |
| Token endpoint client authentication | `client_secret_basic` |
| Display label | Your preferred provider sign-in label |
| Signed ID-token role claim path | `resource_access.{client_id}.roles` |
| Exact HTTPS issuer URL | `https://keycloak-freebsd.lab.elstone.net:8443/realms/sandpit-test` |
| Application client ID | `eelkit` |
| Application client secret | Secret from **eelkit → Credentials** |
| Keycloak read-only import client ID | `eelkit-role-import` |
| Import client secret | Secret from **eelkit-role-import → Credentials** |
| Private CA bundle path on this server | Absolute bundle path from step 5, if needed |
| Additional approved HTTPS endpoint origins | Leave blank when endpoints use the issuer's origin |
| External session maximum | `900` seconds, or a shorter permitted duration |
| Unmapped User Policy | Deny |

The issuer is the realm URL, not the Admin Console URL, discovery-document URL
or token endpoint. Preserve its exact scheme, hostname, port and any deployment
prefix. Check the realm's discovery document if uncertain about the issuer.

Set **Configuration options** as follows for automatic first-login account
creation:

| Checkbox | Setting |
|---|---|
| Explicitly clear application client secret | Unchecked |
| Explicitly clear import client secret | Unchecked |
| Create eligible external-only users at first sign-in | Checked |

The two clear checkboxes delete saved secrets; they are not enable switches.
Blank secret inputs preserve existing secrets. The generic manual role catalogue
is hidden for the Keycloak adapter and is not used for this setup.

Click **Save Provider Configuration**. Saving disables OIDC sign-in and
invalidates the previous saved connection test, including when changing only
the account-creation checkbox.

### 7. Test, sync and enable role mappings

1. Click **Test Saved Connections** in **Saved Connection Test**. It must show
   **Passed**. This checks discovery, signing keys and import access; it does not
   prove the application secret or actual user token claims work.
2. Click **Sync Roles** in **Last Successful Import**. The Imported role mappings
   table is always visible, but contains zero role entries until a successful
   sync imports roles.
3. Enable each required mapping, select its local target role, and enter a unique
   priority. For example, use editor priority `1` and reader priority `2`.
4. Click **Save Mappings**. Importing alone does not enable a mapping.
5. Use **Edit local role/card permissions** to grant the chosen local roles the
   cards users should access. Newly imported local roles have no card permissions.
6. Click **Enable OIDC Sign-In** in **Status**.

With **Unmapped User Policy: Deny**, at least one available mapping must be
enabled before sign-in can be enabled. Role-card grants and enabled provider
mappings are separate settings. When a user has multiple matching provider roles,
only the mapping with the lowest priority number wins; permissions are not
combined. External mappings cannot target the built-in Admin role.

Run **Sync Roles** again after provider role changes; there is no automatic
background catalogue synchronization. Existing grants survive ordinary imports,
while missing roles have their mappings disabled.

### 8. Test a real sign-in and troubleshoot

Keep the local administrator session open. In a fresh private browser window,
visit `http://eelkit.localhost/`, click the provider sign-in button, and log in
with the Keycloak user assigned an application role. Confirm the browser returns
to eelKit and that the mapped local role grants the expected cards.

| Symptom or diagnostic | Check or correction |
|---|---|
| `OIDC TLS/network request failed (cURL 60)` | Check the CA bundle, server chain, certificate hostname and validity. Save any updated provider configuration and retest. |
| `Test the saved configuration and enable a positive role mapping before enabling sign-in.` | The current saved configuration must pass its test. With Deny selected, enable an available mapping, set its priority and save mappings. |
| `New user creation not enabled in {Application Name}.` | Enable first-sign-in account creation, save provider configuration, retest and re-enable sign-in. |
| Audit reason `invalid_callback_transaction` | Check SameSite Lax and start a fresh session/login. Also check transaction expiry, reused callbacks and configuration changes during sign-in. |
| Audit reason `verified_email_required` | Include a valid email and boolean `email_verified: true` in the ID token. |
| Audit reason `application_roles_missing` or `application_roles_malformed` | Check the ID-token mapper, Multivalued setting, role assignments and eelKit claim path. |
| Audit reason `no_matching_role_mapping` | Enable and save a mapping for the exact role name in the token, or deliberately configure a restricted default role. Empty role claims are always denied. |
| Audit reason `local_email_conflict` | Use a separate test email; automatic linking to an existing local account is forbidden. |

Callback errors include a reference that identifies the corresponding
`identity_audit` entry. Diagnostics record a stage and a fixed reason code;
they do not record authorization codes, tokens or client secrets. Do not share
callback URLs containing authorization codes. Start each retry from eelKit's
sign-in page rather than reloading a callback.

The end-to-end test succeeded after switching eelKit's SameSite policy from
Strict to Lax. The browser rule is described in
[MDN's SameSite reference](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Set-Cookie#samesitesamesite-value).
This validates the tested Windows PHP application against a FreeBSD-hosted
Keycloak; it does not constitute acceptance testing of eelKit running on FreeBSD.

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
Graphical-browser acceptance against each operator's real provider is still
required. The Windows eelKit application has completed a real sign-in against
FreeBSD-hosted Keycloak using the walkthrough above. This does not claim native
FreeBSD acceptance for the eelKit PHP application.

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
