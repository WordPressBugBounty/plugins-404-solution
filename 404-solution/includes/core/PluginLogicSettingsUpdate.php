<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../settings/BoundSettingsRead.php';
require_once __DIR__ . '/../settings/SettingsFieldValidator.php';
require_once __DIR__ . '/../view/TableViewOptionsResolver.php';
require_once __DIR__ . '/../policies/SettingsAdminExcludedPagesPolicy.php';
require_once __DIR__ . '/../policies/SettingsBooleanModePolicy.php';
require_once __DIR__ . '/../policies/SettingsNotificationPolicy.php';
require_once __DIR__ . '/../policies/SettingsRedirectPolicy.php';
require_once __DIR__ . '/../policies/SettingsRegexPatternPolicy.php';
require_once __DIR__ . '/../policies/SettingsRetentionPolicy.php';
require_once __DIR__ . '/../policies/SettingsSpellingCachePolicy.php';
require_once __DIR__ . '/../policies/SettingsSuggestionPolicy.php';
require_once __DIR__ . '/../policies/SettingsWordPressPolicy.php';
require_once __DIR__ . '/../repositories/SiteResourceLock.php';

/** Signals a miswired settings persistence dependency. */
class ABJ404_Solution_SettingsPersistenceException extends \RuntimeException {}

/**
 * Settings save workflow: nonce verification, encoded POST decoding,
 * per-section option policy dispatch, persistence, and structured AJAX result
 * assembly.
 *
 * Decomposed during the M201 audit (design-audit-2026-06-04.md).
 */
class ABJ404_Solution_PluginLogicSettingsUpdate {

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_ContentRepositoryInterface */
    private $contentRepo;

    /** @var ABJ404_Solution_TableViewOptionsResolver|null */
    private $tableViewOptionsResolver;

    /** @var ABJ404_Solution_SettingsFieldValidator */
    private $fieldValidator;

    /** @var ABJ404_Solution_SettingsRegexPatternPolicy */
    private $regexPatternPolicy;

    /** @var array<string, object> */
    private $sectionPolicies = array();

    /**
     * @param ABJ404_Solution_Functions $f
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_ContentRepositoryInterface $contentRepo
     * @param ABJ404_Solution_TableViewOptionsResolver|null $tableViewOptionsResolver
     * @param ABJ404_Solution_SettingsFieldValidator|null $fieldValidator
     * @param ABJ404_Solution_SettingsRegexPatternPolicy|null $regexPatternPolicy
     */
    function __construct(
        $f,
        $logger,
        $contentRepo,
        $tableViewOptionsResolver = null,
        $fieldValidator = null,
        $regexPatternPolicy = null
    ) {
        $this->f = $f;
        $this->logger = $logger;
        $this->contentRepo = $contentRepo;
        $this->tableViewOptionsResolver = $tableViewOptionsResolver;
        $this->fieldValidator = $fieldValidator !== null ? $fieldValidator : new ABJ404_Solution_SettingsFieldValidator();
        $this->regexPatternPolicy = $regexPatternPolicy !== null ? $regexPatternPolicy : new ABJ404_Solution_SettingsRegexPatternPolicy();
    }

    /**
     * Resolve the per-page table view options for an admin list-table.
     *
     * @param string $pageBeingViewed
     * @return array<string, mixed>
     */
    function getTableOptions(string $pageBeingViewed): array {
        return $this->tableViewOptionsResolver()->resolve($pageBeingViewed);
    }

    /**
     * @param array<mixed, mixed> $postData
     * @param bool $restoreNewlines
     * @return array<string, mixed>
     */
    function sanitizePostData(array $postData, bool $restoreNewlines = false): array {
        $newData = array();
        foreach ($postData as $key => $value) {
            $key = wp_kses_post($key);
            if (is_array($value)) {
                $newData[$key] = $this->sanitizePostData($value, $restoreNewlines);
            } else {
                if ($value === null) {
                    $newData[$key] = '';
                } else {
                    $valueStr = is_string($value) ? $value : (is_scalar($value) ? (string)$value : '');
                    $newData[$key] = wp_kses_post($valueStr);
                    $newData[$key] = esc_sql($newData[$key]);
                    if ($restoreNewlines) {
                        $newData[$key] = str_replace('\n', "\n", $newData[$key]);
                    }
                }
            }
        }
        return $newData;
    }

