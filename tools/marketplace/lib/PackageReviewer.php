<?php

declare(strict_types=1);

namespace Cms\Tools\Marketplace;

use Cms\Extension\Package\ApiUsageScanner;
use Cms\Extension\Package\PackageArchive;
use Cms\Extension\Package\PackageChecksum;
use Cms\Extension\Plugin\ManifestValidator as PluginManifestValidator;
use Cms\Theme\ManifestValidator as ThemeManifestValidator;

/**
 * The registry operator's review of a package (ADR-044, docs/MARKETPLACE.md
 * §5). It unpacks the zip with the CMS's own hardened extraction, checks the
 * manifest, PHP syntax and the public-API rule, and points at code a
 * reviewer must read: eval and shell calls, dynamic code, obfuscation,
 * network and file access, superglobals, and capabilities used without
 * being declared or new since the previous version.
 *
 * It is a review aid, not a proof of safety: a finding is not proof of harm
 * and no finding is not proof of safety. A finding of severity low or
 * higher blocks publication until a reviewer accepts it with a reason.
 */
final class PackageReviewer
{
    public const string TOOL = 'cms-review 1';

    /** @var array<string, array{0: string, 1: string}> rule => [severity, what it means] */
    public const array RULES = [
        'manifest' => ['high', 'The manifest is not valid.'],
        'php_syntax' => ['high', 'A PHP file does not parse.'],
        'forbidden_api' => ['high', 'Uses a core class outside Cms\\Contracts and Cms\\Extension\\Api.'],
        'file_type' => ['high', 'A file type that can run on a server or is not expected in a package.'],
        'eval' => ['high', 'eval() runs a string as code.'],
        'shell' => ['high', 'Runs a program or a shell command.'],
        'dynamic_code' => ['high', 'Builds code at run time (create_function, assert with a string, preg_replace /e).'],
        'dynamic_include' => ['high', 'Includes a file whose name is computed at run time.'],
        'obfuscation' => ['high', 'Encoded or packed data that hides what the code does.'],
        'capability_undeclared' => ['high', 'Uses a capability the manifest does not request.'],
        'decoding' => ['medium', 'Decodes or decompresses data (base64, hex, gzip, rot13); check what is decoded.'],
        'unserialize' => ['medium', 'unserialize() on data that may come from outside.'],
        'dynamic_call' => ['medium', 'Calls a function whose name is computed at run time.'],
        'network' => ['medium', 'Opens a network connection or fetches an address.'],
        'filesystem' => ['medium', 'Writes, moves or deletes files directly instead of through PluginFiles.'],
        'superglobal' => ['medium', 'Reads request or server data directly instead of through the request object.'],
        'environment' => ['medium', 'Changes PHP settings, the environment, headers or the session directly.'],
        'capability_added' => ['medium', 'Requests a capability the previous version did not.'],
        'capability_unused' => ['info', 'Requests a capability the code does not seem to use.'],
    ];

