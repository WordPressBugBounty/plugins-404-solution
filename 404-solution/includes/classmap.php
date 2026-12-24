<?php

if (!defined('ABSPATH')) {
    exit;
}

// Deterministic classmap, so the autoloader never has to glob() at runtime.
//
// Stored as "which classes live in which includes/ subdirectory" rather than
// as one path per class, because that is what the data actually is: all but a
// handful of the entries are the same sentence repeated -- class
// ABJ404_Solution_Foo lives in includes/<dir>/Foo.php. (No counts here on
// purpose: every new class would make them stale.) Writing that convention once, and listing
// only the handful of classes that break it, is what keeps this file
// navigable (and under the project's file-size limit) as the plugin grows.
//
// Adding a class: put its short name (no ABJ404_Solution_ prefix) in the list
// for the directory that holds it. A class whose FILE is not named after it --
// several classes sharing one file, or a file renamed without its class --
// goes in $abj404ClassFileExceptions instead.
// Every class declared under includes/ is in this map, mapped to the file that
// declares it (ClassLoadingReachabilityTest enforces it), so no caller ever has
// to remember a require_once for a collaborator to be loadable.
//
// Grepping: search the short name (`grep -rn "SpellChecker" includes/classmap.php`).

$abj404Base = dirname(__DIR__) . DIRECTORY_SEPARATOR;

/**
 * Class short names by the includes/ subdirectory that holds them.
 * Each resolves to includes/<directory>/<ShortName>.php.
 *
 * @var array<string, array<int, string>> $abj404ClassesByDirectory
 */
