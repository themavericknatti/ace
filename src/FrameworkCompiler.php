<?php

namespace Ace;

/**
 * FrameworkCompiler — Fast, incremental static analyzer for Ace applications.
 *
 * Scans app/ (Controllers, Models, Services, Repositories, Policies, Middlewares,
 * Requests, Jobs), routes/, config/, and views/ using in-process PHP parsing
 * (token_get_all with TOKEN_PARSE) and Ace\ViewLinter, with content-hash caching
 * in storage/framework/compiler_cache.php.
 */
class FrameworkCompiler
{
    public const CACHE_FILE = 'storage/framework/compiler_cache.php';
    public const REPORT_FILE = 'storage/framework/compile_report.json';

    /** @var array<string, string> relative dir => expected PSR-4 namespace prefix */
    private const APP_NAMESPACES = [
        'app/Controllers' => 'App\\Controllers',
        'app/Models' => 'App\\Models',
        'app/Services' => 'App\\Services',
        'app/Repositories' => 'App\\Repositories',
        'app/Policies' => 'App\\Policies',
        'app/Middlewares' => 'App\\Middlewares',
        'app/Requests' => 'App\\Requests',
        'app/Jobs' => 'App\\Jobs',
    ];

    /** @var string[] directories scanned for PHP syntax/usage */
    private const SCAN_DIRS = [
        'app',
        'routes',
        'config',
        'views',
    ];

    private string $rootDir;
    /** @var array<string, array{mtime: int, size: int, hash?: string, issues: array}> */
    private array $cache = [];

    public function __construct(?string $rootDir = null)
    {
        $this->rootDir = rtrim($rootDir ?? (Application::$ROOT_DIR ?? dirname(__DIR__)), '/\\');
    }

    public function cachePath(): string
    {
        return $this->rootDir . '/' . self::CACHE_FILE;
    }

    public function reportPath(): string
    {
        return $this->rootDir . '/' . self::REPORT_FILE;
    }

    /**
     * Run a full or incremental compile scan.
     *
     * @return array{
     *   ok: bool,
     *   duration_ms: float,
     *   files_scanned: int,
     *   files_cached: int,
     *   error_count: int,
     *   warning_count: int,
     *   checked_at: string,
     *   issues: array<int, array{file: string, line: int, severity: string, category: string, message: string}>
     * }
     */
    public function compile(bool $fresh = false, bool $writeReport = true): array
    {
        $start = hrtime(true);
        $this->cache = $fresh ? [] : $this->loadCache();

        $files = $this->collectFiles();
        $seen = [];
        $issues = [];
        $scanned = 0;
        $cachedCount = 0;
        $changed = $fresh;

        foreach ($files as $absPath) {
            $relPath = $this->relativePath($absPath);
            $seen[$relPath] = true;
            $mtime = @filemtime($absPath) ?: 0;
            $size = @filesize($absPath) ?: 0;
            $hash = @hash_file('sha256', $absPath);

            $entry = $this->cache[$relPath] ?? null;
            if (!$fresh && $entry !== null && is_string($hash) && isset($entry['hash']) && $entry['hash'] === $hash) {
                $cachedCount++;
                foreach ($entry['issues'] as $issue) {
                    $issues[] = $issue;
                }
                continue;
            }

            $scanned++;
            $changed = true;
            $fileIssues = $this->inspectFile($absPath, $relPath);
            $this->cache[$relPath] = [
                'mtime' => $mtime,
                'size' => $size,
                'hash' => is_string($hash) ? $hash : '',
                'issues' => $fileIssues,
            ];
            foreach ($fileIssues as $issue) {
                $issues[] = $issue;
            }
        }

        // Drop deleted files from cache
        foreach (array_keys($this->cache) as $cachedRel) {
            if (!isset($seen[$cachedRel])) {
                unset($this->cache[$cachedRel]);
                $changed = true;
            }
        }

        if (!$changed) {
            $cachedReport = self::loadReport($this->rootDir);
            if ($cachedReport !== null) {
                $cachedReport['duration_ms'] = round((hrtime(true) - $start) / 1_000_000, 2);
                $cachedReport['files_scanned'] = $scanned;
                $cachedReport['files_cached'] = $cachedCount;
                return $cachedReport;
            }
        }

        // Cross-component passes: Route -> Controller::method, view('...') existence
        foreach ($this->analyzeCrossComponent($files) as $crossIssue) {
            $issues[] = $crossIssue;
        }

        // Enrich every issue with an exact source-code snippet & fix hint so developers never have to guess
        $issues = $this->enrichIssuesWithSnippets($issues);

        $errors = 0;
        $warnings = 0;
        foreach ($issues as $issue) {
            if (($issue['severity'] ?? 'error') === 'error') {
                $errors++;
            } else {
                $warnings++;
            }
        }

        $report = [
            'ok' => $errors === 0,
            'duration_ms' => round((hrtime(true) - $start) / 1_000_000, 2),
            'files_scanned' => $scanned,
            'files_cached' => $cachedCount,
            'error_count' => $errors,
            'warning_count' => $warnings,
            'checked_at' => date('c'),
            'issues' => $issues,
        ];

        $this->saveCache($this->cache);
        if ($writeReport) {
            $this->saveReport($report);
        }

        return $report;
    }

