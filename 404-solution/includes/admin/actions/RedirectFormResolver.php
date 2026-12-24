<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Owns parsing of the admin redirect form's destination field and the
 * regex auto-promote policy. Used by both AddRedirectHandler (handler
 * for the Add Redirect form) and EditRedirectHandler (handler for the
 * Edit Redirect form). Extracted from PluginLogicAdminActions as part
 * of M201 split (design-audit-2026-06-02).
 *
 * Two responsibilities, both genuinely shared:
 *
 *   - getRedirectTypeAndDest(): translate the form's
 *     redirect_to_data_field_id POST value into a {type, dest, message}
 *     triple. Handles the external-URL branch (parse, validate scheme,
 *     filter through abj404_validate_external_redirect) and the
 *     internal post/page branch (split on '|').
 *
 *   - maybeAutoPromoteRegex() + saveRegexAutoPromoteNotice(): if a
 *     manually entered URL pattern looks like an unambiguous regex,
 *     promote its status to ABJ404_STATUS_REGEX and apply a glob
 *     rewrite. The transient notice the admin sees afterwards is
 *     persisted by saveRegexAutoPromoteNotice().
 *
 * Neither belongs uniquely to Add or Edit; both must apply both. A
 * shared resolver collapses the duplicated wiring previously inlined
 * in addAdminRedirect() and updateRedirectData() into one place.
 */
class ABJ404_Solution_RedirectFormResolver {

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_PluginLogicUrlNormalization */
    private $urlNormalization;

    /** @var ABJ404_Solution_RegexDestinationTemplateValidator */
    private $regexDestinationValidator;

    /** @var ABJ404_Solution_ExternalDestinationPolicy */
    private $externalDestinationPolicy;

    /**
     * Parameters are intentionally untyped: the legacy DI sites that flow
     * through PluginLogicAdminActions pass test doubles that don't extend the
     * canonical classes (anonymous-class logger spies, custom Functions
     * subclasses). The @param docblocks document the intent for static
     * analysis. Matches the pattern in AdminActionsDependencies.
     *
     * @param ABJ404_Solution_Functions $f
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_PluginLogicUrlNormalization $urlNormalization
     */
    public function __construct(
        $f,
        $logger,
        $urlNormalization,
        ?ABJ404_Solution_RegexDestinationTemplateValidator $regexDestinationValidator = null
    ) {
        $this->logger = $logger;
        $this->urlNormalization = $urlNormalization;
        $this->regexDestinationValidator = $regexDestinationValidator !== null
            ? $regexDestinationValidator
            : new ABJ404_Solution_RegexDestinationTemplateValidator($f);
        $this->externalDestinationPolicy = new ABJ404_Solution_ExternalDestinationPolicy($f);
    }

    /**
     * Parse the redirect destination fields of a redirect form.
     *
     * @param RequestSource|null $post The POST source of the request whose nonce verified. Null only from 4.4.2's
     *     facade, still in memory during an update; the add or edit form's nonce is then checked here.
     * @param array{isRegex?: bool, sourcePattern?: string} $context
     * @return array<string, mixed> {type: string, dest: string, message: string}
     */
    public function getRedirectTypeAndDest(?RequestSource $post = null, array $context = array()): array {

        $response = array();
        $response['type'] = "";
        $response['dest'] = "";
        $response['message'] = "";
        $post = $post ?? ABJ404_Solution_AdminActionNonce::verifiedFormPost('editRedirect', 'abj404editRedirect')
            ?? ABJ404_Solution_AdminActionNonce::verifiedFormPost('addRedirect', 'abj404addRedirect');
        if ($post === null) {
            $response['message'] = ABJ404_Solution_AdminFormVerificationNotice::message();
            return $response;
        }
        $isRegex = isset($context['isRegex']) && $context['isRegex'] === true;
        $sourcePattern = isset($context['sourcePattern']) && is_string($context['sourcePattern'])
            ? $context['sourcePattern'] : '';

        if ($isRegex && $sourcePattern !== '') {
            $sourceValidation = $this->regexDestinationValidator->validateSourcePattern($sourcePattern);
            if (!$sourceValidation['valid']) {
                $response['message'] = $this->regexValidationMessage($sourceValidation);
                return $response;
            }
        }

        $postedCode = $post->line('code') ?? '';
        if (ABJ404_Solution_RedirectCodePolicy::isTerminal($postedCode)) {
            $response['type'] = (string)ABJ404_TYPE_HOME;
            $response['dest'] = '';
            return $response;
        }

        $destinationChoice = $post->line('redirect_to_data_field_id') ?? '';
        if ($destinationChoice === '') {
            $response['message'] = __('Error: Redirect destination is required.', '404-solution') . "<BR/>";
            return $response;
        }

        if (ABJ404_Solution_ExternalDestinationPolicy::isExternalChoice($destinationChoice)) {
            $externalDestination = $this->resolveExternalDestination($post, $isRegex, $sourcePattern);
            $response['type'] = ABJ404_TYPE_EXTERNAL;
            $response['dest'] = $externalDestination['dest'];
            $response['message'] = $externalDestination['message'];
            return $response;
        }

        $info = explode("|", $destinationChoice);
        if (count($info) == 2) {
            $response['dest'] = absint($info[0]);
            $response['type'] = $info[1];
        } else {
            $infoJson = json_encode($info);
            $this->logger->errorMessage("Unexpected info while updating redirect: " .
                    wp_kses_post(is_string($infoJson) ? $infoJson : ''));
        }

        return $response;
    }