    /** Remove non a-zA-Z0-9 or _ characters.
     * @param string $str
     * @return string
     */
    function sanitizeForSQL($str) {
        if ($str == null || $str == '') {
            return '';
        }
        $result = preg_replace('/[^\w_]/', '', $str);
        return is_string($result) ? $result : $str;
    }

    /**
     * Save the settings form.
     *
     * @param array<mixed, mixed> $postData The decoded form payload of a request whose nonce and capability the
     *        AJAX gate already verified. It is a plain argument: nothing here reads or rewrites a superglobal.
     * @return array<string, mixed>
     */
    function updateOptionsFromPayload(array $postData) {
        if (array_key_exists('deleteDebugFile', $postData) && $postData['deleteDebugFile'] == true) {
            $returnData = $this->baseSettingsUpdateData();
            $returnData['error'] = '';
            $returnData['message'] = ABJ404_Solution_DebugFileDeletion::run($this->logger);
            return $this->successResult($returnData);
        }

        $repository = ABJ404_Solution_ServiceLocator::get('options_repository');
        $checkedWriter = is_callable(array($repository, 'getRawSettingsSnapshot'))
            && is_callable(array($repository, 'updateOptionsChecked'));
        if (!$checkedWriter) {
            return $this->settingsRequestFailure(503,
                __('Settings could not be saved because the checked storage writer is unavailable. Reload this page and try again.', '404-solution') . ' [ABJ404_SETTINGS_WRITER_UNAVAILABLE]');
        }
        $busy = $this->settingsRequestFailure(409,
            __('Settings could not be saved because another update is in progress. Reload this page and try again.', '404-solution') . ' [ABJ404_SETTINGS_WRITE_BUSY]');
        $saved = ABJ404_Solution_SiteResourceLockHold::run(new ABJ404_Solution_SiteResourceLock('initialization'),
            function (ABJ404_Solution_SiteResourceLock $lock) use ($repository, $postData): array {
                try {
                    // The form base is bound to the exact raw row which produced it, so the checked write below
                    // refuses if another save lands in between.
                    $bound = ABJ404_Solution_BoundSettingsRead::read($repository, fn(): array => $this->loadCurrentOptions());
                    if ($bound === null) {
                        throw new ABJ404_Solution_SettingsPersistenceException(
                            'Settings changed while establishing the form write authority.');
                    }
                    $options = $bound['options'];
                    $expected = $bound['expected'];
                    $optionsBefore = $options;
                    $message = $this->applySettingsSections($options, $postData);
                    $this->persistOptions($options, $expected, $lock);
                    return array(
                        'failure' => null,
                        'message' => $message,
                        'stale' => $this->spellingCachePolicy()->changedInputs($optionsBefore, $options),
                    );
                } catch (Throwable $e) {
                    $this->logger->warn('Settings persistence refused: ' . $e->getMessage());
                    return array('failure' => $this->settingsRequestFailure(409,
                        __('Settings could not be saved. Reload this page and try again.', '404-solution') . ' [ABJ404_SETTINGS_SAVE_REFUSED]'));
                }
            },
            static function () use ($busy): array {
                return array('failure' => $busy);
            }
        );
        if ($saved['failure'] !== null) {
            return $saved['failure'];
        }
        $message = $saved['message'];
        $staleCacheInputs = $saved['stale'];

        // Only now are the new values the stored ones, so a request that rebuilds the cache from here on
        // reads them; clearing before the write let a request in between refill it from the old settings.
        if (!empty($staleCacheInputs)) {
            $this->logger->debugMessage(__CLASS__ . "/" . __FUNCTION__ .
                ": Truncating the spelling cache because these settings changed: " . implode(', ', $staleCacheInputs));
            $this->contentRepo->deleteSpellingCache();
        }

        $this->syncDigestScheduleAfterStore($postData);

        return $this->successResult($this->settingsSaveData($message));
    }

