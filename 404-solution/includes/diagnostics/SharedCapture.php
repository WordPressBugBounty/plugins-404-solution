<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The plugin's view of the shared runtime's capture job.
 *
 * Callers never ask whether the runtime booted: every method degrades to a
 * no-op when it did not, which is also what a disabled capture job does.
 *
 * @phpstan-type FatalRow array{type: int, message: string, file: string, line: int}
 */
final class ABJ404_Solution_SharedCapture {

    /**
     * The crash beacon file, prepared while the request is healthy and memory is
     * available (the directory is protected here). The capture job calls this
     * once at boot and writes the beacon to the returned path at fatal time.
     *
     * The path is also cached in $GLOBALS['abj404_crash_beacon_path'], which the
     * healthy-request readers (CrashBeaconStore::forCurrentSite() and the AJAX
     * checkpoint journal) resolve their files from; no fatal-time code reads it.
     *
     * @return string|null Absolute path, or null when the directory cannot be protected.
     */
    public static function beaconFile(): ?string {
        unset($GLOBALS['abj404_crash_beacon_path']);
        $directory = ABJ404_Solution_UploadsDirectory::path();
        if (!ABJ404_Solution_UploadsDirectory::prepare($directory)) {
            return null;
        }
        $file = $directory . ABJ404_Solution_CrashBeaconStore::FILE_NAME;
        $GLOBALS['abj404_crash_beacon_path'] = $file;
        return $file;
    }

    /**
     * Read the shared fatal row at a WordPress boundary that has no error argument.
     *
     * @return FatalRow|null
     */
    public static function fatal(): ?array {
        $runtime = ABJ404_Solution_SharedRuntime::get();
        $fatal = $runtime === null ? null : $runtime->capture()->fatal();
        return self::hasFatalRowShape($fatal) ? $fatal : null;
    }

    /**
     * The package can retain a row from WordPress's recovery filter. Check
     * that it carries all four fields used by the plugin's fatal consumers.
     *
     * @param array<mixed, mixed>|null $fatal
     * @phpstan-assert-if-true FatalRow $fatal
     */
    private static function hasFatalRowShape(?array $fatal): bool {
        return is_int($fatal['type'] ?? null)
            && is_string($fatal['message'] ?? null)
            && is_string($fatal['file'] ?? null)
            && is_int($fatal['line'] ?? null);
    }

    /**
     * Preserve the plugin's native PHP log levels and standing-consent policy.
     *
     * @param array{type: int, message: string, file: string, line: int} $error
     * @return array{level: string, send: bool, standardHandler: bool}
     */
    public static function phpErrorPolicy(array $error): array {
        $isNotice = $error['type'] === E_NOTICE;
        $isPluginPage = function_exists('wp_get_current_user')
            && function_exists('abj404_current_user_is_plugin_admin')
            && ABJ404_Solution_RequestKind::current() === ABJ404_Solution_RequestKind::KIND_ADMIN_PAGE
            && ABJ404_Solution_PluginAdminAccessPolicy::isRequestForPluginAdminPage();
        $isDebugHost = ($isNotice || $isPluginPage) && self::isWhitelistedHost();
        if ($isPluginPage && $isDebugHost && abj404_current_user_is_plugin_admin()) {
            PhpRuntime::setIni(array('directive' => 'display_errors', 'value' => '1'));
        }

        if ($isNotice) {
            return array('level' => $isDebugHost ? 'debug' : 'none', 'send' => false, 'standardHandler' => true);
        }
        $hostWarning = (new ABJ404_Solution_ErrorTypeClassifier())->isRecoverableHostWarning($error['type'], $error['message']);
        return array('level' => $hostWarning ? 'debug' : 'error', 'send' => !$hostWarning, 'standardHandler' => true);
    }

    /** Read the existing developer host allowlist using the same host precedence as the legacy handler. */
    private static function isWhitelistedHost(): bool {
        $server = RequestInput::server();
        $host = $server->line('SERVER_NAME') ?? $server->line('HTTP_HOST') ?? '(not found)';
        $whitelist = $GLOBALS['abj404_whitelist'] ?? null;
        return is_array($whitelist) && in_array($host, $whitelist, true);
    }

