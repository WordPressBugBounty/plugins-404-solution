<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Turns a list of exportable redirects into the rule file of a server-level or edge/CDN format.
 *
 * Owns what makes a format what it is: its key, the file name and Content-Type it is offered under, and the
 * text that expresses each redirect in that server's language (Apache .htaccess, Nginx, Cloudflare Workers,
 * Netlify _redirects, Vercel). Every renderer is a pure function of the redirect list, so a format is tested by
 * handing it redirects, and adding a format is one registry row plus one renderer here.
 *
 * A rule file is configuration or code the server runs, so a redirect is written only after
 * ABJ404_Solution_ServerRuleSafety admits it for that format. A redirect it refuses is left out, and so is one the
 * format has no way to say (Vercel cannot answer a 410, a 451 or a meta refresh page; Apache and Nginx have no rule
 * that serves a meta refresh page). Every redirect left out, whatever the reason, is counted in the one `left_out`
 * of the render() result, so the caller can tell the person who asked for the export; a renderer never skips a
 * redirect without counting it. A format that has comments also says it in one comment line that holds no redirect
 * data. JSON has no comment syntax, so the Vercel file cannot carry that line and its count reaches the person only
 * through the caller: the browser download records it on the plugin screen and WP-CLI prints a warning
 * (ABJ404_Solution_ExportService, ABJ404_Solution_WPCLIImportExportCommandService; leftOutMessage() words it for
 * both, and for the Redirection CSV, whose conversion reports its own count the same way).
 *
 * Does NOT read redirects, serve downloads or write files: ABJ404_Solution_ExportService supplies the list
 * (getExportableRedirects()) and delivers the result.
 *
 * Each redirect is an array with:
 *   source   string  The from-URL stored in the DB (relative path or full URL).
 *   dest     string  Resolved destination URL or path.
 *   code     int     HTTP status code (301, 302, 410, ...).
 *   is_regex bool    Whether this is a regex redirect.
 */
final class ABJ404_Solution_ServerRedirectRuleFormats {

    /**
     * The single place that names the server-level / edge formats.
     *
     * Each entry pairs the format key with (a) the renderer method, (b) the name a person knows the format by,
     * (c) the filename presented to the browser, and (d) the Content-Type header. The browser download and WP-CLI
     * both reach this map
     * through ABJ404_Solution_ExportService, and the export workspace stores every format under one
     * format-neutral file, so adding a server format is one row here, not coupled edits elsewhere.
     *
     * @return array<string, array{method: string, label: string, filename: string, mime: string}>
     */
    private static function registry(): array {
        return array(
            'htaccess'   => array('method' => 'htaccess',   'label' => 'Apache .htaccess',  'filename' => 'redirects.htaccess',    'mime' => 'text/plain; charset=utf-8'),
            'nginx'      => array('method' => 'nginx',      'label' => 'Nginx',             'filename' => 'redirects-nginx.conf',  'mime' => 'text/plain; charset=utf-8'),
            'cloudflare' => array('method' => 'cloudflare', 'label' => 'Cloudflare Workers', 'filename' => 'redirects-worker.js',   'mime' => 'application/javascript; charset=utf-8'),
            'netlify'    => array('method' => 'netlify',    'label' => 'Netlify',           'filename' => '_redirects',            'mime' => 'text/plain; charset=utf-8'),
            'vercel'     => array('method' => 'vercel',     'label' => 'Vercel',            'filename' => 'vercel-redirects.json', 'mime' => 'application/json; charset=utf-8'),
        );
    }

    /**
     * The names of the CSV export formats, which have no renderer here but are reported on in the same words when a
     * redirect cannot be written in them (the Redirection CSV needs a source and a target on every row).
     */
    private const CSV_FORMAT_LABELS = array('redirection' => 'Redirection Plugin CSV');

    /**
     * Whether $format is a server-level or edge format (not one of the CSV formats).
     *
     * @param string $format The requested export format key.
     * @return bool
     */
    public static function isServerFormat(string $format): bool {
        return array_key_exists($format, self::registry());
    }