$abj404ClassesByDirectory = array(
    // Includes the admin action handlers (strategy/registry pattern for
    // handlePluginAction dispatch).
    'admin' => array(
        'AdminAssetEnqueuer', 'SetupWizardPresenter', 'RedirectsTableColumns',
        'RedirectDestinationWarningPolicy', 'RedirectDestinationWarningContext',
        'RedirectDestinationLinkResolver', 'RedirectRowActionsPresenter', 'RedirectRowPresenter',
        'RedirectAddModalPresenter', 'RedirectsTablePagePresenter', 'AdminActionsDependencies',
        'AdminThemeManager', 'AdminRuntimeErrorNotice', 'AdminPageUrlBuilder',
        'AdminLogsPageShell', 'AdminLogsTable', 'AdminPaginationLinks', 'AdminStatusFilterTabs',
        'AdminTableColumnHeaders', 'AdminTraceLabels',
    ),
    'admin/actions' => array(
        'AdminActionHandlerInterface', 'AdminActionNonce', 'AdminFormVerificationNotice', 'AdminActionRegistry',
        'UpdateOptionsHandler', 'DebugFileDeletion',
        'AddRedirectHandler', 'DeleteRedirectActionHandler', 'StatusLinkActionHandler',
        'TrashEmptier', 'LegacyImportActionHandler', 'EmptyRedirectTrashHandler',
        'EmptyCapturedTrashHandler', 'EmptyTrashMessage', 'PurgeRedirectsHandler', 'RunMaintenanceHandler',
        'RebuildNgramCacheHandler', 'ClearSpellingCacheHandler', 'SaveGscSettingsHandler',
        'ImportFromPluginHandler', 'UndoRegexAutoPromoteHandler', 'BulkActionHandler',
        'TrashLinkActionHandler', 'EditRedirectHandler', 'RedirectFormResolver',
    ),
    'ajax' => array(
        'AjaxSecurityGate', 'AjaxRequestContractEnforcementPolicy',
        'AjaxRequestContractSchemaRepository', 'AjaxRequestContractSchemaValidator',
        'AjaxRequestContractValidator', 'AjaxRequestFields', 'AjaxUpdateWindow', 'AjaxFailureLogger', 'AjaxFailureDetailsBuilder',
        'Ajax_CrossPluginImporter', 'Ajax_Php', 'Ajax_UpdateOptions', 'Ajax_RunLazyBackfill',
        'Ajax_LoadGscSection', 'Ajax_ViewLogs', 'Ajax_RedirectDestinationAutocomplete',
        'Ajax_TrendData', 'Ajax_SettingsModeToggle', 'Ajax_RestoreDefaults', 'Ajax_PrivacyExport',
        'Ajax_PrivacyDelete', 'Ajax_SupportRequest', 'Ajax_SupportRequestPreview',
        'Ajax_SuggestionPolling', 'Ajax_SuggestionCompute', 'Ajax_TrashLink',
        'Ajax_EngineProfiles', 'AjaxAdminEndpointRegistrar',
        'AjaxClientReportBeaconResponder', 'PluginAjaxActions',
        'AjaxAdminEndpointSupport', 'AjaxOutputBufferCapture', 'AjaxResponseEmitter', 'Ajax_GetPaginationLinks',
        'AdminTableResponseParts', 'MeasuredTableResponseSize',
        'JsonResponseEncoder', 'EncodedJsonResponse', 'JsonResponseHead', 'AjaxErrorEnvelope', 'AjaxRequestIdScopes',
        'ResponseCompressionSuppression',
        'Ajax_RefreshStatsDashboard', 'Ajax_RefreshHealthBar', 'Ajax_RefreshAdminNonces',
        'Ajax_CanaryLadder', 'AjaxCanaryStepRunner', 'CanarySizeTarget',
        'Ajax_UninstallPrefs',
    ),
    'bootstrap' => array(
        'CoreServiceRegistration', 'DataServiceRegistration', 'DomainServiceRegistration',
        'MatchingEngineServiceRegistration', 'Abj404ServiceRegistrationContract',
        'RuntimeServiceRegistration', 'LegacyInstanceResolver', 'ServiceLocator',
    ),
    'core' => array(
        'GuardedHooks', 'BackgroundLockNames',
        'PluginLogicAdminActions', 'PluginLogicImportExport', 'PluginLogicLifecycle', 'SharedRuntime', 'SharedLocks', 'NetworkLockScope',
        'PluginLogicPageOrdering', 'PluginLogicSettingsUpdate', 'PluginLogicUrlNormalization',
        'PluginLogicDefaults', 'InternalLinkScanner', 'LockOwnerStore', 'ExclusiveOptionRow', 'ReleasedLockFile', 'ReleasedLockRecord', 'OptionsTableLocator',
        'LeakedLockReclaimer', 'DatabaseMetadataLockWaitGuard', 'DatabaseDriverCall', 'DatabaseDriverCallFallback',
        'PluginLogicVersionUpgrader', 'PluginLogicOptionsResolver',
        'FileSystemService', 'FallbackStateDirectory', 'UploadsDirectory', 'LegacyFileLocations', 'LegacyDiagnosticTransfer',
        'LegacyStorageLayout', 'LegacyFilesystem', 'LegacyFallbackTransfer', 'Functions', 'TemplateRenderer',
        'RegexHelper', 'RegexHelperMb', 'RegexHelperPreg',
        'PermalinkResolver', 'UrlEncoder', 'Sanitizer', 'QueryStringHelper', 'DestinationUrlSuffix', 'PostRef', 'UserRef',
        'SiteRef', 'PluginLogic', 'PluginLogicInterface', 'Privacy', 'ServiceContainer', 'Clock',
        'TransientStore', 'ExpiringKeyStore', 'OneShotNoticeStore', 'ResponseDetach', 'RequestKind', 'BootCapture', 'RuntimePresence', 'BootResourceSnapshot', 'ErrorHandler',
        'ProcessIdentity', 'PageCacheAdapter',
        'SiteTimezone', 'SiteLocalTimestamp', 'PluginReleaseChannel', 'SetupWizard', 'SynchronizationUtils', 'Timer',
        'WordPressHookRegistrar', 'WordPress_Connector', 'WordPressConnectorDependencies',
        'ReviewFeedback', 'RebuildHealthState', 'DeferredTranslation',
        'HostFilesystemCall', 'StoredSettingsReconciler', 'SettingsRowNormalizer',
        'PcntlSignalAdapter',
    ),
    'database' => array(
        'DatabaseColumnIntersection',
        'DatabaseMetadataReader', 'DatabaseRuntimeState', 'DatabaseCoreInterface', 'DatabaseCore',
        'DatabaseTableNameResolver', 'DatabaseTableCharacterSetChange',
        'DatabaseConnectionManager', 'DatabaseErrorClassifier', 'DatabaseInfrastructureErrorTaxonomy',
        'DatabaseCollationHelper', 'DatabaseComparisonCollation', 'DatabaseEngineProfile', 'PluginTableCollationPolicy', 'CharacterSetCatalog', 'DatabaseRepairPolicy', 'MissingTableRepairFailureReporter', 'MissingTableRepairTrigger',
        'DatabaseQueryRecoveryPolicy', 'DatabaseQueryTimeoutManager', 'DatabaseSqlErrorReporter', 'StatementTimeout', 'StatementTimeoutText',
        'StatementTextCharsetCheck',
        'DatabaseNoticeRecoveryPolicy',
        'DatabaseQueryInterface', 'DatabaseTableMetadataInterface',
        'DatabaseQueryBuilderInterface', 'DatabaseErrorRecoveryInterface', 'SqlFragmentTemplate',
        'DatabaseRuntimeStateInterface', 'DatabaseNoticeStateHolder', 'DataAccessDependencies', 'DataAccess',
        'TableIndexDefinitions', 'IndexRepairPlanner', 'TableIndexWriter', 'TableReadinessGate', 'ShowIndexRowReader', 'TableStorageRepository',
        'CreateTableIndexParser', 'CreateTableColumnParser', 'CreateTableOptionsParser',
        'IndexDefinitionComparator', 'RetiredColumns', 'SchemaHighWaterMark', 'OptionRowCompareAndSwap', 'StoredValueMatch',
        'DatabaseMutationFailedException', 'MutationFailure', 'DatabaseQueryTimeoutException', 'DatabaseQueryContentionException', 'StatementPreparationException', 'CleanupQuerySession',
        'DatabaseConnectivityErrorTaxonomy', 'DatabaseErrorTableInspector',
        'DatabaseHostStateErrorTaxonomy', 'DatabasePrefixDiagnostics', 'DatabaseQueryDiagnostics',
        'DatabaseQueryExecutor', 'DatabaseQueryServices', 'DatabaseRecoveryServices',
        'DatabaseMaintenanceBatchSizer', 'BoundedWriteSweep',
        'DatabaseSchemaErrorTaxonomy', 'DatabaseTableRepairer', 'DatabaseTransactionExecutor',
        'DatabaseTransactionConnection', 'DatabaseStatementGroupTransaction',
        'DatabaseWpdbResultHarvester', 'DatabaseMutationReceipt', 'DatabaseReadResultValidator', 'DatabaseMutationResultValidator',
    ),
    'database/upgrades' => array(
        'LegacyLogsTableMigration',
        'ColumnCollationDriftDetector',
        'MinLogIdBackfillStateStore',
        'DatabaseUpgradeCoordinator', 'DatabaseUpgradeComponent',
        'DatabaseUpgradeComponentRegistry', 'DatabaseUpgradeRuntimeState',
        'DatabaseUpgradeIndexes', 'DatabaseUpgradeEngineNormalization',
        'DatabaseUpgradeCollationDrift', 'DatabaseUpgradeSelfHeal',
        'DatabaseUpgradeAddedColumnBackfill',
        'DatabaseUpgradeCanonicalUrlBackfill', 'DatabaseUpgradeRedirectsDenormBackfill',
        'DatabaseUpgradeRedirectsSortKeyBackfill', 'DatabaseUpgradeRedirectsDenormReconcile',
        'DatabaseUpgradeDailyMaintenance', 'DatabaseUpgradeLegacyReports', 'DatabaseUpgradeNGram',
        'DatabaseUpgradeNGramCacheInitializer', 'DatabaseUpgradePluginUpdate',
        'DatabaseUpgradeRelativePathMigration',
        'DatabaseUpgradeTableRepair', 'DatabaseUpgradeDropStagedViewTables',
        'DatabaseUpgradeOrphanAdoption', 'DatabaseUpgradeMultiSite', 'DatabaseUpgradeSchemaDiff',
        'DatabaseUpgradeBootstrap', 'DatabaseTableLowercaseRenamer', 'DatabaseTableDdlExecutor', 'PluginTableCollationConverter',
        'DatabaseUpgradesDependencies', 'DatabaseUpgradesEtc', 'QueuedCollationRepair',
        'LogsTableMetadataRefresh',
    ),
    'diagnostics' => array(
        'HeartbeatFailureCounts', 'HeartbeatWindowAggregate', 'SharedCapture', 'LinkFailureEvidence',
        'AjaxFailureReporter', 'RequestFailureFrame',
        'CrashBeacon', 'CrashBeaconStore', 'CrashBeaconReporter', 'AjaxRequestTrace',
        'AjaxTeardownRecorder', 'CanonicalRedirectHookCensus', 'CanonicalHookCensusStore', 'HookCallbackRoster',
        'AjaxCheckpointLogger', 'AjaxCheckpointBoundaryWriter', 'AjaxFrequentCheckpointWriter',
        'CheckpointRecordFactory', 'CheckpointIntentStore', 'CheckpointIntentCorrelation',
        'DurableOperationRecorder',
        'ActiveOperationBreadcrumbs', 'ActiveOperationBreadcrumbReader', 'ActiveOperationBreadcrumbState', 'ActiveOperationBoundaryManifest',
        'CheckpointJournalWriter',
        'CheckpointJournalReader', 'EncodedTableResponseSize', 'RequiredCheckpointEvidence', 'RequiredCheckpointEvidenceBudget', 'RequiredCheckpointIdentityEvidence', 'RequiredEvidenceRetention',
        'CanaryLadderVerdicts', 'CanaryLadderStep', 'CanaryLadderInterpretation',
        'MalformedCheckpointEvidence',
        'DecisiveRecordManifest',
        'DecisiveRecordAuthorizationFamilies',
        'DecisiveRecordRenderFamilies',
        'DecisiveRecordRenderOptionIoFamilies',
        'DecisiveRecordStatusCountFamilies',
        'DecisiveRecordQueryFilterFamilies',
        'DecisiveRecordShutdownFamilies',
        'DecisiveRecordFailureFamilies',
        'AjaxRequestLedger', 'AjaxDiagnosticRequestPolicy', 'DetachAbExperiment',
        'DetachAbScope', 'DetachAbAttemptCounter',
        'AuthorizationLogTracer', 'PostAuthorizationFailureTracer',
        'TableRenderTranslationTracer', 'DiagnosticInternalHookObserver',
        'HookInstrumentationRegistration', 'HookInstrumentationRegistry',
        'DiagnosticAppendStream', 'DiagnosticSinkIdentity',
        'HookRegistryInspectionLedger', 'DiagnosticDirectoryResolver',
        'RenderOptionIoTracer',
        'RenderOptionIoOperationJournal',
        'DatabaseQueryPreflightTracer',
        'DatabaseQueryRecoveryTracer',
        'DatabaseQueryFilterTracer',
        'DetachAbResolutionTracer',
        'AjaxQueryTimeline', 'AjaxRowLoopProgress', 'CacheMetricsProbeTracer',
        'RateLimitOperationTracer', 'CacheOperationTraceSink',
        'HookCallbackIdentity', 'HookInstrumentationLifecycleTracer', 'HookCallbackInstrumenter',
        'OptionPersistenceTracer', 'RowRenderOperationTracer',
        'TableRendererPreludeTracer', 'TemplateFileReadTracer', 'RoutineLogTracer',
        'SortReadinessTracer', 'StatusCountOperationJournal', 'StatusCountsForegroundTracer',
        'ResponseControlFilterTracer',
        'ShutdownCallbackTracer',
        'InstrumentedObjectCache',
        'AjaxTraceJournal', 'AjaxTraceJournalReader', 'AjaxStageDiagnostics',
        'ShutdownEnvironmentInventory', 'ShutdownTeardownBracket', 'DiagnosticJournalExcerpt',
        'DiagnosticJournalFileSelector',
        'DiagnosticClientVerdict', 'DiagnosticCollectionManifest', 'DiagnosticCollectionManifestRenderer', 'DiagnosticDirectoryProbe',
        'DiagnosticEvidencePriority', 'DiagnosticEvidenceBudget', 'DiagnosticEvidenceGrant','DetachAbEvidence', 'CanaryReceiptEvidence',
        'FailingSessionEvidence',
        'DiagnosticRequestGroup', 'DiagnosticFailureClassification',
        'HostFilesystemPressureProbe', 'HostPressureSampler', 'HostProcfsPressureProbe', 'HostServerCounterProbe',
        'SameSiteRequestCensus', 'SameSiteCensusReading', 'SameSiteCensusReaper', 'SameSiteCensusHandoff', 'SameSiteRequestRegistry', 'SameSiteRequestRowCodec', 'RequestTimelinePromoter',
        'StrandedRequestLedger', 'StrandedRequestLedgerEntries', 'Utf8SafeRecord', 'CpuUsage',
        'RequestPhaseTimeline', 'LifecycleHookStamps', 'RequestTimeRecorder', 'HookTickLayout', 'CodeOwnerResolver', 'TimeLimitBreakdown', 'TimeLimitRecord', 'TimeLimitEvidence', 'TimeLimitReportRenderer', 'TimeLimitFatalStore', 'TimeLimitFatalReporter', 'TimeLimitRecoveryEmail', 'TimeLimitFatalRecorder', 'TimeLimitReportView', 'TimeLimitAdminReport',
        'RequestEnvironmentFingerprint', 'ClientBuildFingerprint', 'DiagnosticModuleManifest',
        'OpcacheGenerationProbe', 'BootWaypointRecorder',
        'ClientTransportReport', 'DrainedTelemetryBuffer', 'ConcurrentControlReceipt', 'PayloadShapeFingerprint', 'AjaxCanaryPayloadFactory',
        'AjaxCanaryStreamFlush',
        'DetachAbAttempt', 'DetachAbVerdict', 'ResponseBodyRewriteVerdict', 'ResponseBodyDeliveryEvidence',
        'DeliveredTableResponseSize', 'MeasuredBodyBytes', 'BodyDeliveryObservations',
        'AjaxCanaryReceiptParser', 'DebugLogFileStore', 'DebugLogReader', 'LogFallbackStore',
        'DebugLogSupportExcerpt',
        'ToolsDiagnostics',
        'DecisiveRecordContractEvaluator', 'DecisiveRecordDiscriminatorContract',
        'QueryBudgetInstrumentation',
        'DebugLogArchiveBuilder', 'DebugLogEntryFormat', 'DeveloperLogMailer',
    ),
    'engine' => array(
        'ArchiveFallbackEngine', 'CategoryTagMatchingEngine', 'ContentMatchingEngine',
        'SlugMatchingEngine', 'OldPermalinkStructureEngine', 'UrlFixEngine',
        'SpellingMatchingEngine', 'TitleMatchingEngine', 'SlugKeywordScorer',
    ),
    'feedback' => array(
        'FeedbackDatabaseIdentity', 'FeedbackDiagnosticsCollector', 'FeedbackEnvironmentExtras',
        'FeedbackPluginSettingsSnapshot',
        'MysqlServerStateProbe', 'PluginSchemaMetadataProbe', 'RollupFreshnessProbe', 'MaintenanceStatusProbe',
        'FeedbackEnvironmentExtras_HostProbes',
        'FeedbackEnvironmentExtras_PlatformFingerprint',
        'FeedbackEnvironmentExtras_CacheFingerprint',
        'FeedbackEnvironmentExtras_DebugLogSignatures', 'SignaturePathRedaction', 'FeedbackSiteSummary', 'FeedbackSiteTokenStore',
        'SupportLogExcerpt', 'SupportEvidenceExcerpt', 'DiagnosticChannelEvidence', 'CanaryReceiptSupportSection',
        'FailingSessionSupportSection', 'StrandedRequestSupportSection',
        'DetachAbVerdictSupportSection', 'CanonicalSuppressionSupportSection',
        'FeedbackDsrClient', 'FeedbackEndpointPolicy', 'FeedbackHeartbeat', 'FeedbackReceiptDiagnostics', 'FeedbackReportError',
        'FeedbackRuntimeEnvironment', 'FeedbackWordPressInventory', 'SupportRequestButton',
        'FeedbackSubmitter', 'PayloadSchema', 'ReportPayloadJsonSchemaValidator',
        'ErrorEmailDedupeState', 'PiiRedactor', 'RequestCredentialRedactor',
        'BearerGzipSigner', 'DebugLogEvidenceBudget', 'FeedbackDeliveryOutcome', 'FeedbackEmailFallback',
        'FeedbackPayloadProjector', 'SurveyProjector', 'SurveyRecordCodec',
        'FeedbackPayloadBuilder', 'FeedbackPayloadSchemaGuard', 'FeedbackTransportLog', 'LegacyLogLine', 'LegacyLogProjection',
        'LegacyEnvelopeAdoption', 'SiteBearerToken', 'SiteIdentityHooks',
        'ErrorEmailBodyFormatter', 'FeedbackTransport',
    ),
    'frontend' => array(
        'FrontendRequestPipeline', 'FrontendPipelineDependencies', 'FrontendPipelineOverrides', 'FrontendLegacyAdapters',
        'FrontendRuntimeOptions', 'FrontendHitRecorder', 'SuggestionComputeJob',
        'FrontendPipelineTrace', 'ForecastTrace', 'ForecastRule', 'FrontendDbVersionRecovery', 'FrontendPipelineTelemetry',
        'RequestContext', 'PostEditorIntegration', 'PublishedPostsProvider', 'ShortCode',
        'SlugChangeHandler', 'AutoRedirectSnapshotService', 'AutoRedirectSnapshotHooks', 'ContentDescendantWalker',
        'RemovedPostParentResolver', 'SuggestionPublisher', 'FrontendAsyncSuggestionTrigger', 'SystemPage',
        'SystemPageNotices', 'WordPressMainQuery',
    ),
    'gsc' => array(
        'GscConfig', 'GscFetchLock', 'GscFetchLockStore', 'GscFetchProgress', 'GscOAuthTokenStore', 'GscSearchAnalyticsClient', 'GscAdminSectionRenderer',
        'GoogleSearchConsole', 'GscOAuthHandler', 'GscHttpPolicy', 'GscCentralizedCallback', 'GscRenewalFailure',
    ),
    'import' => array(
        'CrossPluginImporter', 'ForeignRedirectSourceReader', 'ForeignSourceQueryGateway',
        'ExportService', 'ServerRedirectRuleFormats', 'ServerRuleSafety', 'ImportService', 'ImportIssueSummary', 'ImportRunState', 'ImportSourceReadException', 'RedirectExportDestination', 'RedirectExportNotice', 'NativeRedirectCsvWriter', 'RedirectExportWorkspace', 'RedirectExportWorkspaceCleanup', 'ReleasedImportExportRequest',
    ),
    'logs' => array(
        'LogRetentionRepository', 'LogFirstRowFlag',
        'LoggingCapabilityDiagnostics', 'LoggingFeedbackDispatcher', 'LoggingStateStore', 'DebugFileKey',
        'LoggingMessageWriter', 'RoutineLoggingBridge', 'LogTimestampFormatter', 'LogDebugModeResolver',
        'LogsMetricsReader', 'LogReadQueryInterface', 'LogPrivacyInterface', 'LogWriteInterface',
        'LogHitsRebuildInterface', 'LogHitsLifecycleInterface', 'LogsHitsRollupServiceInterface',
        'LogsHitsRollupService', 'LogsHitsRollupStallWatchdog', 'LogsHitsTableRebuilder',
        'LogsHitsRebuildBudget', 'LogsHitsRebuildProgress', 'LogsHitsRebuildQueryRunner',
        'LogsHitsRebuildTimeoutPolicy', 'LogsHitsTableMetadata', 'RebuildBudgetStatementTimeout',
        'LogsHitsRebuildLock', 'LogsHitsCanonicalUrlJoinHelper', 'LogsLookupRepository',
        'LogsHitsLiveRollup', 'LogsHitsLogRange', 'LogsHitsPassPolicy', 'LogsHitsTableStamp', 'LogsHitsFoldPolicy',
        'LogsPrivacyService', 'LogsReadResult', 'LogsReadQueries', 'LogsUrlSortRepository', 'LogsHitsDataPopulator',
        'LogsWriteRecoveryPolicy', 'LogsWriter', 'RedirectHitLogEntry', 'LogsRepositoryInterface',
        'LogsRepository', 'EmailDigest', 'EmailDigestExtensionPoints', 'EmailDigestSendClaim', 'Logging', 'LegacyLogHeader',
        'LogsEntrySanitizer', 'LogsQueueFlusher', 'LogsRequestedUrlColumnMetadata', 'DiscardingLogWriter',
        'VisitorIpPseudonym',
    ),
    'matching' => array(
        'EngineProfileSaveRequest', 'MatchingEngineOrchestrator', 'RedirectCandidateEvaluator',
        'WordPressGuessFallback', 'EngineProfileResolver', 'EngineProfileRepository',
        'MatchingEngine', 'MatchRequest', 'MatchingTimeBudget',
        'MatchResult', 'MinimumAutoRedirectScore', 'NearMissMatch', 'NearMissRecorder',
        'OldPermalinkStructureResolver', 'PermalinkStructureCompiler',
        'OldPermalinkCandidateStructureProvider', 'OldPermalinkPostResolver',
    ),
    'ngram' => array(
        'NGramNetworkOptionStore', 'NGramCacheRebuildScheduler', 'NGramCacheRebuildBatchRunner',
        'NGramRebuildBatchResult',
        'NGramRebuildProgressState', 'NGramRescheduleFailureReport', 'NGramRebuildDrain', 'NGramRebuildChainRearmer',
        'NGramRebuildRetryPolicy', 'NGramRebuildRuntime', 'NGramCronFallback',
        'NGramCacheSyncRebuilder', 'NGramCacheEmptier',
        'NGramCacheReconciler', 'NGramPostCacheReconciler', 'NGramTermCacheReconciler', 'NGramLastUpdatedEpochMigration',
        'NGramFilter',
        'NGramFilterCollaboratorResolver', 'TermNGramCoveragePolicy', 'TermCandidateSource',
        'NGramExtractor', 'NGramSimilarity', 'NGramCacheRepository', 'NGramCacheRowDecoder', 'NGramCountRangeQuery', 'NGramOverlapScanner', 'NGramCoveragePolicy',
        'NGramRebuilder', 'NGramRebuilderDependencies', 'NGramUsageTelemetry',
        'NGramCronFallbackCoordinator',
    ),
    'php' => array(
        'FileSync', 'MbStringAdapter', 'MbStringAdapterMb', 'MbStringAdapterPreg',
        'FunctionsPreg',
    ),
    'php/objs' => array(
        'UserRequest', 'UserRequestParts', 'WPNotice',
    ),
    'php/wordpress' => array(
        'WPNotices', 'WPUtils',
    ),
    'policies' => array(
        'SettingsAdminExcludedPagesPolicy', 'SettingsBooleanModePolicy',
        'AdminStatusFallbackResolver',
        'SettingsNotificationPolicy', 'SetupWizardAnswerPolicy', 'SettingsRedirectPolicy',
        'SettingsRegexPatternPolicy', 'SettingsRetentionPolicy', 'SettingsSpellingCachePolicy',
        'SettingsSuggestionPolicy',
        'SettingsWordPressPolicy', 'PluginAdminAccessPolicy', 'PluginAdminAuthorization', 'PluginAdminListAccess', 'CoreAdminListRequest', 'ErrorTypeClassifier',
        'ExternalDestinationPolicy', 'RedirectDestinationScheme',
    ),
    'redirects' => array(
        'RedirectsBulkReader', 'EvidenceRedirectStatus', 'RedirectExportFailure', 'RedirectLookupService', 'RedirectQueryIdentity', 'RedirectSpec',
        'RedirectsDenormChunkResolver', 'RedirectsSchemaProbe', 'RedirectsSortKeyChunkStore', 'RedirectsDenormColumnSql',
        'RedirectsHitsWriteBack',
        'RedirectsDenormMaintenanceService', 'RedirectsDenormContentHooks',
        'RedirectsRetentionPolicy', 'RedirectsCleanupRepository', 'RedirectDuplicatesRepository', 'RedirectDuplicateCandidateScanner', 'RedirectDeadDestinationChecker', 'ReadOnlyRedirectDeadDestinationChecker',
        'RedirectsRetentionService', 'RedirectRow', 'RedirectUpdate', 'RedirectCanonicalUrl', 'RedirectPageSpelling',
        'RedirectScheduleTimezone', 'RedirectActivationWindow', 'ExistingRedirectLookup', 'AutoRedirectHandler',
        'CanonicalPaginationRedirect', 'CanonicalPaginationUrlResolver',
        'RedirectLoopGuard', 'RedirectChainWalker', 'RedirectChainTraversal', 'RedirectCycleException',
        'RedirectExclusionPolicy', 'RedirectDispatcher', 'RedirectConditionEvaluator',
        'RegexAutoPromote', 'RegexScopeKey', 'RegexRuleSubjects', 'RegexDestinationSubstitutor', 'RegexDestinationTemplateValidator', 'RegexRuleCandidates',
        'RegexRedirectLookup', 'RedirectForecast',
        'RegexSourcePatternValidator', 'RedirectWriteAdmissionPolicy', 'RedirectPageCachePurge', 'RedirectCodePolicy',
    ),
    'repositories' => array(
        'AdminTableFlightRepository',
        'LegacySuggestionPageRecovery', 'LegacyPageRecoveryMutation', 'SiteResourceLockHold', 'SettingsOptionWriter', 'SettingsBookkeepingWriter', 'StoredSettingsUnreadableException',
        'SettingsWriteTarget', 'NativeOptionSql', 'SqlTraceComment', 'Dest404PageFence', 'SettingsValueAdmission',
        'ContentRepositoryInterface', 'PublishedContentLookupInterface', 'OldSlugLookupInterface',
        'TermUrlEnricher', 'InternalSourceEvidenceRepository', 'PublishedContentRepository',
        'PublishedTermsProvider', 'PermalinkCacheRepository', 'OldPermalinkStructureStore',
        'SpellingCacheRepository', 'OldSlugRepository', 'ContentRepository',
        'RedirectsRepositoryInterface', 'RedirectConditionsRepository', 'RedirectExportReader',
        'RedirectInsertStatement', 'RedirectUpdateStatement', 'RedirectSourcePersistence',
        'RedirectLookupRepository', 'RedirectQueryKeyStore', 'RedirectRegexCacheStore', 'RedirectsLiveColumnSet',
        'RedirectWriteService', 'RedirectEditWriter', 'RedirectGraphLock', 'RedirectLifecycleService', 'RedirectIntentRepository',
        'RedirectsRepository', 'ContentKeywordsRepository', 'PluginUpdateMetadataRepository',
        'PermalinkCache', 'PermalinkCacheScheduleLock', 'ReviewStateRepository',
        'NetworkSitesRepository', 'NextNetworkSite', 'MaintenancePassRepository', 'RedirectBatchDeletion',
        'SiteResourceLock', 'ReadOnlyRedirectsRepository',
    ),
    'rest' => array(
        'RestApiResponsePresenter', 'RestApiRedirectMutationService', 'RestApiReadService',
        'RestApiController',
    ),
    'services' => array(
        'AdminTableFlight', 'EditScreenRequest',
        'RedirectMutationCompletion', 'PostChangeRedirectDelivery', 'ContentKeywordBackfill',
        'PerPageOptionUpdater', 'CronScheduler', 'CronSchedulerFallback', 'ScheduledEventInspector', 'MaintenanceDrain', 'MaintenancePass', 'PublicMaintenanceDispatch', 'TableSpaceReclaimer',
        'MinLogIdBackfillContinuation', 'CronDispatchStallEvidence', 'NetworkMaintenanceContinuation',
        'OptionShapeRead', 'WildcardLineRegexes',
        'WordPressPostMutationNotifications',
        'CronWriteOutcome', 'CronRefusalAttribution',
        'RedirectEditRequest', 'RequestInputNormalizer',
        'RequestedRedirectIds', 'SubmittedRedirectConditions',
        'RedirectDestinationSuggestionService', 'RedirectEngineLabeler', 'StatsRepositoryResolver',
        'RestApiRequestParser', 'FrontendSuggestionLocaleScope', 'ShortcodeRequestedUrlResolver',
        'ShortcodeUrlBarUpdater', 'SettingsModePreference', 'SettingsModeDeepLink',
        'NotFoundResponseService', 'OptionCacheInvalidator',
        'NotFoundResponseDependencies', 'PreviousRequestCookieTracker', 'RequestIgnoreNormalizer',
        'InertPreviousRequestCookieTracker', 'ForecastNotFoundResponse', 'ForecastRequestEnded', 'ForecastStatusLineHeld',
        'RequestIgnoreNormalizerDependencies', 'ErrorDiagnosticsReporter',
        'AdminFatalErrorResponder', 'AjaxFatalErrorResponder', 'FatalErrorProcessor', 'TemplateOutput', 'AdminOutput',
        'ImportCsvParser', 'ImportProgressStore', 'ImportRedirectRowProcessor',
        'ImportUploadValidator', 'OutputBufferDrain',
        'CronExactEventConsumer', 'PostResponseWorkerBudget', 'CronRecurrenceMigration', 'QueuedCronEventAdminContinuation',
    ),
    'settings' => array(
        'SettingsFieldValidator', 'BoundSettingsRead', 'StorageOptionContracts', 'SuggestionTransient', 'SuggestionWorkerStateStore',
        'SuggestionDisplayOptions', 'SetupWizardOptionStore', 'SettingsVersionStamp', 'SettingsVersionMigrations',
    ),
    // Includes the standalone classes SpellChecker delegates to (converted
    // from traits).
    'spelling' => array(
        'SpellURLMatcher', 'SpellPostListeners', 'SpellNGramPrefilter', 'SpellingMatchScope', 'SuggestionPageScope',
        'SpellCandidatePermalinkLookup', 'SpellSuggestionExclusionPolicy', 'SpellSuggestionScorer',
        'SpellSuggestionShortcodeDetector',
        'SpellLevenshteinEngine', 'SpellLevenshteinEngineDependencies',
        'SpellCandidateDistanceRanker', 'SpellCandidateFilter',
        'StopWords', 'ContentKeywordExtractor', 'SpellChecker', 'SpellCheckerDependencies',
    ),
    'stats' => array(
        'StatusCountBuckets', 'StatusCountWindowReader', 'StatusCountsMutationSync', 'StatusCountsRepository', 'RedirectHitCountHistogramRepository',
        'RedirectRowCountRepository', 'UnavailableStatsRepository', 'StatsRepositoryInterface',
        'StatsRefreshLock', 'StatsReadRepository', 'PeriodicStatsRepository', 'StatsDashboardSnapshotCache',
        'StatsDigestDataProvider', 'StatsRepository', 'StatsRollupRepository', 'StatsRollupService',
    ),
    'uninstall' => array(
        'DeactivationSurveyCopy', 'UninstallPreferencesSaver', 'UninstallDiagnostics',
        'UninstallStatisticsReader',
        'UninstallCollationSnapshotPresenter', 'UninstallDatabaseDefaultsReader', 'UninstallDatabaseMetadataReader', 'UninstallFeedbackEmail', 'UninstallModal', 'UninstallWordPressInventory',
    ),
    // Includes the view components converted from the former ViewTrait_* family.
    'view' => array(
        'TableViewOptionsResolver', 'ViewComponent', 'RedirectDestinationOptionsPresenter',
        'RedirectEditFormPresenter', 'RedirectEditDeadEndRenderer',
        'RedirectDestinationResolver', 'View_Logs', 'View_Redirects',
        'View_RedirectsTable', 'View_CapturedURLsTable', 'CapturedTableHeaderRenderer',
        'CapturedPageChromeRenderer', 'CapturedRowActionButtonsRenderer',
        'CapturedSourceEvidenceRenderer', 'View_RedirectForms', 'EditRedirectFormContext',
        'View_ListTableChrome', 'View_RedirectTypeUI', 'View_RedirectConditions',
        'View_AdminChrome', 'OptionsSectionView', 'View_OptionsPresenter', 'View_Settings',
        'View_SettingsSections', 'View_Shared', 'View_SimpleSettings', 'View_Stats', 'View_Tools',
        'View_UI', 'ShortcodeSuggestionAdminDebugPresenter', 'ShortcodeSuggestionsPresenter',
        'ShortcodeSuggestionsAdminNotePresenter',
        'View', 'View_Suggestions',
    ),
    'view-build' => array(
        'ViewReadServiceInterface', 'ViewReadService', 'StatusCountsRefreshCoordinator',
        'ViewReadRuntimeState', 'ViewQueryPolicy', 'ViewQueryBuilder', 'RegexRedirectQueries',
        'ViewSortResolver', 'RedirectsViewLiveResolver',
        'RedirectsDenormSchemaReadiness', 'RedirectsHitsRollupReader', 'ScoreThresholds',
        'ViewDiagnostics', 'ViewQueryExplainDiagnostics', 'ViewCacheInvalidator',
        'AdminViewReadCoordinator', 'AdminTableReadRepository', 'ViewReadOutcome', 'HitsTableRebuildPolicy',
        'ViewQueryFailureException',
    ),
    'wpcli' => array(
        'WPCLICommandPresenter', 'WPCLIImportExportCommandService', 'WPCLIRedirectCommandService',
        'WPCLICommands',
    ),
);