    /**
     * Run an observer after the capture job has recorded a fatal, with the same
     * row (type, message, file, line) every other observer receives. The
     * observer runs for every PHP fatal of the request, not only this plugin's:
     * an observer that reacts to this plugin's files filters on the row itself.
     * It is skipped once the plugin files are gone (RuntimePresence), and it is
     * dropped silently when the shared runtime did not boot or capture is off.
     *
     * @param callable(FatalRow): void $observer
     * @return void
     */
    public static function onFatal(callable $observer): void {
        $runtime = ABJ404_Solution_SharedRuntime::get();
        if ($runtime === null) {
            return;
        }
        $runtime->capture()->onFatal(static function (array $fatal) use ($observer): void {
            if (ABJ404_Solution_RuntimePresence::isAvailable() && self::hasFatalRowShape($fatal)) {
                $observer($fatal);
            }
        });
    }

    /**
     * Request identity the crash beacon carries: the kind of request and, for
     * admin-ajax, the action. Read while the request is healthy; the capture
     * job caches the result and reads nothing at fatal time.
     *
     * @return array<string, string|null>
     */
    public static function beaconContext(): array {
        $kind = ABJ404_Solution_RequestKind::current();
        return array(
            'request_kind' => $kind,
            'request_action' => $kind === ABJ404_Solution_RequestKind::KIND_ADMIN_AJAX
                ? ABJ404_Solution_RequestKind::currentAjaxAction() : null,
        );
    }

    /**
     * Supply the prepared frame when the shared runtime writes the crash beacon.
     * This only reads primitives cached while memory was available.
     *
     * @return array<string, mixed>|null
     */
    public static function failureFrame(): ?array {
        // No snapshot can exist before the collector has been loaded.
        // The released class an update can leave in memory has no snapshot to give.
        $frame = class_exists('ABJ404_Solution_RequestFailureFrame', false)
            && method_exists(ABJ404_Solution_RequestFailureFrame::class, 'fatalSnapshot') // @phpstan-ignore function.alreadyNarrowedType (the released class can be in memory)
            ? ABJ404_Solution_RequestFailureFrame::fatalSnapshot() : null;
        $evidence = self::linkEvidence();
        if ($evidence === null) {
            return $frame;
        }
        $merged = ($frame ?? array()) + array('link_evidence' => $evidence);
        // The capture job drops a frame over 4096 JSON bytes whole. The class-link evidence
        // is the part a mixed-version fatal cannot be diagnosed without, so it wins the room.
        $json = json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return is_string($json) && strlen($json) <= 4000 ? $merged : array('link_evidence' => $evidence);
    }

    /**
     * Evidence about the fatal that just happened, when it is this plugin's: the
     * opcache guard outcome, version stamp, opcache limits and the identities of
     * the failing file and the parent class's file. Reads in-memory values plus one
     * stat and one hash per named file; never opcache's full script list.
     *
     * @return array<string, mixed>|null
     */
    private static function linkEvidence(): ?array {
        $fatal = error_get_last();
        if ($fatal === null) {
            return null;
        }
        // An out-of-memory fatal has only the capture job's reserve left, and the observers
        // that run after this callback need it: it takes no part in a class link.
        if (strpos($fatal['message'], 'Allowed memory size') === 0) {
            return null;
        }
        $pluginDir = defined('ABJ404_PATH') ? rtrim((string) ABJ404_PATH, '/\\') : dirname(__DIR__, 2);
        $inPlugin = strpos(str_replace('\\', '/', $fatal['file']), str_replace('\\', '/', $pluginDir) . '/') === 0
            || strpos($fatal['message'], 'ABJ404_Solution_') !== false;
        if (!$inPlugin || ABJ404_Solution_ReleaseBoundary::replaced()) {
            return null;
        }
        try {
            require_once __DIR__ . '/LinkFailureEvidence.php';
            return ABJ404_Solution_LinkFailureEvidence::collectLive($fatal, $pluginDir);
        } catch (\Throwable $cause) {
            if (function_exists('abj404_logPhpFallback')) {
                abj404_logPhpFallback('crash-beacon', '[LINK_EVIDENCE_FAILED] Class-link evidence could not be collected ('
                    . get_class($cause) . ' code ' . $cause->getCode() . ').');
            }
            return null;
        }
    }

    /**
     * Refresh the cached beacon context. REST_REQUEST is defined after the
     * earliest plugin bootstrap, so this runs again at the REST lifecycle
     * boundary, before handlers can fail, and a REST fatal is not mislabeled
     * as a front-end request.
     *
     * @return void
     */
    public static function refreshBeaconContext(): void {
        $runtime = ABJ404_Solution_SharedRuntime::get();
        if ($runtime !== null) {
            $runtime->capture()->refreshBeaconContext();
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SharedCapture::class);
}
