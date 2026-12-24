<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Thrown when code asks for the hook name of an admin-ajax action that is not
 * in ABJ404_Solution_PluginAjaxActions. It is a programming error caught at
 * boot, the same class of mistake ABJ404_Solution_WPUtils::safeAddAction()
 * refuses for a duplicate tag: an endpoint registered without being listed
 * would have its killed requests reported as another plugin's WARN.
 */
class ABJ404_Solution_UnlistedAjaxActionException extends LogicException {

    /** Stable machine-readable code for log and report grouping. */
    const CODE = 'unlisted_ajax_action';

    /** @var string */
    private $hint;

    public function __construct(string $action, string $hint, ?Throwable $previous = null) {
        parent::__construct('admin-ajax action "' . $action . '" is not in '
            . 'ABJ404_Solution_PluginAjaxActions (' . self::CODE . ')', 0, $previous);
        $this->hint = $hint;
    }

    /** What to change so the registration is accepted. */
    public function getHint(): string {
        return $this->hint;
    }
}

/**
 * The one list of admin-ajax actions this plugin owns.
 *
 * The request gate, registration and failure attribution share this list:
 *  - request gate: only an owned admin-ajax action boots the application;
 *  - registration: hook() and noprivHook() refuse an unlisted action before
 *    guarded registration declares its literal WordPress hook;
 *  - failure attribution: ABJ404_Solution_AjaxFailureReporter can name listed
 *    actions and logs any other action as `other`. The reporter also uses the
 *    kind of request and its response evidence to decide severity.
 *
 * The reporter cannot ask WordPress which hooks are registered instead: it runs
 * from the census reaper on cron, front-end AJAX and other requests in which
 * the admin registrars never ran. A static list is the only answer that is the
 * same in every request.
 *
 * Dependency-free on purpose (no services, no WordPress calls) so the degraded
 * corrupt-install boot path can require this one file and still register its
 * support endpoints through it.
 *
 * PluginAjaxActionVocabularyRegistrationTest checks the literal declarations,
 * the registration calls and the actual registered hooks against this list.
 */
final class ABJ404_Solution_PluginAjaxActions {

    /**
     * Every admin-ajax action the plugin registers, grouped by the code that
     * registers it. These strings are also the vocabulary the failure reporter
     * may write into log text, so each must stay `[A-Za-z0-9_-]`.
     */
    const ACTIONS = ABJ404_Solution_WordPressRequestHooks::AJAX_ACTIONS;
    const SURVEY_ACTION = ABJ404_Solution_WordPressRequestHooks::SURVEY_ACTION;

    /**
     * Owned actions whose `wp_ajax_` hook a shared job registers, so no plugin code
     * names it. They are listed in ACTIONS for failure severity like any other.
     */
    const SHARED_JOB_ACTIONS = array(self::SURVEY_ACTION,
        ABJ404_Solution_WordPressRequestHooks::SHARED_CRON_RECOVERY_ACTION);

    /** Actions the plugin registers for logged-out visitors through noprivHook(). */
    const NOPRIV_ACTIONS = ABJ404_Solution_WordPressRequestHooks::AJAX_NOPRIV_ACTIONS;

    /**
     * Whether an untrusted action string names one of the plugin's own
     * endpoints. Exact, case-sensitive match, as WordPress dispatches.
     *
     * @param mixed $action
     */
    public static function isOwned($action): bool {
        return is_string($action) && in_array($action, self::ACTIONS, true);
    }

    /**
     * The `wp_ajax_` hook name for an owned action.
     *
     * @throws ABJ404_Solution_UnlistedAjaxActionException when the action is not listed.
     */
    public static function hook(string $action): string {
        if (!self::isOwned($action)) {
            // A degraded support request with a current action needs only the lean registrar.
            $current = ABJ404_Solution_GuardedHooks::RELEASED_AJAX_ACTIONS[$action] ?? '';
            if (!self::isOwned($current)) {
                throw new ABJ404_Solution_UnlistedAjaxActionException(esc_html($action),
                    'add it to ABJ404_Solution_PluginAjaxActions::ACTIONS so its failures are reported as the plugin\'s own');
            }
            $action = $current;
        }
        return ABJ404_Solution_WordPressRequestHooks::ajaxHookName($action, true);
    }

    /**
     * The `wp_ajax_nopriv_` hook name for an owned action open to visitors.
     *
     * @throws ABJ404_Solution_UnlistedAjaxActionException when the action is not listed as nopriv.
     */
    public static function noprivHook(string $action): string {
        if (!in_array($action, self::NOPRIV_ACTIONS, true)) {
            throw new ABJ404_Solution_UnlistedAjaxActionException(esc_html($action),
                'add it to ABJ404_Solution_PluginAjaxActions::NOPRIV_ACTIONS (and ACTIONS) before registering it for visitors');
        }
        return ABJ404_Solution_WordPressRequestHooks::ajaxHookName($action, false);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(
        ABJ404_Solution_UnlistedAjaxActionException::class,
        ABJ404_Solution_PluginAjaxActions::class
    );
}