    /**
     * Load the last written compile report (fast single-file read for dev overlay).
     *
     * @return array<string, mixed>|null
     */
    public static function loadReport(?string $rootDir = null): ?array
    {
        $root = rtrim($rootDir ?? (Application::$ROOT_DIR ?? dirname(__DIR__)), '/\\');
        $file = $root . '/' . self::REPORT_FILE;
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    /**
     * @return string[]
     */
    public function collectFiles(): array
    {
        $result = [];
        foreach (self::SCAN_DIRS as $dir) {
            $abs = $this->rootDir . '/' . $dir;
            if (!is_dir($abs)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $fileInfo) {
                if (!$fileInfo->isFile()) {
                    continue;
                }
                $ext = strtolower($fileInfo->getExtension());
                if ($ext === 'php') {
                    $result[] = $fileInfo->getPathname();
                }
            }
        }
        sort($result);
        return $result;
    }

    /**
     * Inspect a single PHP or view template file.
     *
     * @return array<int, array{file: string, line: int, severity: string, category: string, message: string}>
     */
    private function inspectFile(string $absPath, string $relPath): array
    {
        $issues = [];
        $code = @file_get_contents($absPath);
        if ($code === false) {
            return [[
                'file' => $relPath,
                'line' => 0,
                'severity' => 'error',
                'category' => 'io',
                'message' => 'File is not readable.',
            ]];
        }

        $isView = str_starts_with($relPath, 'views/');

        if ($isView) {
            foreach (ViewLinter::lint($code, $relPath) as $lintIssue) {
                $issues[] = [
                    'file' => $relPath,
                    'line' => (int) ($lintIssue['line'] ?? 0),
                    'severity' => ($lintIssue['severity'] ?? 'error') === 'warning' ? 'warning' : 'error',
                    'category' => 'view',
                    'message' => (string) ($lintIssue['message'] ?? 'View syntax issue.'),
                ];
            }
            return $issues;
        }

        // 1. In-process PHP syntax check (no subprocess spawning)
        try {
            $tokens = @token_get_all($code, TOKEN_PARSE);
        } catch (\ParseError $e) {
            $issues[] = [
                'file' => $relPath,
                'line' => $e->getLine(),
                'severity' => 'error',
                'category' => 'syntax',
                'message' => $e->getMessage(),
            ];
            return $issues;
        }

        // 2. PSR-4 namespace / class name check for app/*
        foreach (self::APP_NAMESPACES as $dirPrefix => $expectedNs) {
            if (!str_starts_with($relPath, $dirPrefix . '/')) {
                continue;
            }
            $expectedClass = pathinfo($relPath, PATHINFO_FILENAME);
            $subDir = dirname(substr($relPath, strlen($dirPrefix) + 1));
            $fullExpectedNs = ($subDir !== '.' && $subDir !== '')
                ? $expectedNs . '\\' . str_replace('/', '\\', $subDir)
                : $expectedNs;

            if (preg_match('/^\s*namespace\s+([^;]+);/m', $code, $nsMatch)) {
                $actualNs = trim($nsMatch[1]);
                if ($actualNs !== $fullExpectedNs) {
                    $issues[] = [
                        'file' => $relPath,
                        'line' => $this->lineOfOffset($code, (int) strpos($code, $nsMatch[0])),
                        'severity' => 'error',
                        'category' => 'namespace',
                        'message' => "Namespace '{$actualNs}' does not match expected '{$fullExpectedNs}'.",
                    ];
                }
            } else {
                $issues[] = [
                    'file' => $relPath,
                    'line' => 1,
                    'severity' => 'warning',
                    'category' => 'namespace',
                    'message' => "Missing namespace declaration (expected '{$fullExpectedNs}').",
                ];
            }

            if (preg_match('/\b(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)\b/', $code, $clsMatch)) {
                $actualClass = $clsMatch[1];
                if ($actualClass !== $expectedClass) {
                    $issues[] = [
                        'file' => $relPath,
                        'line' => $this->lineOfOffset($code, (int) strpos($code, $clsMatch[0])),
                        'severity' => 'error',
                        'category' => 'psr4',
                        'message' => "Class '{$actualClass}' does not match filename '{$expectedClass}.php'.",
                    ];
                }
            }

            // 3. Model-specific checks
            if ($dirPrefix === 'app/Models' && preg_match('/\bextends\s+(?:\\\\Ace\\\\)?Model\b/', $code)) {
                if (!preg_match('/\$fillable\b|\$guarded\b/', $code)) {
                    $issues[] = [
                        'file' => $relPath,
                        'line' => 1,
                        'severity' => 'warning',
                        'category' => 'model',
                        'message' => 'Model defines neither $fillable nor $guarded — mass assignment (create/insertMany/fill) will be blocked.',
                    ];
                }
                if (!preg_match('/\bfunction\s+tableName\s*\(/', $code)) {
                    $issues[] = [
                        'file' => $relPath,
                        'line' => 1,
                        'severity' => 'error',
                        'category' => 'model',
                        'message' => 'Model is missing required static tableName() method.',
                    ];
                }
                if (!preg_match('/\bfunction\s+primaryKey\s*\(/', $code)) {
                    $issues[] = [
                        'file' => $relPath,
                        'line' => 1,
                        'severity' => 'warning',
                        'category' => 'model',
                        'message' => 'Model is missing primaryKey() method.',
                    ];
                }
            }
            break;
        }

        // 4. Token-based static analysis (unused/undefined vars, unreachable code,
        //    duplicate array keys, debug calls, unbounded ::all())
        if (str_starts_with($relPath, 'app/') || str_starts_with($relPath, 'routes/')) {
            foreach ($this->analyzeTokens($tokens, $relPath) as $tokenIssue) {
                $issues[] = $tokenIssue;
            }
        }

        return $issues;
    }

    /**
     * Deep token-based static analysis for common PHP mistakes.
     *
     * @param array<int, array|string> $tokens
     * @return array<int, array{file: string, line: int, severity: string, category: string, message: string}>
     */
    private function analyzeTokens(array $tokens, string $relPath): array
    {
        $issues = [];
        $superglobals = [
            '$this', '$_GET', '$_POST', '$_REQUEST', '$_SESSION',
            '$_COOKIE', '$_FILES', '$_SERVER', '$_ENV', '$GLOBALS',
            '$argc', '$argv',
        ];

        // Collect significant tokens (skip whitespace/comments)
        $sig = [];
        foreach ($tokens as $tok) {
            if (is_array($tok)) {
                if (in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $sig[] = $tok;
            } else {
                $sig[] = $tok;
            }
        }

        $count = count($sig);
        $lastLine = 1;

        for ($i = 0; $i < $count; $i++) {
            $tok = $sig[$i];
            if (is_array($tok)) {
                $lastLine = $tok[2];
            }

            // A. Leftover debug calls & security-sensitive function calls — real T_STRING calls only
            if (is_array($tok) && $tok[0] === T_STRING) {
                $fn = strtolower($tok[1]);
                $prev = $sig[$i - 1] ?? null;
                $prevId = is_array($prev) ? $prev[0] : null;
                $isFreeCall = ($sig[$i + 1] ?? null) === '('
                    && !in_array($prevId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true);

                if ($isFreeCall && in_array($fn, ['dd', 'dump', 'var_dump'], true)) {
                    $issues[] = [
                        'file' => $relPath,
                        'line' => $tok[2],
                        'severity' => 'warning',
                        'category' => 'debug',
                        'message' => "Leftover debug call {$tok[1]}() detected.",
                    ];
                } elseif ($isFreeCall && in_array($fn, ['eval', 'exec', 'shell_exec', 'system', 'passthru'], true)) {
                    $issues[] = [
                        'file' => $relPath,
                        'line' => $tok[2],
                        'severity' => 'warning',
                        'category' => 'security',
                        'message' => "Security-sensitive function {$tok[1]}() used — verify input is never user-controlled.",
                    ];
                } elseif ($isFreeCall && $fn === 'unserialize') {
                    // Check if second argument (allowed_classes) is missing
                    $hasComma = false;
                    $depth = 1;
                    for ($u = $i + 2; $u < $count && $depth > 0; $u++) {
                        if ($sig[$u] === '(' || $sig[$u] === '[') {
                            $depth++;
                        } elseif ($sig[$u] === ')' || $sig[$u] === ']') {
                            $depth--;
                        } elseif ($depth === 1 && $sig[$u] === ',') {
                            $hasComma = true;
                            break;
                        }
                    }
                    if (!$hasComma) {
                        $issues[] = [
                            'file' => $relPath,
                            'line' => $tok[2],
                            'severity' => 'warning',
                            'category' => 'security',
                            'message' => "unserialize() called without ['allowed_classes' => false] — object injection risk.",
                        ];
                    }
                }
            }

            // B. Unbounded ::all() in controllers/services
            if (is_array($tok) && $tok[0] === T_DOUBLE_COLON
                && (str_starts_with($relPath, 'app/Controllers/') || str_starts_with($relPath, 'app/Services/'))) {
                $next = $sig[$i + 1] ?? null;
                if (is_array($next) && $next[0] === T_STRING && strtolower($next[1]) === 'all'
                    && ($sig[$i + 2] ?? null) === '(' && ($sig[$i + 3] ?? null) === ')') {
                    $issues[] = [
                        'file' => $relPath,
                        'line' => $tok[2],
                        'severity' => 'warning',
                        'category' => 'perf',
                        'message' => 'Unbounded ::all() call — prefer pagination, limit(), or getArrays() for large tables.',
                    ];
                }
            }

            // C. Unreachable code directly after return / throw / break / continue
            if (is_array($tok) && in_array($tok[0], [T_RETURN, T_THROW, T_BREAK, T_CONTINUE], true)) {
                $j = $i + 1;
                $paren = 0;
                $brace = 0;
                while ($j < $count) {
                    $t = $sig[$j];
                    if ($t === '(') {
                        $paren++;
                    } elseif ($t === ')') {
                        $paren = max(0, $paren - 1);
                    } elseif ($t === '{') {
                        $brace++;
                    } elseif ($t === '}') {
                        $brace = max(0, $brace - 1);
                    } elseif ($t === ';' && $paren === 0 && $brace === 0) {
                        $after = $sig[$j + 1] ?? null;
                        if ($after !== null && $after !== '}' && !(is_array($after) && in_array($after[0], [T_CASE, T_DEFAULT, T_CLOSE_TAG, T_ENDIF, T_ENDFOREACH, T_ENDFOR, T_ENDWHILE, T_ENDSWITCH, T_ELSE, T_ELSEIF], true))) {
                            $afterLine = is_array($after) ? $after[2] : $lastLine;
                            $issues[] = [
                                'file' => $relPath,
                                'line' => $afterLine,
                                'severity' => 'warning',
                                'category' => 'unreachable',
                                'message' => 'Unreachable code detected after ' . $tok[1] . '.',
                            ];
                        }
                        break;
                    }
                    $j++;
                }
            }

            // D. Duplicate literal keys in short array syntax [...]
            if ($tok === '[') {
                $prev = $sig[$i - 1] ?? null;
                $prevId = is_array($prev) ? $prev[0] : null;
                $isArrayLiteral = $prev === null
                    || $prev === '=' || $prev === '(' || $prev === ',' || $prev === '[' || $prev === '=>'
                    || in_array($prevId, [T_RETURN, T_DOUBLE_ARROW, T_YIELD, T_OPEN_TAG], true);
                if ($isArrayLiteral) {
                    $seenKeys = [];
                    $depth = 1;
                    $j = $i + 1;
                    while ($j < $count && $depth > 0) {
                        $t = $sig[$j];
                        if ($t === '[' || $t === '(' || $t === '{') {
                            $depth++;
                        } elseif ($t === ']' || $t === ')' || $t === '}') {
                            $depth--;
                        } elseif ($depth === 1 && is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_LNUMBER], true)) {
                            $arrow = $sig[$j + 1] ?? null;
                            if (is_array($arrow) && $arrow[0] === T_DOUBLE_ARROW) {
                                $rawKey = $t[1];
                                if (isset($seenKeys[$rawKey])) {
                                    $issues[] = [
                                        'file' => $relPath,
                                        'line' => $t[2],
                                        'severity' => 'warning',
                                        'category' => 'duplicate_key',
                                        'message' => "Duplicate array key {$rawKey} (previous value will be overwritten).",
                                    ];
                                }
                                $seenKeys[$rawKey] = true;
                            }
                        }
                        $j++;
                    }
                }
            }

            // E. Function/method scope analysis: unused & undefined variables
            if (is_array($tok) && $tok[0] === T_FUNCTION) {
                $j = $i + 1;
                // Optional & reference or function name
                while ($j < $count && $sig[$j] !== '(' && $sig[$j] !== ';') {
                    $j++;
                }
                if (($sig[$j] ?? null) !== '(') {
                    continue;
                }

                // Parse parameter list
                $params = [];
                $depth = 1;
                $j++;
                while ($j < $count && $depth > 0) {
                    $t = $sig[$j];
                    if ($t === '(') {
                        $depth++;
                    } elseif ($t === ')') {
                        $depth--;
                    } elseif ($depth === 1 && is_array($t) && $t[0] === T_VARIABLE) {
                        $params[$t[1]] = $t[2];
                    }
                    $j++;
                }

                // Optional `use ($a, $b)` clause for closures
                $useVars = [];
                if (is_array($sig[$j] ?? null) && $sig[$j][0] === T_USE && ($sig[$j + 1] ?? null) === '(') {
                    $j += 2;
                    $depth = 1;
                    while ($j < $count && $depth > 0) {
                        $t = $sig[$j];
                        if ($t === '(') {
                            $depth++;
                        } elseif ($t === ')') {
                            $depth--;
                        } elseif (is_array($t) && $t[0] === T_VARIABLE) {
                            $useVars[$t[1]] = $t[2];
                        }
                        $j++;
                    }
                }

                // Find body opening `{` (skip return type tokens)
                while ($j < $count && $sig[$j] !== '{' && $sig[$j] !== ';') {
                    $j++;
                }
                if (($sig[$j] ?? null) !== '{') {
                    continue; // Abstract/interface method
                }

                $bodyStart = $j + 1;
                $depth = 1;
                $j++;
                while ($j < $count && $depth > 0) {
                    $t = $sig[$j];
                    if ($t === '{' || (is_array($t) && ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES))) {
                        $depth++;
                    } elseif ($t === '}') {
                        $depth--;
                    }
                    $j++;
                }
                $bodyEnd = $j - 1;

                // Analyze variable assignments vs reads inside this function body
                $assigned = [];
                $read = [];
                $hasDynamicVars = false;

                // Seed parameters and `use(...)` vars as defined
                foreach ($params as $pName => $pLine) {
                    $assigned[$pName] = ['line' => $pLine, 'is_param' => true];
                }
                foreach ($useVars as $uName => $uLine) {
                    $assigned[$uName] = ['line' => $uLine, 'is_param' => true];
                }

                for ($k = $bodyStart; $k < $bodyEnd; $k++) {
                    $t = $sig[$k];
                    $next = $sig[$k + 1] ?? null;
                    $prev = $sig[$k - 1] ?? null;

                    // Detect compact('var') or extract() / eval()
                    if (is_array($t) && $t[0] === T_STRING) {
                        $fnName = strtolower($t[1]);
                        if ($fnName === 'extract' || $fnName === 'eval' || $fnName === 'get_defined_vars') {
                            $hasDynamicVars = true;
                        }
                        if ($fnName === 'compact' && $next === '(') {
                            $c = $k + 2;
                            while ($c < $bodyEnd && $sig[$c] !== ')') {
                                if (is_array($sig[$c]) && $sig[$c][0] === T_CONSTANT_ENCAPSED_STRING) {
                                    $vName = '$' . trim($sig[$c][1], "'\"");
                                    $read[$vName] = true;
                                }
                                $c++;
                            }
                        }
                    }

                    // Double-quoted strings or heredocs with interpolated variables
                    if (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                        if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)/', $t[1], $m)) {
                            foreach ($m[0] as $iv) {
                                $read[$iv] = true;
                            }
                        }
                    }

                    if (!is_array($t) || $t[0] !== T_VARIABLE) {
                        continue;
                    }

                    $varName = $t[1];
                    $varLine = $t[2];

                    // Skip dynamic properties ($obj->$prop) and static props (Foo::$bar)
                    $prevId = is_array($prev) ? $prev[0] : null;
                    if (in_array($prevId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                        continue;
                    }

                    if (in_array($varName, $superglobals, true)) {
                        continue;
                    }

                    // Check if this variable is being assigned
                    $isAssignment = $next === '=';
                    $isCompound = is_array($next) && in_array($next[0], [
                        T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL,
                        T_CONCAT_EQUAL, T_MOD_EQUAL, T_COALESCE_EQUAL,
                    ], true);
                    $isForeachTarget = false;
                    if (is_array($prev) && ($prev[0] === T_AS || $prev[0] === T_DOUBLE_ARROW)) {
                        $bracketDepth = 0;
                        for ($b = $k - 1; $b >= max($bodyStart, $k - 16); $b--) {
                            $bt = $sig[$b];
                            if ($bt === ']') {
                                $bracketDepth++;
                                continue;
                            }
                            if ($bt === '[') {
                                if ($bracketDepth > 0) {
                                    $bracketDepth--;
                                    continue;
                                }
                                break;
                            }
                            if (is_array($bt) && $bt[0] === T_FOREACH) {
                                $isForeachTarget = true;
                                break;
                            }
                            if ($bt === ';' || $bt === '{' || $bt === '}' || (is_array($bt) && ($bt[0] === T_FN || $bt[0] === T_RETURN))) {
                                break;
                            }
                        }
                    }
                    $isCatchVar = is_array($prev) && ($prev[0] === T_STRING || $prev[0] === T_NAME_QUALIFIED || $prev[0] === T_NAME_FULLY_QUALIFIED);
                    $isGlobalOrStatic = is_array($prev) && in_array($prev[0], [T_GLOBAL, T_STATIC], true);

                    if ($isAssignment && !isset($assigned[$varName])) {
                        $assigned[$varName] = ['line' => $varLine, 'is_param' => false];
                    } elseif ($isForeachTarget || $isGlobalOrStatic) {
                        if (!isset($assigned[$varName])) {
                            $assigned[$varName] = ['line' => $varLine, 'is_param' => true];
                        }
                    } elseif ($isCatchVar) {
                        // Look back briefly for T_CATCH
                        for ($b = $k - 1; $b >= max($bodyStart, $k - 6); $b--) {
                            if (is_array($sig[$b]) && $sig[$b][0] === T_CATCH) {
                                $assigned[$varName] = ['line' => $varLine, 'is_param' => true];
                                break;
                            }
                            if ($sig[$b] === ';' || $sig[$b] === '{' || $sig[$b] === '}') {
                                break;
                            }
                        }
                        if (!isset($assigned[$varName]) && !$hasDynamicVars) {
                            $issues[] = [
                                'file' => $relPath,
                                'line' => $varLine,
                                'severity' => 'error',
                                'category' => 'undefined_var',
                                'message' => "Variable {$varName} is used before being defined.",
                            ];
                            $assigned[$varName] = ['line' => $varLine, 'is_param' => true];
                        }
                        $read[$varName] = true;
                    } elseif ($isCompound) {
                        $read[$varName] = true;
                        if (!isset($assigned[$varName]) && !$hasDynamicVars) {
                            $issues[] = [
                                'file' => $relPath,
                                'line' => $varLine,
                                'severity' => 'error',
                                'category' => 'undefined_var',
                                'message' => "Variable {$varName} is used before being defined.",
                            ];
                            $assigned[$varName] = ['line' => $varLine, 'is_param' => true];
                        }
                    } else {
                        $read[$varName] = true;
                        if (!isset($assigned[$varName]) && !$hasDynamicVars) {
                            // Ignore closure parameter declarations nested inside this body
                            $isNestedVar = ($next === ',' || $next === ')' || $next === ':');
                            $looksLikeClosureParam = false;
                            if ($isNestedVar) {
                                for ($b = $k - 1; $b >= max($bodyStart, $k - 8); $b--) {
                                    if (is_array($sig[$b]) && in_array($sig[$b][0], [T_FUNCTION, T_FN, T_USE, T_AS, T_DOUBLE_ARROW, T_CATCH], true)) {
                                        $looksLikeClosureParam = true;
                                        break;
                                    }
                                    if ($sig[$b] === ';' || $sig[$b] === '{' || $sig[$b] === '}') {
                                        break;
                                    }
                                }
                            }
                            if (!$looksLikeClosureParam) {
                                $issues[] = [
                                    'file' => $relPath,
                                    'line' => $varLine,
                                    'severity' => 'error',
                                    'category' => 'undefined_var',
                                    'message' => "Variable {$varName} is used before being defined.",
                                ];
                                $assigned[$varName] = ['line' => $varLine, 'is_param' => true];
                            }
                        }
                    }
                }

                // Report local variables that were assigned but never read
                if (!$hasDynamicVars) {
                    foreach ($assigned as $varName => $meta) {
                        if ($meta['is_param']) {
                            continue;
                        }
                        if (str_starts_with($varName, '$_')) {
                            continue; // Intentional throwaway like $_ or $_unused
                        }
                        if (!isset($read[$varName])) {
                            $issues[] = [
                                'file' => $relPath,
                                'line' => $meta['line'],
                                'severity' => 'warning',
                                'category' => 'unused_var',
                                'message' => "Variable {$varName} is assigned but never used.",
                            ];
                        }
                    }
                }
            }
        }

        return $issues;
    }

    /**
     * Cross-component analysis:
     *  - Routes referencing [Controller::class, 'method'] must resolve to an existing file & method.
     *  - view('name') calls in controllers/routes must reference an existing file in views/.
     *
     * @param string[] $files
     * @return array<int, array{file: string, line: int, severity: string, category: string, message: string}>
     */
    private function analyzeCrossComponent(array $files): array
    {
        $issues = [];

        // Index available controller methods from app/Controllers
        $controllers = [];
        $viewFiles = [];

        foreach ($files as $absPath) {
            $rel = $this->relativePath($absPath);
            if (str_starts_with($rel, 'views/') && str_ends_with($rel, '.php')) {
                $viewName = substr($rel, 6, -4); // strip views/ and .php
                $viewFiles[$viewName] = true;
                // Also register template-relative view names (views/templates/{tpl}/{name}.php)
                if (preg_match('#^templates/[^/]+/(.+)$#', $viewName, $m)) {
                    $viewFiles[$m[1]] = true;
                }
            } elseif (str_starts_with($rel, 'app/Controllers/') && str_ends_with($rel, '.php')) {
                $code = (string) @file_get_contents($absPath);
                $short = pathinfo($rel, PATHINFO_FILENAME);
                $fqcn = '';
                if (preg_match('/^\s*namespace\s+([^;]+);/m', $code, $ns)) {
                    $fqcn = trim($ns[1]) . '\\' . $short;
                }
                preg_match_all('/\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $code, $mm);
                $methods = array_flip(array_map('strtolower', $mm[1] ?? []));
                $controllers[$short] = $methods;
                if ($fqcn !== '') {
                    $controllers[ltrim($fqcn, '\\')] = $methods;
                }
            }
        }

        // Check routes/*.php for [Controller::class, 'method'] references
        foreach ($files as $absPath) {
            $rel = $this->relativePath($absPath);
            if (!str_starts_with($rel, 'routes/') && !str_starts_with($rel, 'app/Controllers/')) {
                continue;
            }
            $code = (string) @file_get_contents($absPath);
            $codeNoComments = $this->stripCommentsKeepLines($code);

            if (str_starts_with($rel, 'routes/')) {
                // Capture `use App\Controllers\FooController;` aliases
                $imports = [];
                if (preg_match_all('/^\s*use\s+([A-Za-z0-9_\\\\]+)(?:\s+as\s+([A-Za-z0-9_]+))?\s*;/m', $codeNoComments, $im, PREG_SET_ORDER)) {
                    foreach ($im as $row) {
                        $fq = ltrim($row[1], '\\');
                        $alias = $row[2] ?? basename(str_replace('\\', '/', $fq));
                        $imports[$alias] = $fq;
                    }
                }

                if (preg_match_all('/\[\s*([A-Za-z0-9_\\\\]+)::class\s*,\s*[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]\s*\]/', $codeNoComments, $rm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                    foreach ($rm as $row) {
                        $rawClass = ltrim($row[1][0], '\\');
                        $method = $row[2][0];
                        $line = $this->lineOfOffset($codeNoComments, (int) $row[0][1]);
                        $resolved = $imports[$rawClass] ?? $rawClass;

                        if (!str_contains($resolved, 'Controller') && !isset($controllers[$resolved]) && !isset($controllers[$rawClass])) {
                            continue;
                        }

                        $map = $controllers[$resolved] ?? ($controllers[$rawClass] ?? null);
                        if ($map === null) {
                            $issues[] = [
                                'file' => $rel,
                                'line' => $line,
                                'severity' => 'error',
                                'category' => 'route',
                                'message' => "Route target controller '{$resolved}' was not found in app/Controllers/.",
                            ];
                        } elseif (!isset($map[strtolower($method)]) && !(class_exists($resolved) && method_exists($resolved, $method))) {
                            $issues[] = [
                                'file' => $rel,
                                'line' => $line,
                                'severity' => 'error',
                                'category' => 'route',
                                'message' => "Route target method '{$resolved}::{$method}()' does not exist.",
                            ];
                        }
                    }
                }
            }

            // Cross-component check: view('foo') / render('foo') referencing missing templates
            if (preg_match_all('/\b(?:view|render)\s*\(\s*[\'"]([A-Za-z0-9_\/.\-]+)[\'"]/', $codeNoComments, $vm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($vm as $row) {
                    $name = str_replace('.', '/', ltrim($row[1][0], '/'));
                    $line = $this->lineOfOffset($codeNoComments, (int) $row[0][1]);
                    if (!isset($viewFiles[$name])) {
                        $issues[] = [
                            'file' => $rel,
                            'line' => $line,
                            'severity' => 'warning',
                            'category' => 'view_ref',
                            'message' => "View template '{$row[1][0]}' was not found under views/.",
                        ];
                    }
                }
            }
        }

        return $issues;
    }

    /**
     * Replace PHP comments with matching newlines so line numbers stay accurate.
     */
    private function stripCommentsKeepLines(string $code): string
    {
        $out = '';
        foreach (token_get_all($code) as $tok) {
            if (is_array($tok)) {
                if ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) {
                    $out .= str_repeat("\n", substr_count($tok[1], "\n"));
                } else {
                    $out .= $tok[1];
                }
            } else {
                $out .= $tok;
            }
        }
        return $out;
    }

    /**
     * Attach a compact 3-line source excerpt (with line numbers) and a direct fix hint to each issue.
     *
     * @param array<int, array<string, mixed>> $issues
     * @return array<int, array<string, mixed>>
     */
    private function enrichIssuesWithSnippets(array $issues): array
    {
        $fileLines = [];
        foreach ($issues as &$issue) {
            $rel = (string) ($issue['file'] ?? '');
            $line = (int) ($issue['line'] ?? 0);

            if ($rel !== '' && $line > 0) {
                if (!array_key_exists($rel, $fileLines)) {
                    $abs = $this->rootDir . '/' . $rel;
                    $content = is_file($abs) ? @file_get_contents($abs) : false;
                    $fileLines[$rel] = $content !== false ? (preg_split('/\R/', $content) ?: []) : [];
                }
                $lines = $fileLines[$rel];
                if (!empty($lines)) {
                    $start = max(1, $line - 1);
                    $end = min(count($lines), $line + 1);
                    $excerpt = [];
                    for ($n = $start; $n <= $end; $n++) {
                        $excerpt[] = [
                            'num' => $n,
                            'code' => $lines[$n - 1] ?? '',
                            'focus' => $n === $line,
                        ];
                    }
                    $issue['snippet'] = $excerpt;
                }
            }

            if (empty($issue['hint'])) {
                $issue['hint'] = $this->defaultHint((string) ($issue['category'] ?? ''));
            }
        }
        unset($issue);

        return $issues;
    }

    private function defaultHint(string $category): string
    {
        return match ($category) {
            'syntax' => 'Check for a missing semicolon, bracket, parenthesis, or quote on or right before this line.',
            'namespace' => 'Update the namespace declaration to match the file path under app/.',
            'psr4' => 'Rename the class (or file) so the class name exactly matches the filename.',
            'view' => 'Close or balance the view directive (e.g. @if/@endif, @foreach/@endforeach, @section/@endsection).',
            'view_ref' => 'Create the missing view file under views/ or fix the template name passed to view()/render().',
            'route' => 'Point the route to an existing controller class and public method in app/Controllers/.',
            'model' => 'Define protected array $fillable = [...], static tableName(), and primaryKey() on the model.',
            'unused_var' => 'Remove this variable, use it, or prefix it with $_ if it is intentionally ignored.',
            'undefined_var' => 'Initialize or pass this variable before reading it (or fix a typo in the variable name).',
            'unreachable' => 'Remove this line or move it before the return/throw/break/continue statement.',
            'duplicate_key' => 'Rename or remove the duplicate key so earlier values are not silently overwritten.',
            'debug' => 'Remove this debug call before deploying to production.',
            'perf' => 'Replace ::all() with pagination, limit(), or getArrays() to avoid loading the entire table.',
            'security' => "Avoid passing user input directly to shell/eval functions; pass ['allowed_classes' => false] to unserialize().",
            default => '',
        };
    }

    /**
     * Format a compile report for CLI output.
     *
     * @param array<string, mixed> $report
     */
    public static function formatCliReport(array $report): string
    {
        $lines = [];
        $errors = (int) ($report['error_count'] ?? 0);
        $warnings = (int) ($report['warning_count'] ?? 0);
        $scanned = (int) ($report['files_scanned'] ?? 0);
        $cached = (int) ($report['files_cached'] ?? 0);
        $ms = (float) ($report['duration_ms'] ?? 0);

        if ($errors === 0 && $warnings === 0) {
            $lines[] = "  [Spark] All clear! No errors or warnings found.";
        } elseif ($errors === 0) {
            $lines[] = "  [Spark] Compiled with {$warnings} warning(s).";
        } else {
            $lines[] = "  [Spark] Build stopped: {$errors} error(s), {$warnings} warning(s).";
        }

        $lines[] = sprintf('  Scanned: %d changed, %d cached  |  Time: %.2f ms', $scanned, $cached, $ms);

        $issues = (array) ($report['issues'] ?? []);
        if (!empty($issues)) {
            $lines[] = '';
            foreach ($issues as $issue) {
                $sev = strtoupper((string) ($issue['severity'] ?? 'error'));
                $cat = strtoupper((string) ($issue['category'] ?? 'check'));
                $file = (string) ($issue['file'] ?? '');
                $line = (int) ($issue['line'] ?? 0);
                $msg = (string) ($issue['message'] ?? '');
                $hint = (string) ($issue['hint'] ?? '');
                $tag = $sev === 'ERROR' ? 'ERROR' : 'WARN ';
                $loc = $line > 0 ? "{$file}:{$line}" : $file;
                $lines[] = "  [{$tag}] [{$cat}] {$loc}";
                $lines[] = "          {$msg}";

                foreach ((array) ($issue['snippet'] ?? []) as $sLine) {
                    $marker = !empty($sLine['focus']) ? '>' : ' ';
                    $num = str_pad((string) ($sLine['num'] ?? ''), 4, ' ', STR_PAD_LEFT);
                    $codeText = rtrim((string) ($sLine['code'] ?? ''));
                    $lines[] = "       {$marker} {$num} | {$codeText}";
                }

                if ($hint !== '') {
                    $lines[] = "          Fix: {$hint}";
                }
                $lines[] = '';
            }
        }

        return implode("\n", $lines) . "\n";
    }

    private function relativePath(string $absPath): string
    {
        $normalizedRoot = str_replace('\\', '/', $this->rootDir) . '/';
        $normalizedPath = str_replace('\\', '/', $absPath);
        return str_starts_with($normalizedPath, $normalizedRoot)
            ? substr($normalizedPath, strlen($normalizedRoot))
            : $normalizedPath;
    }

    private function lineOfOffset(string $code, int $offset): int
    {
        return substr_count(substr($code, 0, max(0, $offset)), "\n") + 1;
    }

    /**
     * @return array<string, array{mtime: int, size: int, hash?: string, issues: array}>
     */
    private function loadCache(): array
    {
        $file = $this->cachePath();
        if (!is_file($file)) {
            return [];
        }
        $data = @include $file;
        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, array{mtime: int, size: int, hash?: string, issues: array}> $cache
     */
    private function saveCache(array $cache): void
    {
        $file = $this->cachePath();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, "<?php\nreturn " . var_export($cache, true) . ";\n", LOCK_EX) !== false) {
            @rename($tmp, $file);
        }
    }

    /**
     * @param array<string, mixed> $report
     */
    private function saveReport(array $report): void
    {
        $file = $this->reportPath();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
            @rename($tmp, $file);
        }
    }
}