    /**
     * How a server format is offered for download.
     *
     * @param string $format The requested export format key.
     * @return array{filename: string, mime: string}|null Null when $format is not a server format.
     */
    public static function delivery(string $format): ?array {
        $registry = self::registry();
        if (!array_key_exists($format, $registry)) {
            return null;
        }
        return array('filename' => $registry[$format]['filename'], 'mime' => $registry[$format]['mime']);
    }

    /**
     * The rule file for a server format, and how many redirects it had to leave out.
     *
     * @param string $format The requested export format key.
     * @param array<int, array{source: string, dest: string, code: int, is_regex: bool}> $redirects
     * @return array{body: string, left_out: int}|null The rule file body and the number of redirects left out of it
     *     because this format cannot write them (unsafe, no destination, or not expressible); null when $format is
     *     not a server format.
     */
    public static function render(string $format, array $redirects): ?array {
        $registry = self::registry();
        if (!array_key_exists($format, $registry)) {
            return null;
        }
        $method = $registry[$format]['method'];

        $admitted = array();
        $skipped  = 0;
        foreach ($redirects as $redirect) {
            $safe = ABJ404_Solution_ServerRuleSafety::admit($format, $redirect);
            if ($safe === null) {
                $skipped++;
                continue;
            }
            $admitted[] = $safe;
        }

        return self::$method($admitted, $skipped);
    }

    /**
     * The sentence that tells a person how many redirects a rule file left out. It names the format and holds a
     * count and no redirect data. The browser download shows it on the plugin screen and WP-CLI prints it as a
     * warning, so the two say the same thing.
     *
     * @param string $format The requested export format key: a server format, or a CSV format that reports its own count.
     * @param int $leftOut How many redirects the export left out.
     * @return string
     */
    public static function leftOutMessage(string $format, int $leftOut): string {
        $registry = self::registry();
        if (array_key_exists($format, $registry)) {
            $label = $registry[$format]['label'];
        } else {
            $label = self::CSV_FORMAT_LABELS[$format] ?? $format;
        }
        return 'The ' . $label . ' export left out ' . $leftOut . ' redirect' . ($leftOut === 1 ? '' : 's')
            . ' that cannot be written in that format.';
    }

    /**
     * The one comment line that reports redirects left out of a rule file. It holds a count and no
     * redirect data, so it cannot carry anything a source or destination put into it.
     *
     * @param string $commentMarker The format's comment opener ("#" or "//").
     * @param int $skipped How many redirects were refused.
     * @return string
     */
    private static function skippedNote(string $commentMarker, int $skipped): string {
        return $commentMarker . ' 404 Solution left out ' . $skipped . ' redirect' . ($skipped === 1 ? '' : 's')
            . ' that cannot be written in this format.';
    }

    /**
     * Generate Apache .htaccess redirect rules.
     *
     * @param array<int, array{source: string, dest: string, code: int, is_regex: bool}> $redirects Admitted rules.
     * @param int $skipped How many redirects were refused before this call.
     * @return array{body: string, left_out: int} The count includes each meta refresh page, which this format
     *     cannot serve as a rule and the file holds only as a comment.
     */
    private static function htaccess(array $redirects, int $skipped): array {
        $rules = array();
        foreach ($redirects as $r) {
            $source = $r['source'];
            $dest   = $r['dest'];
            $code   = $r['code'];

            $pattern = ltrim($source, '/');

            if (!$r['is_regex']) {
                $pattern = preg_quote($pattern, '/');
                $pattern = $pattern . '/?';
            }

            if (ABJ404_Solution_RedirectCodePolicy::isTerminal($code)) {
                // Apache [G] flag sends a 410 Gone response; it is the closest equivalent for 451.
                $rules[] = 'RewriteRule ^' . $pattern . '$ - [G,L]';
            } elseif ($code === 0) {
                // Meta Refresh requires serving an HTML response, not representable as a RewriteRule.
                $skipped++;
                $rules[] = '# Meta Refresh: ' . $source . ' to ' . $dest . ' (serve HTML; not representable as a RewriteRule)';
            } else {
                $flag = 'R=' . $code;
                if (strpos($dest, '%') !== false) {
                    // mod_rewrite reads "%N" in a substitution as a RewriteCond backreference (so "%20" loses
                    // its "2") and re-escapes every "%" it leaves alone. "\%" keeps the percent sign literal
                    // and NE stops the second escaping, so the destination is sent exactly as written.
                    $dest  = str_replace('%', '\\%', $dest);
                    $flag .= ',NE';
                }
                $rules[] = 'RewriteRule ^' . $pattern . '$ ' . $dest . ' [' . $flag . ',L]';
            }
        }

        // The header comes last because the left-out count is only complete once every rule has been tried.
        $lines = array('# 404 Solution redirects');
        if ($skipped > 0) {
            $lines[] = self::skippedNote('#', $skipped);
        }
        array_push($lines, 'RewriteEngine On', '');
        array_push($lines, ...$rules);

        if (count($redirects) === 0 && $skipped === 0) {
            $lines[] = '# No manual redirects found.';
        }

        return array('body' => implode("\n", $lines) . "\n", 'left_out' => $skipped);
    }