/**
 * Class short names grouped by declaration file when the file has a different
 * name. Paths are relative to the plugin root.
 *
 * @var array<string, list<string>> $abj404ClassFileExceptions
 */
$abj404ClassFileExceptions = array(
    'includes/ajax/AjaxServiceResolver.php' => array('Ajax_ServiceResolver'),
    'includes/ajax/AjaxSearchFeedback.php' => array('Ajax_SearchFeedback'),
    'includes/core/Clock.php' => array('SystemClock', 'FrozenClock'),
    'includes/logs/LogsHitsRebuildBudget.php' => array('LogsHitsRebuildYield'),
    'includes/diagnostics/AjaxCanaryStreamFlush.php' => array('AjaxCanaryStreamFlushPlan'),
    'includes/stats/RedirectHitCountHistogramRepository.php' => array('RedirectHitCountHistogramQueryException'),
    'includes/php/wordpress/WPDBExtension.php' => array('WPDBExtension_PHP5', 'WPDBExtension_PHP7'),
    'includes/ajax/AjaxRequestContractValidator.php' => array('AjaxContractViolationException'),
    'includes/ajax/PluginAjaxActions.php' => array('UnlistedAjaxActionException'),
    'includes/core/ServiceContainer.php' => array('ServiceNotRegisteredException', 'ServiceResolutionCycleException'),
    'includes/core/PluginLogicSettingsUpdate.php' => array('SettingsPersistenceException'),
    'includes/core/SetupWizard.php' => array('SetupWizardAssetException'),
    'includes/logs/LogsReadQueries.php' => array('TrendDataQueryException'),
    // These classes share the declaration file available before full boot.
    'includes/core/LeanBootRegistrar.php' => array(
        'DatabaseSchemaRevision', 'ExactInteger', 'GuardedCallback', 'LeanHookRegistration',
        'MaintenanceCheckpoint', 'ReleaseBoundary', 'StoredSettingsRow', 'WordPressRequestHooks',
    ),
);

