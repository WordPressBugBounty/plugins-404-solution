<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 feedback report transport, which the current release no longer has.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the plugin files, and the released cron listener, error dispatcher, crash beacon reporter and support request handlers call it when a report is due.
 * Without this class that request ended on `Class "ABJ404_Solution_FeedbackTransport" not found`. It answers every call the
 * released code makes the way a request that must simply finish needs: nothing is queued or sent, every send reports failure, and a report that was due is dropped for this request; the current release owns reporting from the next request. Nothing in the current release uses it.
 * Delete with 4.4.2 update support: delete this file and its classmap entry (PluginUpdateReleasedRetiredClassesTest goes with the 4.4.2 fixtures).
 */
class ABJ404_Solution_FeedbackTransport {

    /** @var string */
    const TRANSIENT_PREFIX = 'abj404_pending_report_';

    /** @var int */
    const TRANSIENT_TTL = 86400;

    /** @var string */
    const CRON_HOOK = 'abj404_send_queued_report';

    /**
     * @param array<string, mixed> $payload
     * @param string $type
     * @return void
     */
    public static function queue(array $payload, string $type): void {
    }

    /**
     * @param array<string, mixed> $payload
     * @param string $type
     * @return bool Never: nothing was sent.
     */
    public static function sendNow(array $payload, string $type): bool {
        return false;
    }

    /** @return array<string, mixed> No send happened, so there is nothing to describe. */
    public static function lastSendDiagnostics(): array {
        return array();
    }

    /** @return bool */
    public static function lastSendUsedFallback(): bool {
        return false;
    }

    /**
     * @param string $uuid
     * @return void
     */
    public static function handleQueuedSend(string $uuid): void {
    }

    /** @return void */
    public static function armAdminContinuation(): void {
    }

    /**
     * @param string $type
     * @param array<string, mixed> $extra
     * @return array<string, mixed> An empty payload: the released callers then send nothing.
     */
    public static function buildPayload(string $type, array $extra = array()): array {
        return array();
    }

    /**
     * @param int $errorCount
     * @return bool Never: nothing was sent.
     */
    public static function sendHeartbeat(int $errorCount): bool {
        return false;
    }

    /** @return bool Never: no crash beacon was reported. */
    public static function drainCrashBeacon(): bool {
        return false;
    }

    /**
     * @param string $type
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public static function buildMinimalPayload(string $type, array $extra = array()): array {
        return array();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FeedbackTransport::class);
}