    /**
     * Generate Nginx location block redirect rules.
     *
     * @param array<int, array{source: string, dest: string, code: int, is_regex: bool}> $redirects Admitted rules.
     * @param int $skipped How many redirects were refused before this call.
     * @return array{body: string, left_out: int} The count includes each meta refresh page, which this format
     *     cannot serve as a directive and the file holds only as a comment.
     */
    private static function nginx(array $redirects, int $skipped): array {
        $rules = array();
        foreach ($redirects as $r) {
            $source = $r['source'];
            $dest   = $r['dest'];
            $code   = $r['code'];

            if ($r['is_regex']) {
                // nginx ends a token at "{" and "}" unless the token is double-quoted, and a "{2}" quantifier
                // is a brace; ServerRuleSafety admits such a regex only when quoting it is exact.
                $token     = strpbrk($source, '{}') !== false ? '"' . $source . '"' : $source;
                $directive = 'location ~* ' . $token;
            } else {
                $directive = 'location = ' . $source;
            }

            if (ABJ404_Solution_RedirectCodePolicy::isTerminal($code)) {
                $rules[] = $directive . ' { return ' . $code . '; }';
            } elseif ($code === 0) {
                $skipped++;
                $rules[] = '# Meta Refresh: ' . $source . ' to ' . $dest . ' (serve HTML; not representable as a return directive)';
            } else {
                $rules[] = $directive . ' { return ' . $code . ' ' . $dest . '; }';
            }
        }

        // The header comes last because the left-out count is only complete once every rule has been tried.
        $lines = array('# 404 Solution redirects');
        if ($skipped > 0) {
            $lines[] = self::skippedNote('#', $skipped);
        }
        $lines[] = '';
        array_push($lines, ...$rules);

        if (count($redirects) === 0 && $skipped === 0) {
            $lines[] = '# No manual redirects found.';
        }

        return array('body' => implode("\n", $lines) . "\n", 'left_out' => $skipped);
    }