    private const array SHELL = ['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec', 'pcntl_fork'];
    private const array DECODING = ['base64_decode', 'str_rot13', 'gzinflate', 'gzuncompress', 'gzdecode', 'hex2bin', 'convert_uudecode', 'bzdecompress', 'zlib_decode'];
    private const array NETWORK = ['curl_init', 'curl_exec', 'curl_multi_exec', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'socket_create', 'socket_connect', 'ftp_connect', 'ftp_ssl_connect', 'mail', 'get_headers', 'dns_get_record', 'gethostbyname'];
    private const array FILESYSTEM = ['file_put_contents', 'fopen', 'unlink', 'rename', 'copy', 'mkdir', 'rmdir', 'chmod', 'chown', 'chgrp', 'symlink', 'link', 'touch', 'tempnam', 'tmpfile', 'move_uploaded_file', 'opendir', 'scandir', 'glob', 'file', 'file_get_contents', 'readfile', 'parse_ini_file'];
    private const array ENVIRONMENT = ['ini_set', 'ini_alter', 'putenv', 'set_include_path', 'dl', 'header', 'setcookie', 'setrawcookie', 'session_start', 'session_id', 'set_time_limit', 'ignore_user_abort', 'register_shutdown_function', 'set_error_handler', 'set_exception_handler', 'error_reporting'];
    private const array DYNAMIC_CALL = ['call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array', 'func_get_args'];
    private const array SUPERGLOBALS = ['$_GET', '$_POST', '$_COOKIE', '$_REQUEST', '$_SERVER', '$_FILES', '$_ENV', '$_SESSION', '$GLOBALS'];
    /** File types refused in a package: server-side code other than .php, binaries and scripts. */
    private const array REFUSED_EXTENSIONS = ['phar', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'pht', 'so', 'dll', 'exe', 'sh', 'bash', 'bat', 'cmd', 'com', 'cgi', 'pl', 'py', 'rb', 'jar', 'htaccess', 'htpasswd', 'ini', 'user.ini'];
    /** Calls on the plugin context and registrar that need a capability. */
    private const array CAPABILITY_CALLS = [
        'database' => 'database', 'contentModel' => 'content.types', 'users' => 'users.read', 'mailer' => 'mail.send',
        'notifications' => 'notifications', 'audit' => 'audit.write', 'files' => 'filesystem.private', 'media' => 'media.read',
        'redirects' => 'redirects.manage', 'visitor' => 'routes.public', 'adminRoute' => 'admin.pages', 'adminMenu' => 'admin.pages',
        'publicRoute' => 'routes.public', 'apiRoute' => 'routes.api', 'block' => 'blocks', 'pattern' => 'blocks', 'field' => 'fields',
        'searchBackend' => 'search.backend', 'transitionGuard' => 'workflow.guard', 'report' => 'reports',
        'twigFunction' => 'twig.extensions', 'task' => 'scheduler',
    ];

    private function __construct() {}

    /**
     * @param ?string $previous the previous version's zip, to call out new capabilities
     * @param list<array{rule: string, file: string, line?: int, reason: string}> $acceptances
     *
     */
    public static function review(string $zip, ?string $previous, array $acceptances, \DateTimeImmutable $now): ReviewReport
    {
        $work = sys_get_temp_dir() . '/cms-review-' . bin2hex(random_bytes(8));
        mkdir($work . '/package', 0o700, true);
        mkdir($work . '/previous', 0o700, true);
        try {
            $root = PackageArchive::extract($zip, $work . '/package');
            $slug = basename($root);
            $type = is_file($root . '/plugin.json') ? 'plugin' : 'theme';
            $findings = [];
            $version = '';
            $declared = [];
            if ($type === 'plugin') {
                $result = PluginManifestValidator::load($root);
                $version = $result['manifest']->version ?? '';
                $declared = $result['manifest']->capabilities ?? [];
            } else {
                $result = ThemeManifestValidator::load($root);
                $version = $result['manifest']->version ?? '';
            }
            foreach ($result['errors'] as $error) {
                $findings[] = self::finding('manifest', $type . '.json', 0, $error[0] . ($error[1] === [] ? '' : ' ' . json_encode($error[1], JSON_UNESCAPED_SLASHES)));
            }

            $hosts = [];
            $used = [];
            foreach (self::files($root) as $relative) {
                $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
                $name = strtolower(basename($relative));
                if (in_array($extension, self::REFUSED_EXTENSIONS, true) || in_array($name, ['.htaccess', '.user.ini', 'web.config'], true)) {
                    $findings[] = self::finding('file_type', $relative, 0, '.' . $extension);
                }
                if ($extension !== 'php') {
                    continue;
                }
                $syntax = self::lint($root . '/' . $relative);
                if ($syntax !== null) {
                    $findings[] = self::finding('php_syntax', $relative, 0, $syntax);

                    continue;
                }
                foreach (self::scan((string) file_get_contents($root . '/' . $relative), $relative, $hosts, $used) as $finding) {
                    $findings[] = $finding;
                }
            }
            foreach (ApiUsageScanner::scan($root) as $problem) {
                // A plugin's tests/ directory is never loaded by the site.
                if (!str_starts_with($problem['file'], 'tests/')) {
                    $findings[] = self::finding('forbidden_api', $problem['file'], $problem['line'], $problem['name']);
                }
            }
            if (is_dir($root . '/migrations') && (glob($root . '/migrations/*.php') ?: []) !== []) {
                $used['database'] = true;
            }

            $used = array_keys($used);
            sort($used);
            foreach ($used as $capability) {
                if ($type === 'plugin' && !in_array($capability, $declared, true)
                    && !($capability === 'content.read' && in_array('content.write', $declared, true))) {
                    $findings[] = self::finding('capability_undeclared', 'plugin.json', 0, $capability);
                }
            }
            foreach ($declared as $capability) {
                if (!in_array($capability, $used, true) && !($capability === 'content.write' && in_array('content.read', $used, true))
                    && in_array($capability, array_merge(array_values(self::CAPABILITY_CALLS), ['content.read']), true)) {
                    $findings[] = self::finding('capability_unused', 'plugin.json', 0, $capability);
                }
            }
            $before = null;
            if ($previous !== null) {
                $old = PackageArchive::extract($previous, $work . '/previous');
                $before = is_file($old . '/plugin.json') ? (PluginManifestValidator::load($old)['manifest']->capabilities ?? []) : [];
                foreach (array_diff($declared, $before) as $capability) {
                    $findings[] = self::finding('capability_added', 'plugin.json', 0, $capability);
                }
            }

            $hosts = array_keys($hosts);
            sort($hosts);
            sort($declared);

            return new ReviewReport(
                self::TOOL,
                $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                [
                    'type' => $type,
                    'slug' => $slug,
                    'version' => $version,
                    'archive_sha256' => (string) hash_file('sha256', $zip),
                    'checksum' => PackageChecksum::of($root),
                ],
                $declared,
                $used,
                $before,
                array_map('strval', $hosts),
                self::accept($findings, $acceptances),
            );
        } finally {
            PackageArchive::remove($work);
        }
    }

