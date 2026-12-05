<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The first-line shape of a legacy debug-log entry, which the writer and the feedback reader both recognize.
 *
 * It is a class of its own, not a constant on {@see ABJ_404_Solution_Logging}, because a request that is running while
 * the plugin updates may already hold the previous release's Logging, which has no such constant, and the reader that
 * is loaded afterwards would end that request with "Undefined constant" (PluginUpdateReleasedClassConstantsTest).
 */
final class ABJ_404_Solution_LegacyLogHeader {

    /** Capture the legacy timestamp and severity, skipping the optional timezone label. */
    public const PATTERN = '/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})?)'
        . '(?:[ \t]+[^\s()]+)?[ \t]+\((DEBUG|INFO|WARN|ERROR)\):/';
}
