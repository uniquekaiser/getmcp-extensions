=== GetMCP Extensions ===
Contributors: uniquekaiser
Tags: mcp, oauth, gateway, automation
Requires at least: 6.2
Tested up to: 7.1.3
Requires PHP: 8.2
Requires Plugins: getmcp
Stable tag: 1.7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Personal MCP connections, project gateways and explicit user access. Developed by Synergetic Dev.

== Description ==

Developed by [Synergetic Dev](https://synergetic.dev/).

Add native OAuth user restrictions, remote Streamable HTTP connections, project gateways, configuration import previews and encrypted custom headers. Each user can connect their own upstream accounts. Optional modules preserve stored configuration when disabled.

On GetMCP 1.9, use the native server editor for new project gateways and remote MCP connections. Existing Extensions connections retain their access rules and credentials; review them before moving to native options.

Public GitHub release updates appear in the WordPress dashboard without a client token. Install the versioned release ZIP once to bootstrap updates; development checkouts do not self-update.

Single-site installations only. GetMCP must be installed separately. Verify compatible build diagnostics before enabling connections. Existing subscription limits continue to apply.

== Installation ==

1. Back up files/database and retain encryption salts. Validate in staging.
2. Activate GetMCP, upload the versioned release ZIP, then activate GetMCP Extensions.
3. Configure GetMCP Extensions, Gateways & Remote MCP and My MCP Connections.
4. Keep the persistent endpoint guard until protected definitions have been retired or migrated.

== Frequently Asked Questions ==

= Do updates need a GitHub token? =
No. Release packages and update information are public.

= Can imports run local commands? =
No. Command-only configurations require a reviewed native port.

= Does deleting the add-on remove access restrictions? =
No. Its persistent endpoint guard blocks affected endpoints until a compatible runtime returns or records are deliberately migrated.

== Changelog ==

= 1.7.0 =

* [COMPAT] Support the reviewed GetMCP 1.9.0 build while continuing to block unreviewed builds.
* [DEPRECATE] Prefer native access-management tools for new clients while keeping the earlier tool names available to existing clients.
* [IMPROVE] Use native account-gateway discovery and recommend native project gateways and remote connections for new configurations. Existing connections retain their current access rules and credentials.
* [FIX] Preserve authorized legacy remote, personal-provider and public read-only access through the native account gateway, including discovery, resources and prompts.
* [FIX] Apply per-caller and shared work limits to legacy gateways and renew expired broker grants through the current refresh interface.
* [FIX] Keep legacy connection exports recognizable without exposing stored credentials, query strings or site-specific grants.
* [FIX] Duplicate legacy connections as private drafts without copying credentials, URL query secrets, gateway members or user grants.
* [SECURITY] Refuse requests when required signing credentials are missing or personal-provider authentication conflicts with signing.
* [SECURITY] Reject attempts to change a legacy endpoint's identity or WordPress sign-in to an incompatible type.
* [SECURITY] Keep local tool, resource and prompt rows attached to legacy remotes out of the native account gateway.
* [DEV] Add isolated compatibility, signing, privacy and work-limit checks.

= 1.6.1 =

* [COMPAT] Support the reviewed GetMCP 1.8.1-beta2 build while continuing to block unreviewed builds.
* [SECURITY] Preserve credential redaction, connector plan limits and DNS-pinned remote requests on the reviewed beta.
* [FIX] Correct the compatibility notice navigation arrow.
* [DEV] Add upgrade, endpoint-guard and cross-version compatibility checks.

= 1.6.0 =

* [NEW] Connect individual Oura accounts on GetMCP 1.8 using personal OAuth grants.
* [NEW] Allow explicitly configured public, read-only upstreams through existing authorized project and account gateways without forwarding gateway credentials.
* [SECURITY] Keep Oura health responses out of shared caches, replay records, and third-party protocol filters; protect single-use refresh tokens against uncertain retries.
* [FIX] Preserve existing Gateway permissions when restoring access to reviewed public upstreams.
* [DEV] Add isolated consent, token rotation, privacy, and Gateway refusal checks.

= 1.5.0 =

* [NEW] Allow all eligible WordPress users to connect their own provider accounts when an administrator enables that policy.
* [IMPROVE] Restore eligible personal OAuth provider tools to the GetMCP 1.8 account Gateway using each caller’s own saved grant.
* [FIX] Migrate eligible paused project gateways that retain supported provider timeout and disabled privacy settings without changing their status or membership.
* [FIX] Automatically migrate eligible legacy native and mailbox servers with supported timeout settings while preserving their credentials and access rules.
* [FIX] Report gateway and remote connection readiness using their actual configuration and make pending migration reviews easier to locate.
* [SECURITY] Keep unreviewed endpoints, unavailable grants and accounts without permission out of the account Gateway; preserve prior access rules when migration history cannot be verified.
* [DEV] Add disposable migration, readiness and personal OAuth isolation regression checks.

= 1.4.0 =

* [COMPAT] Support the reviewed GetMCP 1.8.0 release while retaining compatibility with supported earlier installations.
* [IMPROVE] Automatically transition eligible existing WordPress sign-in settings and personal grants while preserving server identities, credentials and access rules.
* [IMPROVE] Keep existing remote connections and project gateways working during migration, including gateway access to remote tools, resources and prompts.
* [SECURITY] Preserve existing gateway grants where their prior access can be verified; keep current rules and flag gateways for review when earlier access cannot be established.
* [FIX] Preserve protected settings and defer unsupported or conflicting migrations for administrator review instead of overwriting existing configuration.
* [NEW] Add a Google Health template with personal OAuth, read tools, daily and weekly summaries, and available nutrition and hydration data.
* [FIX] Retain Google Health offline consent parameters when saving a new authentication client ID.
* [SECURITY] Enforce reviewed health scopes and endpoints and keep health payloads out of response caches, replay and protocol logs.
* [DEV] Add migration, gateway, connector and access regression checks using disposable local fixtures.

= 1.4.0-beta.1 =

* [NEW] Add a Google Health native template with personal OAuth, read tools, daily/weekly summaries and available nutrition/hydration data.
* [FIX] Retain Google Health offline consent parameters when the native Authentication editor saves a new client ID.
* [SECURITY] Enforce health scopes and reviewed endpoints; omit health payloads from response caches, replay and protocol logs.
* [DEV] Add self-cleaning shared-fixture checks and explicit live-provider acceptance gaps.
* [DEV] Publish test prereleases separately from stable releases and dashboard updates.

= 1.3.0 =

* [NEW] Browse hosted services in Remote MCP Servers with native card styling, search and categories, separate from Templates.
* [NEW] Save and authorize personal OAuth connections in one flow, with the creating WordPress user selected by default; test other authentication modes after saving.
* [FIX] Keep the remote catalogue on its own route and menu selection, preserving gateway and saved-connection views.
* [FIX] Invalidate cached GetMCP 1.7 admin adapters using the selected bundle content hash.
* [FIX] Wrap connection header actions to fit narrow screens without squeezing the page title.
* [SECURITY] Keep other users, gateway membership and original gateway publication opt-in; preserve failed connections for explicit correction and retry.
* [DEV] Add reviewed catalogue import tooling and local permission and gateway-isolation checks.

= 1.2.4 =

* [FIX] Show Google Ads, Google Analytics, Google Search Console, Meta Ads and Instagram in the searchable Templates catalogue on GetMCP 1.7.0.
* [NEW] Install marketing templates into new draft servers with empty user allowlists and no stored credentials, then open Authentication for setup.

= 1.2.3 =

* [FIX] Expand the Client Authentication dropdown so WordPress sign-in (GetMCP) is visible alongside the complete native authentication choices.
* [FIX] Version every injected JavaScript asset from its file contents so browsers and CDNs fetch changed admin code after maintenance updates.

= 1.2.2 =

* [COMPAT] Support GetMCP 1.7.0 with a separately verified compatibility profile and version-specific adapters while retaining GetMCP 1.6.0 support.
* [FIX] Load isolated 1.6 and 1.7 admin bundles so each supported core version renders the correct native app and add-on routes.
* [FIX] Preserve GetMCP 1.7 server settings validation, FTP handling, OAuth branding, and the native admin/FTP interface alongside add-on screens; use only public UrlGuard methods across both releases.
* [FIX] Restore native WordPress OAuth controls in GetMCP 1.7 while keeping other authentication cards available and accepting the native provider configuration.
* [FIX] Keep GetMCP's full client-authentication choices visible alongside WordPress sign-in, and replace irrelevant external OAuth setup fields with clear first-party guidance.
* [SECURITY] Include the complete 1.7 core and admin asset inventory in runtime integrity checks so unreviewed vendor changes keep affected endpoints blocked.

= 1.2.1 =

* [FIX] Keep refreshable Google accounts connected when a short-lived access token expires; show automatic renewal separately from required reauthorization.
* [FIX] Return provider and Remote MCP consent to the originating admin, profile or standalone connection screen using protected OAuth state.
* [FIX] Keep available Google Ads discovery results when a disabled customer rejects hierarchy access, and explicitly report incomplete coverage.
* [SECURITY] Prevent personal connection responses from being cached and bypass previously cached status responses in the browser.

= 1.2.0 =

* [NEW] Preview and import multiple Remote MCP servers with editable names, user access and independent retry results.
* [NEW] Add Remote MCP from My MCP Connections and copy accessible project gateway URLs.
* [NEW] Connect Codex Desktop with direct HTTP and copyable config.toml.
* [NEW] Convert client configuration between Claude/Cursor JSON, VS Code JSON and Codex TOML with secret redaction.
* [NEW] Install five marketing templates into empty draft native servers with credentials and messaging activation kept separate.
* [FIX] Show project gateways on the original Gateway screen and return saved gateways to the correct list.

= 1.1.2 =

* [FIX] Include icons, valid publisher links and categorized HTML changelogs in the WordPress release-details response.
* [SECURITY] Discard invalid cached update packages without interrupting the Plugins screen.
* [DEV] Verify anonymous release delivery and dashboard upgrades with preserved configuration in disposable compatibility environments.

= 1.1.1 =

* [NEW] Receive WordPress dashboard updates from public GitHub releases without a client token.
* [IMPROVE] Show Synergetic Dev publisher information, release details and update icons.
* [SECURITY] Accept only the matching versioned release package and keep development checkouts outside automatic updates.
* [DEV] Add reproducible packages, local verification commands, API documentation and a Graphify architecture map.

= 1.1.0 =

* [FIX] Preserve encrypted secrets and advanced OAuth settings during Authentication saves, with explicit clear controls and stale-save rejection.
* [NEW] Import remote connections from configuration previews and edit authentication and encrypted custom headers through individual fields.
* [NEW] Connect personal REST-provider accounts and select encrypted, per-user Instagram Page credentials.
* [SECURITY] Require current permissions, Page ownership and a harmless read before enabling reviewed messaging drafts; isolate identities and disable mutation retries.
* [IMPROVE] Discover provider accounts, show connection readiness and normalize nested Meta response envelopes.

= 1.0.0 =

* [NEW] Add native WordPress OAuth with searchable user allowlists and optional feature switches.
* [NEW] Connect remote Streamable HTTP servers with personal OAuth, tool, resource and prompt routing.
* [NEW] Create project gateways with explicit server membership and user restrictions while preserving the original gateway.
* [SECURITY] Enforce endpoint-bound tokens, identity-scoped sessions and a persistent endpoint guard when the extension is unavailable.

== Upgrade Notice ==

= 1.1.1 =
Install this release ZIP once on installations without the public updater. Preserve salts, existing data and the owned persistent guard.