$abj404Classmap = array();
foreach ($abj404ClassesByDirectory as $abj404Directory => $abj404ShortNames) {
    $abj404Prefix = $abj404Base . 'includes/' . $abj404Directory . '/';
    foreach ($abj404ShortNames as $abj404ShortName) {
        $abj404Classmap['ABJ404_Solution_' . $abj404ShortName] =
            $abj404Prefix . $abj404ShortName . '.php';
    }
}
foreach ($abj404ClassFileExceptions as $abj404RelativePath => $abj404ShortNames) {
    foreach ($abj404ShortNames as $abj404ShortName) {
        $abj404Classmap['ABJ404_Solution_' . $abj404ShortName] = $abj404Base . $abj404RelativePath;
    }
}

// The scoped shared bundle (includes/vendor-prefixed, built by scripts/composer/build-shared-runtime.mjs) lists its own
// classes in its Composer classmap, and they are listed here too, at the same absolute paths. The reason is the plugin
// self-update: a request that booted on 4.4.2 keeps 4.4.2's abj404_autoloader() for the rest of the request, and 4.4.2
// shipped no bundle, so that request never registered the bundle's Composer autoloader. When it then loads a class of
// this release that names a bundle class (RedirectEditRequest reads the request through the bundle's RequestInput), the
// only autoloader that can answer is that released function. It answers for class names that begin with ABJ_404_Solution
// (see the released aliases below) and finds them in this map, which it
// re-reads from disk when the file changed. Without these entries that request ended on "Class not found" (6 of 75
// visitor requests failed during a WP-CLI update). PluginUpdateReleasedBundleWindowTest drives the real released
// autoloader through the swap. A checkout whose bundle is not built has no bundle classmap and lists no bundle class.
$abj404BundleClassmapFile = $abj404Base . 'includes/vendor-prefixed/composer/autoload_classmap.php';
if (is_file($abj404BundleClassmapFile)) {
    // Read inside a closure: the bundle's classmap file assigns $vendorDir and $baseDir, which must not leak into the scope
    // that includes this file (the prefixed $abj404 names above exist for the same reason).
    $abj404BundleClasses = (static function ($abj404File) {
        return require $abj404File;
    })($abj404BundleClassmapFile);
    if (is_array($abj404BundleClasses)) {
        foreach ($abj404BundleClasses as $abj404BundleClass => $abj404BundlePath) {
            if (is_string($abj404BundleClass) && is_string($abj404BundlePath)) {
                $abj404Classmap[$abj404BundleClass] = $abj404BundlePath;
            }
        }
    }
}

$abj404Classmap['ABJ404_Solution_PluginClassLoader'] = __DIR__ . '/root-boot/PluginClassLoader.php';

// Only the released loader needs old keys when it reads the new map during a swap.
if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once __DIR__ . '/root-boot/PluginClassLoader.php';
    return ABJ404_Solution_PluginClassLoader::addReleasedMapKeys($abj404Classmap);
}

return $abj404Classmap;