    /**
     * Point the digest cron at the newly stored frequency. The settings are already saved at this point, so a
     * scheduler failure is logged and does not turn the save into an error; the daily maintenance run still
     * sends due digests.
     *
     * @param array<mixed, mixed> $postData
     * @return void
     */
    private function syncDigestScheduleAfterStore(array $postData): void {
        try {
            $this->notificationPolicy()->syncDigestScheduleAfterStore($postData);
        } catch (Throwable $e) {
            $this->logger->warn('Settings were saved but the digest schedule could not be updated ('
                . get_class($e) . '): ' . $e->getMessage());
        }
    }

    /**
     * @param int $status
     * @param string $message
     * @return array<string, mixed>
     */
    private function settingsRequestFailure(int $status, string $message): array {
        return array(
            'success' => false,
            'status' => $status,
            'message' => $message,
        );
    }

    /** @return array<string, mixed> */
    private function loadCurrentOptions(): array {
        $repository = ABJ404_Solution_ServiceLocator::get('options_repository');
        if (!is_callable(array($repository, 'getOptions'))) {
            throw new ABJ404_Solution_SettingsPersistenceException('Options repository cannot load settings options.');
        }
        $options = call_user_func(array($repository, 'getOptions'));
        return is_array($options) ? $options : array();
    }

    /**
     * Persist the validated options, then refresh the permalink cache.
     *
     * @param array<string, mixed> $options
     * @param array{status:string,value:string}|null $expected
     * @param ABJ404_Solution_SiteResourceLock|null $lock
     * @return array<string, mixed>
     */
    private function persistOptions(array $options, ?array $expected = null,
        ?ABJ404_Solution_SiteResourceLock $lock = null): array {
        $excludedPages = isset($options['excludePages[]']) ? $options['excludePages[]'] : '';

        // The native writer binds the serialized row. Field policies own validation, and this pass keeps
        // the existing scalar storage types without changing the text, including legacy entity spellings.
        $newOptions = $options;
        array_walk_recursive($newOptions, static function (&$value): void {
            $value = is_scalar($value) ? (string)$value : '';
        });

        $excludedPages = ($excludedPages == null || !is_scalar($excludedPages)) ? '' : trim((string)$excludedPages);
        $excludedPages = preg_replace('/[^\[\",\]a-zA-Z\d\|\\\\ ]/', '', $excludedPages);
        $newOptions['excludePages[]'] = is_string($excludedPages) ? $excludedPages : '';

        $repository = ABJ404_Solution_ServiceLocator::get('options_repository');
        if (!is_callable(array($repository, 'updateOptionsChecked'))) {
            throw new ABJ404_Solution_SettingsPersistenceException('Checked options repository cannot persist settings options.');
        }
        if ($expected === null || $lock === null) {
            throw new ABJ404_Solution_SettingsPersistenceException('Checked settings write lacked its lock or raw snapshot.');
        }
        $saved = call_user_func(array($repository, 'updateOptionsChecked'), $newOptions, $expected, $lock);
        if ($saved !== true) {
            throw new ABJ404_Solution_SettingsPersistenceException(
                'The settings row or selected destination changed before the save completed.');
        }

        $permalinkCache = ABJ404_Solution_ServiceLocator::get('permalink_cache');
        if (!is_callable(array($permalinkCache, 'updatePermalinkCache'))) {
            throw new ABJ404_Solution_SettingsPersistenceException('Permalink cache cannot refresh after settings save.');
        }
        call_user_func(array($permalinkCache, 'updatePermalinkCache'), 2);

        return $newOptions;
    }

    /**
     * @param string $errorMessage Concatenated translated validation messages.
     * @return array<string, mixed>
     */
    private function settingsSaveData(string $errorMessage): array {
        $returnData = $this->baseSettingsUpdateData();
        $returnData['error'] = $errorMessage;
        if ($errorMessage === "") {
            $returnData['message'] = __('Options Saved Successfully!', '404-solution');
        } else {
            $returnData['message'] = __('Some options were not saved successfully.', '404-solution') .
                '		' . $errorMessage;
        }
        return $returnData;
    }