    public static function markdown(ReviewReport $report): string
    {
        $package = $report->package;
        $findings = $report->findings;
        $md = sprintf("# Review of %s %s %s\n\n", $package['type'], $package['slug'], $package['version']);
        $md .= sprintf("- Result: **%s**\n- Reviewed: %s with %s\n- Archive SHA-256: `%s`\n- Package checksum: `%s`\n", $report->passed() ? 'passed' : 'not passed: unaccepted findings', $report->reviewedAt, $report->tool, $package['archive_sha256'], $package['checksum']);
        $md .= sprintf("- Capabilities requested: %s\n- Capabilities the code seems to use: %s\n", self::items($report->declared), self::items($report->used));
        if ($report->previous !== null) {
            $md .= sprintf("- Capabilities of the previous version: %s\n", self::items($report->previous));
        }
        $md .= sprintf("- Network hosts named in the code: %s\n\n", self::items($report->hosts));
        $md .= "This review is an aid for the reviewer, not a proof of safety.\n\n";
        if ($findings === []) {
            return $md . "No findings.\n";
        }
        $md .= "| Severity | Rule | File | Line | Detail | Accepted |\n|---|---|---|---|---|---|\n";
        foreach ($findings as $finding) {
            $md .= sprintf(
                "| %s | %s | `%s` | %s | %s | %s |\n",
                $finding['severity'],
                $finding['rule'],
                $finding['file'],
                $finding['line'] > 0 ? (string) $finding['line'] : '',
                self::cell($finding['detail']),
                $finding['accepted'] === null ? ($finding['severity'] === 'info' ? 'not needed' : '**no**') : self::cell($finding['accepted']),
            );
        }

        return $md;
    }

