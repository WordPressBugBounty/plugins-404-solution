<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Takes the stray output an admin AJAX request has buffered out of the way before its JSON response is sent.
 *
 * Every endpoint handler opens an output buffer when its debug context starts (see
 * ABJ404_Solution_AjaxAdminEndpointSupport::startAjaxDebugContext) so a notice or an echo from a foreign callback
 * cannot land in front of the JSON body. This class is the other half: it reads that text (the handler logs it as
 * the "captured output" of a failed request) and closes the buffer levels the request opened, bounded and traced
 * the way the response tail is, because a foreign output handler can make either call slow or refuse to close.
 *
 * The handlers keep calling ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput(), a released
 * public method that forwards here.
 */
final class ABJ404_Solution_AjaxOutputBufferCapture {

    /**
     * Read what the request has printed into its output buffer, then close every buffer level the request opened.
     *
     * Only the innermost level is read; every level above the one recorded as `ob_level_before` when the request's
     * debug context started is discarded, and the levels below it are never touched. A site whose
     * `abj404_should_manage_output_buffer` filter returns false keeps its buffers and gets an empty string.
     *
     * @return string The buffered text, or '' when the filter declined or no buffer is open.
     */
    public static function readAndClear(): string {
        // This filter dispatches foreign WordPress callbacks (named + `all`)
        // before the output buffer is read or drained. On the instrumented
        // table endpoint the dispatch is bracketed and every callback attributed;
        // off it, traceDispatch() is a byte-identical pass-through.
        $shouldManageBuffer = ABJ404_Solution_ResponseControlFilterTracer::traceDispatch(
            'abj404_should_manage_output_buffer',
            static function () {
                return apply_filters('abj404_should_manage_output_buffer', true, array('source' => 'viewUpdater_getAndClearAjaxBufferedOutput'));
            }
        );
        if (!$shouldManageBuffer) {
            return '';
        }

        $checkpointRequestId = class_exists('ABJ404_Solution_AjaxRequestIdScopes')
            ? ABJ404_Solution_AjaxRequestIdScopes::fromGlobalContext()->checkpoint()
            : '';
        $out = ob_get_level() > 0
            ? (string)self::traceOutputBufferOperation($checkpointRequestId, 'ob_read', static fn() => ob_get_contents())
            : '';

        $minLevel = 0;
        if (isset($GLOBALS['abj404_ajax_context']) && is_array($GLOBALS['abj404_ajax_context'])) {
            $minLevel = array_key_exists('ob_level_before', $GLOBALS['abj404_ajax_context'])
                ? intval($GLOBALS['abj404_ajax_context']['ob_level_before']) : 0;
        }
        // Bounded with a stall check, for the same reason as the response tail:
        // each iteration here can cost a checkpoint write, so an unbounded
        // drain over a buffer that refuses to close burns CPU indefinitely.
        ABJ404_Solution_RequestFailureFrame::cleanup('started');
        $drain = ABJ404_Solution_OutputBufferDrain::drainTo($minLevel, static function () use ($checkpointRequestId): void {
            self::traceOutputBufferOperation($checkpointRequestId, 'ob_clear', static fn() => @ob_end_clean());
        });
        ABJ404_Solution_RequestFailureFrame::cleanup($drain['stalled'] || $drain['budget_exhausted'] ? 'failed' : 'complete');

        return $out;
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private static function traceOutputBufferOperation(string $requestId, string $operation, callable $work) {
        return $requestId === '' ? $work() : ABJ404_Solution_AjaxCheckpointLogger::around(
            $requestId, $operation, $work, self::outputBufferCheckpointFields());
    }

    /**
     * Identify the active output-buffer stack before a read or clean call can
     * invoke a foreign handler. Kept free of buffered content so diagnostics
     * cannot expose response data.
     *
     * @return array{ob_level: int, ob_length: int, ob_handlers: array<int, string>}
     */
    private static function outputBufferCheckpointFields(): array {
        $length = ob_get_length();
        $handlers = ob_list_handlers();
        return array(
            'ob_level' => ob_get_level(),
            'ob_length' => is_int($length) ? $length : 0,
            'ob_handlers' => is_array($handlers) ? $handlers : array(),
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AjaxOutputBufferCapture::class);
}
