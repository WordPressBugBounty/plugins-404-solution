# includes/root-boot/

Procedural bootstrap functions for the plugin entry point (`404-solution.php`).

## What belongs here

The global `abj404_*` functions that the WordPress plugin entry-point file
delegates to: early settings/path helpers, the runtime clock/logging helpers,
request benchmarking instrumentation, the boot-failure shutdown handler, the
degraded-install admin surface, cron-action listeners, the locale filter,
admin-notice renderers, localhost diagnostics, the `admin_init` readiness
handlers, the boot lifecycle diagnostics (`BootDiagnostics.php`) and the service wiring
that loads `Loader.php` (`PluginServicesBoot.php`); `FullBoot.php` is the sequence that calls them.

The class autoloader itself stays in `404-solution.php` (it cannot be moved here
because `AutoloaderTraitDependenciesCompletenessTest` reads its
`$traitDependencyClasses` array from the entry-point source text).

These are **procedural global functions**, not classes. They are registered
with WordPress as hook callbacks by string name (e.g.
`add_action('template_redirect', 'abj404_404listener')`), so they must remain
global functions with stable names and signatures. They are intentionally NOT
converted to class methods or traits: doing so would change the hook
registration contract.

Only `OpcacheUpgradeGuard.php` and `Autoloader.php` of this directory load on every request; the rest loads from `abj404_full_boot()`. `404-solution.php` loads 8 lean files (the opcache guard,
the error-log fallback, the release boundary, the guarded hooks, the beacon guard, the autoloader and
`includes/core/LeanBootRegistrar.php`) and nothing else; the registrar's hook callbacks call
`abj404_full_boot()` (FullBoot.php, idempotent), which loads the rest of this directory and registers the
plugin's hooks, only when the request is a 404, one of the plugin's own surfaces, or has work due. Rules and
checker: `docs/boot-cost-rules.md`. A file added here is loaded by `abj404_full_boot()`, never by the main file (`scripts/lint/lint-boot-cost.php` refuses a top-level load there).

## What does NOT belong here

- Service-container registration. That lives in `includes/bootstrap/`
  (`CoreServiceRegistration.php`, etc.) and is wired through
  `includes/bootstrap.php` / `includes/Loader.php`. Do not mix DI registration
  into this directory.
- Business logic, data access, or view rendering of the plugin proper. Those
  live in their own `includes/` subtrees and are loaded lazily via the
  autoloader. Functions here only *bootstrap* and *route to* that code.

## Why some entry-point functions stay in `404-solution.php`

A set of structural tests (e.g. `CronListenerServiceWiringTest`,
`OpcacheStaleAfterUpgradeTest`, `PageLoadFallbackHookRegistrationTest`,
`FeedbackTransportCronListenerTest`, `SqlFileIntegrityListCompletenessTest`,
`BlankPagePreventionTest`, `CollationAutoRecoveryTest`) read the source *text*
of `404-solution.php` and assert that specific `abj404_*` functions are defined
there (and inspect their bodies). Those functions cannot be moved without
breaking those tests, so they remain in the entry-point file. Everything not
pinned by such a test is extracted here.

## Direct-access guard

Every file in this directory begins with `<?php` and the standard three-line
guard (`if (!defined('ABSPATH')) {`, then `exit;` on its own line, then `}`),
enforced by `DirectAccessGuardTest`. The one-line spelling is not accepted.
