<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Finds where a claim on an options row has to be written: the WordPress
 * database handle that will execute it, and the name of the options table it
 * addresses, reduced to identifier characters.
 *
 * Either answer can be "none". A missing or unusable handle and a table name
 * that cannot safely go into SQL both read as "not available", which stops the
 * caller's work rather than running it without exclusion. This class knows
 * nothing about claims, values or SQL statements; the exclusive option row
 * decides what to do with the handle and the table.
 */
class ABJ404_Solution_OptionsTableLocator {

    /** @var bool true when the row lives in the network's main-site options table, false for the current blog's */
    private $networkMainSite;

    /**
     * @param bool $networkMainSite True for a claim that every blog of a multisite network contends for: the row
     *   then lives in the options table of the network's main site. False for the blog serving the request.
     */
    public function __construct($networkMainSite = false) {
        $this->networkMainSite = $networkMainSite;
    }

    /**
     * The handle and options table a claim should run against.
     *
     * @return array{wpdb: \wpdb|null, table: string} `wpdb` is null when there is no usable handle; `table` is ''
     *   when there is no handle or its options table cannot be resolved to a valid identifier.
     */
    public function locate(): array {
        $wpdb = $this->wpdbOrNull();

        return array(
            'wpdb' => $wpdb,
            'table' => $wpdb === null ? '' : $this->optionsTable($wpdb),
        );
    }

    /** The WordPress database handle, or null when there is not a usable one.
     *
     * Callers read a null handle as "not claimed" and "no value", which stops
     * work rather than running it without exclusion.
     *
     * @return \wpdb|null
     */
    private function wpdbOrNull() {
        global $wpdb;
        // PHPStan has no type for a WordPress global, so it sees `mixed` here
        // and every later narrowing widens to a bare `object`. This states the
        // one production reality -- core's wpdb, or a drop-in such as HyperDB
        // that extends it -- rather than overriding anything PHPStan inferred,
        // and mirrors how DatabaseQueryExecutor::prepareQueryParameters()
        // reaches the same global. The runtime checks below still do the real
        // work, because a test double is not an instanceof wpdb.
        /** @var \wpdb $wpdb */

        if (!is_object($wpdb)) {
            return null;
        }

        foreach (array('prepare', 'query', 'get_var') as $method) {
            if (!$this->canCall($wpdb, $method)) {
                return null;
            }
        }

        return $wpdb;
    }

    /** The options table this instance's scope resolves to, reduced to
     * characters legal in an identifier, or '' when it cannot be resolved.
     *
     * The parameter is typed in the docblock only. A native hint would enforce
     * `instanceof wpdb` at runtime and reject any drop-in handle that does not
     * extend core's class, which is a narrowing this code has no reason to
     * impose: everything it needs is the three methods wpdbOrNull() confirmed.
     *
     * @param \wpdb $wpdb the handle wpdbOrNull() already validated
     * @return string
     */
    private function optionsTable($wpdb) {
        if ($this->networkMainSite) {
            $prefix = self::stringPropertyOf($wpdb, 'base_prefix');
            if ($prefix === null) {
                // Fail closed rather than quietly resolving a NETWORK-wide
                // claim to the current blog's table, which would narrow its
                // scope without anything reporting that it had.
                return '';
            }
            if (function_exists('get_main_site_id') && $this->canCall($wpdb, 'get_blog_prefix')) {
                $mainSitePrefix = $wpdb->get_blog_prefix((int)get_main_site_id());
                if (is_string($mainSitePrefix) && $mainSitePrefix !== '') {
                    $prefix = $mainSitePrefix;
                }
            }
            return self::asIdentifier($prefix . 'options');
        }

        return self::currentSiteTable($wpdb);
    }

    /** @param wpdb|null $wpdb Current site handle, including wpdb-compatible drop-ins. */
    public static function currentSiteTable($wpdb): string {
        if (!is_object($wpdb)) {
            return '';
        }
        $table = self::stringPropertyOf($wpdb, 'options');
        if ($table !== null && $table !== '') {
            return self::asIdentifier($table);
        }

        $prefix = self::stringPropertyOf($wpdb, 'prefix');
        if ($prefix === null) {
            return '';
        }

        // An empty $table_prefix is unusual but legal, so this branch can
        // legitimately produce the bare table name 'options'.
        return self::asIdentifier($prefix . 'options');
    }

    /** Whether $method can be invoked on $object, counting methods reached
     * through __call() and not only declared ones.
     *
     * method_exists() alone answers "no" for anything routed through __call(),
     * which is how WordPress drop-in database handles and this suite's $wpdb
     * doubles expose most of their surface. Reading that "no" as "there is no
     * usable database handle" would silently disable every claim on such a
     * site.
     *
     * @param object $object
     * @param string $method
     * @return bool
     */
    private function canCall($object, $method) {
        return method_exists($object, $method) || method_exists($object, '__call');
    }

    /** A string property of the database handle, or null when it is absent or
     * is not a string.
     *
     * isset() and ?? are deliberately not used: both consult __isset(), which
     * objects exposing their fields through __get() do not necessarily
     * implement.
     *
     * @param object $object
     * @param string $name
     * @return string|null
     */
    private static function stringPropertyOf($object, $name) {
        if (!property_exists($object, $name) && !method_exists($object, '__get')) {
            return null;
        }

        $value = $object->$name;

        return is_string($value) ? $value : null;
    }

    /** Accept a resolved table name only when every character is legal in an
     * identifier. Rewriting is unsafe: deleting one invalid character can turn
     * a malformed name into the name of a different, real table.
     *
     * @param string $table
     * @return string the unchanged identifier, or '' when invalid
     */
    private static function asIdentifier($table) {
        if ($table === '' || preg_match('/\A[A-Za-z0-9_]+\z/D', $table) !== 1) {
            self::logInvalidTableIdentifier($table);
            return '';
        }

        return $table;
    }

    /** Report a database table name that cannot safely be put into SQL.
     *
     * @param string $table
     * @return void
     */
    private static function logInvalidTableIdentifier($table) {
        $visibleTable = substr(str_replace(array("\r", "\n"), array('\\r', '\\n'), $table), 0, 200);
        $message = 'Refusing to use an invalid options-table identifier: "' . $visibleTable . '".';

        if (class_exists('ABJ404_Solution_ServiceLocator', false)) {
            $logger = ABJ404_Solution_ServiceLocator::get('logging');
            if (is_object($logger) && method_exists($logger, 'warn')) {
                $logger->warn($message);
                return;
            }
        }

        if (function_exists('abj404_logPhpFallback')) {
            abj404_logPhpFallback('service-resolution-fallback', $message);
        }
    }
}
