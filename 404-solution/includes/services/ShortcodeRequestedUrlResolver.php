<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Resolves the missing URL that powers the frontend suggestions shortcode.
 */
class ABJ404_Solution_ShortcodeRequestedUrlResolver {

    /**
     * @param ABJ404_Solution_Functions $functions
     * @return array{url: string, cookieScripts: string}
     */
    public function resolve($functions): array {
        $urlRequest = '';
        $cookieScripts = '';
        $urlEncoder = ABJ404_Solution_ServiceLocator::get('url_encoder');

        $cookieName = ABJ404_PP . '_REQUEST_URI';
        $cookieVal = RequestInput::cookie()->literal($cookieName) ?? '';
        if ($cookieVal !== '') {
            $urlRequest = $urlEncoder->normalizeURLForCacheKey(ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($cookieVal));
            $cookieScripts .= $this->renderCookieDeleteScript($cookieName, false);
        }

        $updateURLCookieName = ABJ404_PP . '_REQUEST_URI_UPDATE_URL';
        $updateCookieVal = RequestInput::cookie()->literal($updateURLCookieName) ?? '';
        if ($updateCookieVal !== '') {
            if ($urlRequest == '') {
                $urlRequest = $urlEncoder->normalizeURLForCacheKey(ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($updateCookieVal));
            }
            $cookieScripts .= $this->renderCookieDeleteScript($updateURLCookieName, true);
        }

        $requestContext = ABJ404_Solution_ServiceLocator::get('request_context');
        $ctxUrlRaw = is_object($requestContext) && property_exists($requestContext, 'requested_url')
            ? $requestContext->requested_url : '';
        $ctxUrl = is_string($ctxUrlRaw) ? $ctxUrlRaw : '';
        if ($ctxUrl !== '') {
            $urlRequest = $urlEncoder->normalizeURLForCacheKey(ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($ctxUrl));
        }

        $queryParamName = ABJ404_PP . '_ref';
        $getParamVal = RequestInput::query()->literal($queryParamName) ?? '';
        if ($urlRequest == '' && $getParamVal !== '') {
            $urlRequest = $urlEncoder->normalizeURLForCacheKey(ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($getParamVal));
        }

        return array('url' => $urlRequest, 'cookieScripts' => $cookieScripts);
    }

    /**
     * @param string $cookieName
     * @param bool $includeDeleteComment
     * @return string
     */
    private function renderCookieDeleteScript(string $cookieName, bool $includeDeleteComment): string {
        $template = ABJ404_Solution_FileSystemService::readFileContents(
            dirname(__DIR__) . '/html/shortcodeCookieDeleteScript.html',
            false
        );
        return strtr($template, array(
            '{delete_comment}' => $includeDeleteComment ? ' /* delete the cookie */' : '',
            '{cookie_name}' => $cookieName,
        )) . "\n";
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ShortcodeRequestedUrlResolver::class);
}