    /** @return array<string, mixed> */
    private function baseSettingsUpdateData(): array {
        return array(
            'newURL' => admin_url() . "options-general.php?page=" . ABJ404_PP . '&subpage=abj404_options',
            // Proves the message the page posts back to itself (AdminActionNonce::postedMessage()).
            'messageNonce' => wp_create_nonce(ABJ404_Solution_AdminActionNonce::MESSAGE_ACTION),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function successResult(array $data): array {
        return array(
            'success' => true,
            'status' => 200,
            'data' => $data,
        );
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $postData
     */
    private function applySettingsSections(array &$options, array $postData): string {
        $message = "";
        $message .= $this->redirectPolicy()->apply($options, $postData);
        $message .= $this->updateWordPressSettings($options, $postData);
        $message .= $this->notificationPolicy()->apply($options, $postData);
        $message .= $this->updateDeletionSettings($options, $postData);
        $message .= $this->updateSuggestionSettings($options, $postData);
        $message .= $this->updateBooleanToggles($options, $postData);
        $message .= $this->suggestionPolicy()->applyTemplateOptions($options, $postData);
        $message .= $this->regexPatternPolicy->apply($options, $postData);
        $message .= $this->adminExcludedPagesPolicy()->applyAdminUsers($options, $postData);
        $message .= $this->updateExcludedPages($options, $postData);
        return $message;
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $postData @return string */
    public function updateWordPressSettings(array &$options, array $postData): string {
        return $this->wordPressPolicy()->apply($options, $postData);
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $postData @return string */
    public function updateDeletionSettings(array &$options, array $postData): string {
        return $this->retentionPolicy()->apply($options, $postData);
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $postData @return string */
    public function updateSuggestionSettings(array &$options, array $postData): string {
        return $this->suggestionPolicy()->applyScoringOptions($options, $postData);
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $postData @return string */
    public function updateBooleanToggles(array &$options, array $postData): string {
        return $this->booleanModePolicy()->apply($options, $postData, $this->savedFromSimpleForm());
    }

    /**
     * Whether the form being saved is the simple one. The simple form renders only a few of the settings, so
     * a setting it never showed is absent from its payload and must be left as it is, not treated as cleared.
     * The mode is the saving user's stored preference, the same one that chose which form they were shown.
     */
    private function savedFromSimpleForm(): bool {
        $preference = ABJ404_Solution_ServiceLocator::get('settings_mode_preference');
        return is_callable(array($preference, 'getMode'))
            && (string)call_user_func(array($preference, 'getMode')) === 'simple';
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $postData @return string */
    private function updateExcludedPages(array &$options, array $postData): string {
        if ($this->savedFromSimpleForm()) {
            return "";
        }
        return $this->adminExcludedPagesPolicy()->applyExcludedPages($options, $postData);
    }

    /** @return ABJ404_Solution_TableViewOptionsResolver */
    private function tableViewOptionsResolver(): ABJ404_Solution_TableViewOptionsResolver {
        if ($this->tableViewOptionsResolver === null) {
            $self = $this;
            $this->tableViewOptionsResolver = new ABJ404_Solution_TableViewOptionsResolver(
                function (array $tableOptions) use ($self) {
                    return $self->sanitizePostData($tableOptions);
                }
            );
        }
        return $this->tableViewOptionsResolver;
    }

    /** @return ABJ404_Solution_SettingsRedirectPolicy */
    private function redirectPolicy(): ABJ404_Solution_SettingsRedirectPolicy {
        return $this->policy('redirect', ABJ404_Solution_SettingsRedirectPolicy::class, function () {
            return new ABJ404_Solution_SettingsRedirectPolicy();
        });
    }

    /** @return ABJ404_Solution_SettingsWordPressPolicy */
    private function wordPressPolicy(): ABJ404_Solution_SettingsWordPressPolicy {
        return $this->policy('wordpress', ABJ404_Solution_SettingsWordPressPolicy::class, function () {
            return new ABJ404_Solution_SettingsWordPressPolicy();
        });
    }

    /** @return ABJ404_Solution_SettingsNotificationPolicy */
    private function notificationPolicy(): ABJ404_Solution_SettingsNotificationPolicy {
        return $this->policy('notification', ABJ404_Solution_SettingsNotificationPolicy::class, function () {
            return new ABJ404_Solution_SettingsNotificationPolicy($this->logger);
        });
    }

    /** @return ABJ404_Solution_SettingsRetentionPolicy */
    private function retentionPolicy(): ABJ404_Solution_SettingsRetentionPolicy {
        return $this->policy('retention', ABJ404_Solution_SettingsRetentionPolicy::class, function () {
            return new ABJ404_Solution_SettingsRetentionPolicy($this->fieldValidator);
        });
    }

    /** @return ABJ404_Solution_SettingsSuggestionPolicy */
    private function suggestionPolicy(): ABJ404_Solution_SettingsSuggestionPolicy {
        return $this->policy('suggestion', ABJ404_Solution_SettingsSuggestionPolicy::class, function () {
            // The policy needs nothing. 4.4.2's class took a logger and a content repository and requires both, and a
            // request that began on 4.4.2 holds that class, so it is handed as many as it declares. Delete with 4.4.2
            // update support: this becomes a plain `new`.
            $held = new ReflectionClass(ABJ404_Solution_SettingsSuggestionPolicy::class);
            $constructor = $held->getConstructor();
            $declared = $constructor === null ? 0 : $constructor->getNumberOfParameters();
            return $held->newInstanceArgs(array_slice(array($this->logger, $this->contentRepo), 0, $declared));
        });
    }

    /** @return ABJ404_Solution_SettingsBooleanModePolicy */
    private function booleanModePolicy(): ABJ404_Solution_SettingsBooleanModePolicy {
        return $this->policy('booleanMode', ABJ404_Solution_SettingsBooleanModePolicy::class, function () {
            return new ABJ404_Solution_SettingsBooleanModePolicy();
        });
    }

    /** @return ABJ404_Solution_SettingsAdminExcludedPagesPolicy */
    private function adminExcludedPagesPolicy(): ABJ404_Solution_SettingsAdminExcludedPagesPolicy {
        return $this->policy('adminExcludedPages', ABJ404_Solution_SettingsAdminExcludedPagesPolicy::class, function () {
            return new ABJ404_Solution_SettingsAdminExcludedPagesPolicy($this->f, $this->logger);
        });
    }

    /** @return ABJ404_Solution_SettingsSpellingCachePolicy */
    private function spellingCachePolicy(): ABJ404_Solution_SettingsSpellingCachePolicy {
        return $this->policy('spellingCache', ABJ404_Solution_SettingsSpellingCachePolicy::class, function () {
            return new ABJ404_Solution_SettingsSpellingCachePolicy();
        });
    }

    /**
     * @template T of object
     * @param class-string<T> $className
     * @param callable(): T $factory
     * @return T
     */
    private function policy(string $name, string $className, callable $factory) {
        if (!isset($this->sectionPolicies[$name]) || !$this->sectionPolicies[$name] instanceof $className) {
            $this->sectionPolicies[$name] = $factory();
        }
        return $this->sectionPolicies[$name];
    }

    /**
     * Upgrade-only: 4.4.2's settings AJAX handler, still in memory during an update, calls this. Saving from half-old
     * code is not safe, so the admin is told to reload and save again. Delete with 4.4.2 update support.
     *
     * @return array<string, mixed>
     */
    public function updateOptionsFromPOST(): array {
        return array('success' => false, 'status' => 409,
            'message' => __('Settings could not be saved because another update is in progress. Reload this page and try again.', '404-solution') . ' [ABJ404_SETTINGS_WRITE_BUSY]');
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(
        ABJ404_Solution_SettingsPersistenceException::class,
        ABJ404_Solution_PluginLogicSettingsUpdate::class
    );
}
