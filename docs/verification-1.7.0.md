# GetMCP Extensions 1.7.0 verification

## Scope and package

This release reviews GetMCP 1.9.0 and uses its native account gateway, discovery and access-management tools where their behavior is equivalent. Legacy project gateways, previously published remote connections and personal-provider grants remain available under their existing access rules. The separate [native-feature assessment](verification-1.9.0-assessment.md) covers the full GetMCP changelog and explains the migration boundaries.

The local release candidate was built from the Git-normalized staged source based on `v1.6.1`. The deterministic install ZIP contains 272 files and has SHA-256 `f6445bd02918ad239c6fad8949cce797b1364b8e9d824b2d6b0047664fd79fe9`. The same extracted package was used for the package scanners and both WordPress runtime lanes below. The reviewed GetMCP profile fingerprints 232 selected compatibility-sensitive files; it is not a hash of every file in the upstream distribution.

## Local checks

| Check | Result and boundary |
| --- | --- |
| PHP syntax and legacy OAuth/access contracts | `tools/verify.py` passed with PHP 8.2.30, 8.3.29 and 8.4.16 against 255 PHP files, plus 49 JavaScript syntax checks. The legacy authorization contracts used the reviewed GetMCP 1.7 fixture. |
| GetMCP 1.9 compatibility | Five standalone fingerprint and changed-file refusal assertions passed. Seven loaded WordPress suites passed 79 assertions covering native and legacy gateway discovery, member allowlists, hidden and guessed tools, resources, prompts, publication revocation, personal-provider isolation, public-read credential stripping, signing, token refresh and work limits. |
| Shared provider features | On GetMCP 1.9 and the newer WordPress fixture, Google Health passed 91 checks including database-log privacy; connection imports passed 50, the remote catalogue 28, and its synthetic OAuth flow eight. |
| Minimum package runtime | The exact ZIP inventory matched all 272 installed files on WordPress 6.2.2, PHP 8.2.8 and MariaDB 11.4. The seven loaded 1.9 suites passed the same 79 assertions with synthetic records and HTTP. |
| Newer package runtime | The exact ZIP inventory and the same seven loaded suites passed on WordPress 7.1.3, PHP 8.3.28 and MariaDB 11.4. |
| Prior core and legacy behavior | GetMCP 1.6.0 and 1.7.0 each passed 56 gateway checks; affected 1.8.0 and 1.8.1-beta2 provider, Oura, gateway and transport suites passed locally. A synthetic beta-to-1.9 upgrade preserved server settings and both grant stores. A 1.9 adaptation of the legacy gateway suite passed 56 checks. |
| Normal add-on upgrade | The downloaded published 1.6.1 ZIP was verified against its GitHub release digest. In the minimum runtime fixture it reproduced the 1.9 compatibility block; WordPress then installed the 1.7.0 candidate normally. Ten checks passed for server rows, encrypted upstream grants, settings, active plugins, the endpoint guard, updater initialization, runtime readiness and installed package hashes. |
| Updater contract | Twenty-three WordPress updater checks passed using synthetic later-release metadata, including release-asset selection, transient caching, plugin details and changelog rendering, and refusal of foreign or missing assets. |
| Shared fixture | The disposable test prefixes were removed, the original Compose mounts and stopped state restored, and the original database dump matched byte for byte. |

The synthetic HTTP fixture exercises WordPress and the add-on but does not prove real provider consent, provider TLS behavior, every connector, or every resource/prompt/remote rate-limit combination. Other WordPress/PHP/database combinations, multisite, live provider operations and Studio bindings remain unverified. In a synthetic selected-mode catalogue with more than 100 servers, five listings used 153 database queries with the legacy bridge versus 52 without it; those local counts are not production timings.

## Static and package scans

The full candidate extraction was scanned with PHPStan 2.4.0 at level 0, PHPCS 3.13.6 with WordPress rules, and Plugin Check 2.2.0 in update mode with low-severity findings included. These scans reported findings; they are not clean passes.

- PHPStan analyzed all 132 PHP files and reported 39 findings in 20 files. Thirty-two are older version-specific adapters analyzed against 1.9 symbols; the 1.9 gateway handler's fallback and two first-party calls are guarded cross-version paths; two first-party phpseclib findings refer to classes supplied by GetMCP's Composer autoloader. The remaining two are in bundled updater dependencies, including an optional Debug Bar integration. The corresponding runtime lanes and guarded paths above were exercised where applicable.
- PHPCS reported 17,121 errors and 2,338 warnings, predominantly existing formatting and naming debt. Of 612 security, prepared-SQL and capability diagnostics, 467 matched the previous published package, 139 matched GetMCP 1.9 source, one matched the previous adapter, and five were on new protocol exception messages. Those five concern JSON-RPC exception data rather than HTML output; they were reviewed without suppressing the rules. Existing first-party output-escaping and prepared-query findings were checked against their call sites and static query fragments.
- Plugin Check reported 1,438 errors and 545 warnings: 1,564 findings match lines from the published 1.6.1 package and 391 match GetMCP 1.9 source. The remaining 28 are individually accounted for: six exception-message escaping diagnostics; ten GetMCP text-domain diagnostics on the version adapter; one translator-comment diagnostic; four updater-detection errors and two updater-modification warnings for the GitHub distribution contract; one private dependency listing warning; one patch-level Tested-up-to diagnostic; two direct-access diagnostics on files guarded for WordPress or the standalone app; and one legal-notice Markdown warning. The updater details and HTML changelog were verified by the updater contract. These dispositions do not assert WordPress.org acceptance or remove the existing technical debt.

The full scan reports and line-level classification were retained outside the release ZIP. No production secrets or user data are included in the test fixtures or package.
