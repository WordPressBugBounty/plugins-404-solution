<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The stored settings row could not be read (or a confirmed write of one of its keys was not confirmed), so a value
 * that names stored data was not created.
 *
 * Raised by {@see ABJ404_Solution_SettingsBookkeepingWriter::ensure()} instead of answering with a default. An
 * identifier that names stored data (the debug log's file key) is created only when the database confirms none is
 * stored; "the read failed" is not "none is stored", and creating one then would replace the stored identifier.
 * Built through one named constructor per failure code.
 */
final class ABJ404_Solution_StoredSettingsUnreadableException extends RuntimeException {

    /** The database could not be read, or the write of the new value was not confirmed. */
    public const UNAVAILABLE = 'SETTINGS_ROW_UNAVAILABLE';

    /** Every attempt to save the new value lost a race with another request's write to the row. */
    public const CONTENDED = 'SETTINGS_ROW_CONTENDED';

    /** No settings repository is available to ask (degraded boot). */
    public const NO_REPOSITORY = 'SETTINGS_REPOSITORY_MISSING';

    /** @var string */
    private $failureCode;

    /**
     * @param string $failureCode UNAVAILABLE, CONTENDED or NO_REPOSITORY.
     * @param string $message What was being ensured and why it was refused.
     */
    private function __construct(string $failureCode, string $message) {
        parent::__construct($message . ' (' . $failureCode . ')');
        $this->failureCode = $failureCode;
    }

    /** @param string $message What was being ensured and why it was refused. */
    public static function unavailable(string $message): self {
        return new self(self::UNAVAILABLE, $message);
    }

    /** @param string $message What was being ensured and why it was refused. */
    public static function contended(string $message): self {
        return new self(self::CONTENDED, $message);
    }

    /** @param string $message What was being ensured and why it was refused. */
    public static function noRepository(string $message): self {
        return new self(self::NO_REPOSITORY, $message);
    }

    /** @return string One of the class constants. */
    public function getFailureCode(): string {
        return $this->failureCode;
    }

    /** @return string What a person reading the log should do about it. */
    public function getHint(): string {
        return 'Nothing was created or saved. The next request that can read the settings row reuses the value it stores; '
            . 'if this repeats, the database is refusing reads of the options table.';
    }
}