    /**
     * @param list<string> $items
     */
    private static function items(array $items): string
    {
        return $items === [] ? 'none' : implode(', ', array_map(static fn(string $item): string => '`' . $item . '`', $items));
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $text);
    }

    /**
     * @param array<string, true> $hosts
     * @param array<string, true> $used
     *
     * @return list<array{rule: string, severity: string, file: string, line: int, detail: string, accepted: ?string}>
     */
    public static function scan(string $code, string $file, array &$hosts = [], array &$used = []): array
    {
        $findings = [];
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($code),
            static fn(\PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
        $count = count($tokens);
        $closures = self::closureVariables($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $previous = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            $line = $token->line;
            $isCall = $next !== null && $next->text === '(';
            $afterObject = $previous !== null && $previous->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]);
            $declaration = $previous !== null && $previous->is([T_FUNCTION, T_NEW, T_CONST]);

            if ($token->is(T_EVAL)) {
                $findings[] = self::finding('eval', $file, $line, 'eval');
            } elseif ($token->text === '`') {
                $findings[] = self::finding('shell', $file, $line, 'backtick operator');
                // Skip to the closing backtick.
                for ($i++; $i < $count && $tokens[$i]->text !== '`'; $i++);
            } elseif ($token->is([T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE])) {
                for ($j = $i + 1; $j < $count && $tokens[$j]->text !== ';'; $j++) {
                    if ($tokens[$j]->is(T_VARIABLE) || ($tokens[$j]->is(T_STRING) && ($tokens[$j + 1]->text ?? '') === '(' && strtolower($tokens[$j]->text) !== 'dirname')) {
                        $findings[] = self::finding('dynamic_include', $file, $line, $token->text);

                        break;
                    }
                }
            } elseif ($token->is(T_VARIABLE)) {
                if (in_array($token->text, self::SUPERGLOBALS, true)) {
                    $findings[] = self::finding('superglobal', $file, $line, $token->text);
                } elseif ($isCall && !$afterObject && !isset($closures[$token->text]) && ($previous === null || !$previous->is([T_FUNCTION, T_FN]))) {
                    $findings[] = self::finding('dynamic_call', $file, $line, $token->text . '()');
                }
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $text = $token->text;
                $value = substr($text, 1, -1);
                if (strlen($value) >= 800 && preg_match('/^[A-Za-z0-9+\/=\\\\x\s]+$/D', $value) === 1) {
                    $findings[] = self::finding('obfuscation', $file, $line, 'encoded string of ' . strlen($value) . ' characters');
                }
                if (preg_match_all('#\b(?:https?|ftps?|wss?)://([A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?)#', $value, $matches) > 0) {
                    foreach ($matches[1] as $host) {
                        $hosts[strtolower($host)] = true;
                    }
                }
            } elseif ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && $isCall && !$declaration) {
                $name = strtolower(ltrim($token->text, '\\'));
                if ($afterObject) {
                    $method = $token->text;
                    if ($previous->is(T_DOUBLE_COLON)) {
                        continue;
                    }
                    if (isset(self::CAPABILITY_CALLS[$method])) {
                        $used[self::CAPABILITY_CALLS[$method]] = true;
                    } elseif ($method === 'content') {
                        $used['content.read'] = true;
                    }

                    continue;
                }
                $arguments = self::firstArgument($tokens, $i + 1);
                match (true) {
                    in_array($name, self::SHELL, true) => $findings[] = self::finding('shell', $file, $line, $name . '()'),
                    $name === 'create_function' => $findings[] = self::finding('dynamic_code', $file, $line, 'create_function()'),
                    $name === 'assert' && $arguments !== null && $arguments->is([T_CONSTANT_ENCAPSED_STRING, T_VARIABLE]) => $findings[] = self::finding('dynamic_code', $file, $line, 'assert() with a string'),
                    in_array($name, ['preg_replace', 'preg_filter'], true) && $arguments !== null && $arguments->is(T_CONSTANT_ENCAPSED_STRING) && self::delimitedModifiers(substr($arguments->text, 1, -1)) => $findings[] = self::finding('dynamic_code', $file, $line, $name . '() with the /e modifier'),
                    in_array($name, self::DECODING, true) => $findings[] = self::finding('decoding', $file, $line, $name . '()'),
                    $name === 'unserialize' => $findings[] = self::finding('unserialize', $file, $line, 'unserialize()'),
                    in_array($name, self::DYNAMIC_CALL, true) => $findings[] = self::finding('dynamic_call', $file, $line, $name . '()'),
                    in_array($name, self::NETWORK, true) || str_starts_with($name, 'curl_') || str_starts_with($name, 'socket_') => $findings[] = self::finding('network', $file, $line, $name . '()'),
                    in_array($name, self::FILESYSTEM, true) && $arguments !== null && $arguments->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('#^[\'"](?:https?|ftps?)://#', $arguments->text) === 1 => $findings[] = self::finding('network', $file, $line, $name . '() of an address'),
                    $name === 'fopen' && $arguments !== null && $arguments->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('#^[\'"]php://(?:memory|temp|output|stdout|stderr)[\'"/]#', $arguments->text) === 1 => null,
                    in_array($name, self::FILESYSTEM, true) => $findings[] = self::finding('filesystem', $file, $line, $name . '()'),
                    in_array($name, self::ENVIRONMENT, true) => $findings[] = self::finding('environment', $file, $line, $name . '()'),
                    default => null,
                };
            }
        }

        return $findings;
    }

    /**
     * Variables that hold a closure or an object in this file: assigned
     * `fn`, `function`, `new` (an invokable object) or a first-class callable
     * (`strlen(...)`), or a parameter typed Closure or callable. Calling
     * them is not a call by a computed name.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return array<string, true>
     */
    private static function closureVariables(array $tokens): array
    {
        $closures = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!$token->is(T_VARIABLE)) {
                continue;
            }
            $type = strtolower(ltrim($tokens[$i - 1]->text ?? '', '\\'));
            if (in_array($type, ['closure', 'callable'], true)) {
                $closures[$token->text] = true;

                continue;
            }
            if (($tokens[$i + 1]->text ?? '') !== '=') {
                continue;
            }
            $j = $i + 2;
            if (($tokens[$j] ?? null)?->is(T_STATIC) === true) {
                $j++;
            }
            if (($tokens[$j] ?? null)?->is([T_FN, T_FUNCTION, T_NEW]) === true) {
                $closures[$token->text] = true;

                continue;
            }
            for (; $j < $count && $tokens[$j]->text !== ';'; $j++) {
                if ($tokens[$j]->is(T_ELLIPSIS) && ($tokens[$j + 1]->text ?? '') === ')' && in_array($tokens[$j + 2]->text ?? '', [';', ','], true)) {
                    $closures[$token->text] = true;

                    break;
                }
            }
        }

        return $closures;
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private static function firstArgument(array $tokens, int $open): ?\PhpToken
    {
        return $tokens[$open + 1] ?? null;
    }

    /** Whether a regular expression literal ends with modifiers that include e. */
    private static function delimitedModifiers(string $pattern): bool
    {
        if ($pattern === '') {
            return false;
        }
        $delimiter = $pattern[0];
        $end = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'][$delimiter] ?? $delimiter;
        $last = strrpos($pattern, $end);

        return $last !== false && $last > 0 && str_contains(substr($pattern, $last + 1), 'e');
    }

    /**
     * @param list<array{rule: string, severity: string, file: string, line: int, detail: string, accepted: ?string}> $findings
     * @param list<array{rule: string, file: string, line?: int, reason: string}> $acceptances
     *
     * @return list<array{rule: string, severity: string, file: string, line: int, detail: string, accepted: ?string}>
     */
    private static function accept(array $findings, array $acceptances): array
    {
        foreach ($findings as $i => $finding) {
            foreach ($acceptances as $acceptance) {
                if ($acceptance['rule'] === $finding['rule'] && $acceptance['file'] === $finding['file']
                    && (!isset($acceptance['line']) || $acceptance['line'] === $finding['line']) && trim($acceptance['reason']) !== '') {
                    $findings[$i]['accepted'] = $acceptance['reason'];

                    break;
                }
            }
        }

        return $findings;
    }

    /**
     * @return array{rule: string, severity: string, file: string, line: int, detail: string, accepted: ?string}
     */
    private static function finding(string $rule, string $file, int $line, string $detail): array
    {
        return ['rule' => $rule, 'severity' => self::RULES[$rule][0], 'file' => $file, 'line' => $line, 'detail' => mb_substr($detail, 0, 300), 'accepted' => null];
    }

    /**
     * @return list<string> relative paths, sorted
     */
    private static function files(string $root): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /** php -l with this PHP; the error, or null when the file parses. */
    private static function lint(string $path): ?string
    {
        $process = proc_open([PHP_BINARY, '-n', '-l', $path], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return 'php -l could not run';
        }
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) === 0) {
            return null;
        }
        $message = trim(str_replace($path, basename($path), $out));

        return mb_substr(preg_replace('/\s+/', ' ', $message) ?? $message, 0, 300);
    }
}