    /**
     * @return array{dest: string, message: string}
     */
    private function resolveExternalDestination(RequestSource $post, bool $isRegex, string $sourcePattern): array {
        // The destination is stored as typed: the reader unslashes it and strips control characters only.
        $rawEnteredURL = $post->literal('redirect_to_user_field');
        $rawPostedDestination = $rawEnteredURL ?? '';
        $normalizedDestination = $this->urlNormalization->normalizeExternalDestinationUrl($rawEnteredURL);
        $isRelativeRegexDestination = $isRegex
            && isset($rawPostedDestination[0])
            && $rawPostedDestination[0] === '/';

        if ($isRelativeRegexDestination) {
            $validation = $this->regexDestinationValidator->validate($sourcePattern, $rawPostedDestination);
            return array(
                'dest' => $normalizedDestination,
                'message' => $this->regexValidationMessage($validation),
            );
        }

        $absoluteDestination = $this->externalDestinationPolicy->validate($normalizedDestination);
        if ($absoluteDestination['message'] !== '' || !$isRegex) {
            return $absoluteDestination;
        }

        $validation = $this->regexDestinationValidator->validateReplacement(
            $sourcePattern,
            $rawPostedDestination
        );
        $absoluteDestination['message'] = $this->regexValidationMessage($validation);
        return $absoluteDestination;
    }

    /**
     * @param array{valid: bool, message: string, detail: string} $validation
     */
    private function regexValidationMessage(array $validation): string {
        if ($validation['valid']) {
            return '';
        }
        if ($validation['detail'] !== '') {
            $this->logger->warn('Regex redirect validation failed: ' . $validation['detail']);
        }
        return $validation['message'] . "<BR/>";
    }

    /**
     * Sanitize, classify, and normalize a redirect source without allowing
     * ordinary path normalization to alter regex syntax.
     *
     * @param int $statusTypeIn
     * @param string $fromURL
     * @return array{statusType: int, url: string, autoPromoted: bool, urlRewritten: bool}
     */
    public function resolveSource($statusTypeIn, $fromURL): array {
        $source = $this->urlNormalization->sanitizeRedirectSource($fromURL);
        $result = $this->maybeAutoPromoteRegex($statusTypeIn, $source);
        $result['url'] = $this->urlNormalization->normalizeRedirectSourceForStatus(
            $result['url'],
            $result['statusType']
        );
        return $result;
    }

    /**
     * Decide whether a manually entered URL pattern should be auto-promoted
     * to ABJ404_STATUS_REGEX and apply a glob rewrite when so.
     *
     * @param int $statusTypeIn
     * @param string $fromURL
     * @return array{statusType: int, url: string, autoPromoted: bool, urlRewritten: bool}
     */
    public function maybeAutoPromoteRegex($statusTypeIn, $fromURL): array {
        $result = array(
            'statusType' => (int)$statusTypeIn,
            'url' => is_string($fromURL) ? $fromURL : '',
            'autoPromoted' => false,
            'urlRewritten' => false,
        );

        if ((int)$statusTypeIn === ABJ404_STATUS_REGEX) {
            return $result;
        }
        if (!ABJ404_Solution_RegexAutoPromote::looksLikeUnambiguousRegex($result['url'])) {
            return $result;
        }

        $result['statusType'] = ABJ404_STATUS_REGEX;
        $result['autoPromoted'] = true;
        $glob = ABJ404_Solution_RegexAutoPromote::applyGlobFixup($result['url']);
        $result['url'] = $glob['url'];
        $result['urlRewritten'] = $glob['changed'];

        return $result;
    }

    /**
     * Persist the transient notice the admin sees after a regex auto-promotion
     * (so they can undo it).
     *
     * @param int $redirectId
     * @param string $originalURL
     * @param string $newURL
     * @param bool $urlRewritten
     * @return void
     */
    public function saveRegexAutoPromoteNotice($redirectId, $originalURL, $newURL, $urlRewritten): void {
        ABJ404_Solution_RegexAutoPromote::saveNotice($redirectId, $originalURL, $newURL, $urlRewritten);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectFormResolver::class);
}
