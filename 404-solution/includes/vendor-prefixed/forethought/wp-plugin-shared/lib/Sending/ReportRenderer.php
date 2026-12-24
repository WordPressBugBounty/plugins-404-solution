<?php
/** Render a report to its exact unsigned JSON body and check that body against the stored hash. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;
use JsonException;
use Throwable;

/** @internal */
final class ReportRenderer
{
    private SendingSection $config;

    /** Render with the configured projector and JSON flags. */
    public function __construct(SendingSection $config)
    {
        $this->config = $config;
    }

    /** @return array{projected: array, json: string} The exact unsigned JSON body. */
    public function preview(Report $report): array
    {
        ['projected' => $projected, 'json' => $json] = $this->render($report);
        return ['projected' => $projected, 'json' => $json];
    }

    /**
     * The JSON to send and the digest to record for it, refusing bytes that differ from a previous attempt's.
     *
     * @return array{json: string, digest: string}
     */
    public function prepare(Report $report, array $record): array
    {
        ['projected' => $projected, 'json' => $json, 'exact' => $exact] = $this->render($report);
        $hash = hash('sha256', $json);
        return ['json' => $json, 'digest' => $this->verifyHash($record, $projected, $hash, $exact)];
    }

    /** @return array{projected: array, json: string, exact: bool} */
    private function render(Report $report): array
    {
        $projector = $this->config->projector;
        $projected = null;
        try {
            if ($projector instanceof JsonBodyProjectorInterface) {
                $json = $projector->projectJson($report);
            } else {
                $projected = $projector->project($report);
                $json = json_encode($projected, $this->config->jsonFlags);
            }
        } catch (Throwable $cause) {
            // Built before the throw because WPCS cannot escape a Throwable argument; its text is escaped (docs/exception-escaping.md).
            $failure = AttemptFailure::error('SENDING_PROJECTION_FAILED', 'projector', 'The report projection failed.', $cause);
            throw $failure;
        }
        if (!is_string($json)) {
            throw new PackageError(
                'SENDING_JSON_INVALID',
                \esc_html('sending.projector.' . json_last_error()),
                'The projected report could not be encoded as JSON.',
                'Check the projector output and configured JSON flags.'
            );
        }
        if ($projected !== null) {
            return ['projected' => $projected, 'json' => $json, 'exact' => false];
        }
        try {
            // The parser counts from one. Allow the encoder's default 512 containers.
            $projected = json_decode($json, true, 513, JSON_THROW_ON_ERROR);
        } catch (JsonException $cause) {
            // Built before the throw because WPCS cannot escape a Throwable argument; its text is escaped (docs/exception-escaping.md).
            $failure = AttemptFailure::error(
                'SENDING_JSON_INVALID',
                \esc_html('projector.' . $cause->getCode()),
                'The projected report could not be decoded as JSON.',
                $cause
            );
            throw $failure;
        }
        if (!is_array($projected) || strncmp(ltrim($json), '{', 1) !== 0) {
            throw AttemptFailure::error('SENDING_JSON_INVALID', 'projector.root', 'The projected JSON body must be an object.');
        }
        return ['projected' => $projected, 'json' => $json, 'exact' => true];
    }

    private function verifyHash(array $record, array $projected, string $hash, bool $exact): string
    {
        $stored = $record['payload_hash'] ?? null;
        if (is_string($stored) && strncmp($stored, 'json:', 5) === 0) {
            if ($stored === 'json:' . $hash) {
                return $stored;
            }
        } elseif ($stored === null || $stored === $hash) {
            return $exact ? 'json:' . $hash : $hash;
        } elseif (!$exact && is_string($stored)
            && array_key_last($projected) === 'payload_hash' && $projected['payload_hash'] === $stored
        ) {
            // Link Rot Repair stored the checksum of the JSON before appending its
            // wire checksum field. Verify that old checksum before recording ours.
            unset($projected['payload_hash']);
            $json = json_encode($projected, $this->config->jsonFlags);
            if (is_string($json) && hash('sha256', $json) === $stored) {
                return $hash;
            }
        }
        throw AttemptFailure::error('SENDING_PAYLOAD_CHANGED', 'projector', 'The projected bytes changed for a previously attempted request.');
    }
}