    /**
     * Generate a Cloudflare Workers JavaScript snippet for handling redirects.
     *
     * @param array<int, array{source: string, dest: string, code: int, is_regex: bool}> $redirects Admitted rules.
     * @param int $skipped How many redirects were refused before this call.
     * @return array{body: string, left_out: int}
     */
    private static function cloudflare(array $redirects, int $skipped): array {
        $entries = array();
        foreach ($redirects as $r) {
            $jsonFlags  = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
            $sourceJson = json_encode($r['source'], $jsonFlags);
            $destJson   = json_encode($r['dest'], $jsonFlags);
            if ($sourceJson === false || $destJson === false) {
                // Admitted text is valid UTF-8, so this is not reachable; count it rather than drop it silently.
                $skipped++;
                continue;
            }
            $code = (int)$r['code'];
            $entries[] = "  " . $sourceJson . ": { dest: " . $destJson . ", status: " . $code . " }";
        }

        $map = implode(",\n", $entries);

        // The statuses the worker answers itself come from the policy that admitted their empty destination, so a
        // code added there is answered here and never redirected to an empty Location.
        $terminalStatuses = implode(', ', array_map('intval', ABJ404_Solution_RedirectCodePolicy::terminalCodes()));

        $script  = $skipped > 0 ? self::skippedNote('//', $skipped) . "\n" : '';
        $script .= "const REDIRECTS = {\n";
        $script .= ($map !== '' ? $map . "\n" : '');
        $script .= "};\n";
        $script .= "const TERMINAL_STATUSES = [" . $terminalStatuses . "];\n";
        $script .= "\n";
        $script .= "addEventListener('fetch', event => {\n";
        $script .= "  event.respondWith(handleRequest(event.request));\n";
        $script .= "});\n";
        $script .= "\n";
        $script .= "async function handleRequest(request) {\n";
        $script .= "  const url = new URL(request.url);\n";
        $script .= "  const rule = REDIRECTS[url.pathname] || REDIRECTS[url.pathname.replace(/\\/$/, '')];\n";
        $script .= "  if (rule) {\n";
        $script .= "    if (TERMINAL_STATUSES.includes(rule.status)) return new Response(null, { status: rule.status });\n";
        $script .= "    if (rule.status === 0) return new Response('<meta http-equiv=\"refresh\" content=\"0;url=' + rule.dest.replace(/&/g, '&amp;') + '\">', { status: 200, headers: { 'Content-Type': 'text/html' } });\n";
        $script .= "    return Response.redirect(rule.dest.startsWith('http') ? rule.dest : url.origin + rule.dest, rule.status);\n";
        $script .= "  }\n";
        $script .= "  return fetch(request);\n";
        $script .= "}\n";

        return array('body' => $script, 'left_out' => $skipped);
    }

    /**
     * Generate a Netlify _redirects file.
     *
     * @param array<int, array{source: string, dest: string, code: int, is_regex: bool}> $redirects Admitted rules.
     * @param int $skipped How many redirects were refused before this call.
     * @return array{body: string, left_out: int}
     */
    private static function netlify(array $redirects, int $skipped): array {
        $lines = array('# 404 Solution redirects');
        if ($skipped > 0) {
            $lines[] = self::skippedNote('#', $skipped);
        }

        foreach ($redirects as $r) {
            $source = $r['source'];
            $dest   = $r['dest'];
            $code   = (int)$r['code'];
            $lines[] = $source . '  ' . $dest . '  ' . $code;
        }

        if (count($redirects) === 0 && $skipped === 0) {
            $lines[] = '# No manual redirects found.';
        }

        return array('body' => implode("\n", $lines) . "\n", 'left_out' => $skipped);
    }

    /**
     * Generate a Vercel redirects JSON array (for use in vercel.json).
     *
     * Vercel redirects answer with a Location header only, so a 410 or 451 (the page answers itself) and a meta
     * refresh page have no entry here. Each is left out and counted with the refused ones.
     *
     * @param array<int, array{source: string, dest: string, code: int, is_regex: bool}> $redirects Admitted rules.
     * @param int $skipped How many redirects were refused before this call. The file cannot say so (JSON has no
     *     comment syntax), so the count is returned and the caller reports it (see the class comment).
     * @return array{body: string, left_out: int} The JSON array string and the count of redirects left out.
     */
    private static function vercel(array $redirects, int $skipped): array {
        $entries = array();

        foreach ($redirects as $r) {
            if (ABJ404_Solution_RedirectCodePolicy::isTerminal($r['code']) || $r['code'] === 0) {
                $skipped++;
                continue;
            }
            $entries[] = array(
                'source'      => $r['source'],
                'destination' => $r['dest'],
                'permanent'   => ($r['code'] === 301),
            );
        }

        $encoded = json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            // Admitted text is valid UTF-8, so this is not reachable; count what the empty list drops rather than hide it.
            return array('body' => '[]', 'left_out' => $skipped + count($entries));
        }
        return array('body' => $encoded, 'left_out' => $skipped);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ServerRedirectRuleFormats::class);
}
