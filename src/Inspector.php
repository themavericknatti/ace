<?php

namespace Ace;

/**
 * Read-only, source-based application diagnostics for the Ace CLI.
 *
 * Findings are heuristic where PHP's dynamic behavior prevents a definitive
 * static answer. The inspector never loads application classes or config files.
 */
class Inspector
{
    private string $root;
    private array $findings = [];
    private array $sources = [];
    private array $appClasses = [];

    public function __construct(string $root)
    {
        $this->root = rtrim($root, DIRECTORY_SEPARATOR);
    }

    /**
     * Analyze the project and return a stable, machine-readable report.
     *
     * @return array{summary: array{total: int, by_severity: array<string, int>}, findings: array<int, array<string, mixed>>}
     */
    public function inspect(): array
    {
        $this->findings = [];
        $this->sources = [];
        $this->appClasses = [];

        foreach (['app', 'routes', 'src', 'config', 'views'] as $directory) {
            foreach ($this->phpFiles($directory) as $file) {
                $this->sources[$file] = $this->readSource($file);
            }
        }
        foreach ($this->configurationFiles() as $file) {
            $this->sources[$file] = $this->readSource($file);
        }

        $this->discoverApplicationClasses();
        $this->inspectRoutes();
        $this->inspectRelationships();
        $this->inspectViews();
        $this->inspectDependencyCycles();
        $this->inspectUnusedCode();
        $this->inspectQueries();
        $this->inspectDuplicateMethods();
        $this->inspectArchitecture();
        $this->inspectConfiguration();

        usort($this->findings, static function (array $left, array $right): int {
            return [$left['category'], $left['file'], $left['line'] ?? 0, $left['message']]
                <=> [$right['category'], $right['file'], $right['line'] ?? 0, $right['message']];
        });

        $bySeverity = ['error' => 0, 'warning' => 0, 'suggestion' => 0];
        foreach ($this->findings as $finding) {
            $bySeverity[$finding['severity']]++;
        }

        return [
            'summary' => ['total' => count($this->findings), 'by_severity' => $bySeverity],
            'findings' => $this->findings,
        ];
    }

    public static function format(array $report): string
    {
        $summary = $report['summary'] ?? [];
        $counts = $summary['by_severity'] ?? [];
        $out = 'Ace Inspection (' . (int) ($summary['total'] ?? 0) . ' finding(s))' . "\n";
        $out .= str_repeat('=', 28) . "\n";
        $out .= sprintf(
            "Errors: %d  Warnings: %d  Suggestions: %d\n",
            $counts['error'] ?? 0,
            $counts['warning'] ?? 0,
            $counts['suggestion'] ?? 0
        );

        foreach ($report['findings'] ?? [] as $finding) {
            $location = $finding['file'] ?: '(project)';
            if (!empty($finding['line'])) {
                $location .= ':' . $finding['line'];
            }
            $out .= sprintf(
                "\n[%s] %s — %s\n  %s\n",
                strtoupper($finding['severity']),
                $finding['category'],
                $location,
                $finding['message']
            );
            if (!empty($finding['suggestion'])) {
                $out .= '  Suggestion: ' . $finding['suggestion'] . "\n";
            }
        }

        if (empty($report['findings'])) {
            $out .= "\nNo statically detectable issues found.\n";
        }

        return $out;
    }

    public static function toJson(array $report): string
    {
        return json_encode(
            $report,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }

    private function discoverApplicationClasses(): void
    {
        foreach ($this->sources as $file => $source) {
            if (!str_starts_with($file, 'app' . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $namespace = $this->namespaceOf($source);
            if (preg_match_all('/\b(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/', $source, $matches)) {
                foreach ($matches[1] as $shortName) {
                    $this->appClasses[$namespace . '\\' . $shortName] = $file;
                }
            }
        }
    }

    private function inspectRoutes(): void
    {
        $routeActions = [];
        $allSource = implode("\n", $this->sources);

        foreach ($this->sources as $file => $source) {
            if (!str_starts_with($file, 'routes' . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $imports = $this->importsOf($source);
            $routePattern = '~\$router\s*->\s*(?:get|post|put|patch|delete|head|options|match)\s*\(\s*([\'\"])(.*?)\1\s*,\s*\[\s*([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)\s*::\s*class\s*,\s*([\'\"])([A-Za-z_][A-Za-z0-9_]*)\4\s*\]~s';
            if (preg_match_all($routePattern, $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[3] as $index => $classMatch) {
                    $class = $this->resolveClass($classMatch[0], $imports, $this->namespaceOf($source));
                    $method = $matches[5][$index][0];
                    $routeActions[$class][$method] = true;
                    $line = $this->lineAt($source, $classMatch[1]);
                    $controllerFile = $this->appClasses[$class] ?? null;
                    if ($controllerFile === null) {
                        $this->add('routes', 'error', $file, $line, "Route references controller [{$class}], but no matching app class was found.");
                    } else {
                        $methods = $this->declaredMethods($this->sources[$controllerFile] ?? '');
                        if (!isset($methods[$method])) {
                            $this->add('routes', 'warning', $file, $line, "Route targets [{$class}@{$method}], but that method was not found in the controller source.", 'Check the controller action name or whether it is inherited/dynamically provided.');
                        }
                    }
                }
            }

            $invokablePattern = '~\$router\s*->\s*(?:get|post|put|patch|delete|head|options)\s*\(\s*([\'\"])(.*?)\1\s*,\s*([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)\s*::\s*class\s*\)~s';
            if (preg_match_all($invokablePattern, $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[3] as $classMatch) {
                    $class = $this->resolveClass($classMatch[0], $imports, $this->namespaceOf($source));
                    $routeActions[$class]['__invoke'] = true;
                    $controllerFile = $this->appClasses[$class] ?? null;
                    if ($controllerFile === null) {
                        $this->add('routes', 'error', $file, $this->lineAt($source, $classMatch[1]), "Invokable route references [{$class}], but no matching app class was found.");
                    } elseif (!isset($this->declaredMethods($this->sources[$controllerFile] ?? '')['__invoke'])) {
                        $this->add('routes', 'warning', $file, $this->lineAt($source, $classMatch[1]), "Invokable route targets [{$class}], but its __invoke() method was not found in the controller source.", 'Add __invoke() or register an explicit controller action.');
                    }
                }
            }

            if (preg_match_all('/->name\s*\(\s*([\'\"])([^\'\"]+)\1\s*\)/', $source, $namedRoutes, PREG_OFFSET_CAPTURE)) {
                foreach ($namedRoutes[2] as $nameMatch) {
                    $name = $nameMatch[0];
                    if (!preg_match('/\broute\s*\(\s*([\'\"])' . preg_quote($name, '/') . '\1/', $allSource)) {
                        $this->add('routes', 'suggestion', $file, $this->lineAt($source, $nameMatch[1]), "Named route [{$name}] has no statically detectable internal reference.", 'It may still be used by external clients or dynamic route generation.');
                    }
                }
            }
        }

        $applicationSources = array_filter(
            $this->sources,
            static fn(string $file): bool => str_starts_with($file, 'app' . DIRECTORY_SEPARATOR),
            ARRAY_FILTER_USE_KEY
        );
        $applicationText = implode("\n", $applicationSources);

        foreach ($this->appClasses as $class => $file) {
            if (!str_starts_with($file, 'app' . DIRECTORY_SEPARATOR . 'Controllers' . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $short = substr($class, strrpos($class, '\\') + 1);
            $otherText = str_replace($this->sources[$file] ?? '', '', $applicationText);
            $otherReferences = preg_match('/\b' . preg_quote($short, '/') . '\b/', $otherText) === 1;
            if (!isset($routeActions[$class]) && !$otherReferences) {
                $this->add('controllers', 'suggestion', $file, null, "Controller [{$class}] has no statically detectable route or app-code reference.", 'Confirm it is intentionally unused; dynamic registration cannot be inferred.');
            }

            $source = $this->sources[$file] ?? '';
            $methods = $this->declaredMethods($source);
            foreach ($methods as $method => $methodLine) {
                if (str_starts_with($method, '__') || isset($routeActions[$class][$method])) {
                    continue;
                }
                $methodUsePattern = '~(?:->|::)\s*' . preg_quote($method, '~') . '\s*\(~';
                if (!preg_match($methodUsePattern, $applicationText)) {
                    $this->add('controllers', 'suggestion', $file, $methodLine, "Controller method [{$class}@{$method}] is not referenced by a route or statically visible app call.", 'Public actions may be invoked dynamically, so verify before removing it.');
                }
            }
        }
    }

    private function inspectRelationships(): void
    {
        $modelRoot = 'app' . DIRECTORY_SEPARATOR . 'Models' . DIRECTORY_SEPARATOR;
        $modelClasses = [];
        foreach ($this->appClasses as $class => $file) {
            if (str_starts_with($file, $modelRoot)) {
                $modelClasses[$class] = $file;
            }
        }

        $pattern = '~->\s*(?:hasOne|hasMany|belongsTo|belongsToMany|morphOne|morphMany|morphTo|morphToMany|morphedByMany)\s*\(\s*(?:([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)\s*::\s*class|([\'\"])([^\'\"]+)\2)~';
        foreach ($modelClasses as $modelClass => $file) {
            $source = $this->sources[$file] ?? '';
            $imports = $this->importsOf($source);
            if (!preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($matches[0] as $index => $wholeMatch) {
                $targetName = $matches[1][$index][0] !== ''
                    ? $matches[1][$index][0]
                    : ($matches[3][$index][0] ?? '');
                if ($targetName === '') {
                    continue;
                }
                $target = $this->resolveClass($targetName, $imports, $this->namespaceOf($source));
                if (!str_contains($target, '\\')) {
                    $target = 'App\\Models\\' . $target;
                }
                if (!isset($modelClasses[$target])) {
                    $this->add('relationships', 'warning', $file, $this->lineAt($source, $wholeMatch[1]), "Relationship in [{$modelClass}] points to model [{$target}], but that model class was not found.", 'Verify the related model namespace, class name, and autoload location.');
                }
            }
        }
    }

    private function inspectViews(): void
    {
        $references = [];
        foreach ($this->sources as $file => $source) {
            if ($file === 'src' . DIRECTORY_SEPARATOR . 'View.php') {
                continue;
            }

            if (preg_match_all('/(?:->render|\bview)\s*\(\s*([\'\"])([^\'\"]+)\1/', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[2] as $index => $viewMatch) {
                    $references[] = [$file, $source, $viewMatch[0], $matches[0][$index][1]];
                }
            }

            $directives = [
                '/@(include|includeIf|extends|component)\s*\(\s*([\'\"])([^\'\"]+)\2/' => 3,
                '/@includeWhen\s*\([^,]+,\s*([\'\"])([^\'\"]+)\1/' => 2,
                '/@each\s*\(\s*([\'\"])([^\'\"]+)\1/' => 2,
            ];
            foreach ($directives as $directivePattern => $viewGroup) {
                if (!preg_match_all($directivePattern, $source, $matches, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                foreach ($matches[$viewGroup] as $viewMatch) {
                    $references[] = [$file, $source, $viewMatch[0], $viewMatch[1]];
                }
            }
        }

        $reported = [];
        foreach ($references as [$file, $source, $view, $offset]) {
            $relative = str_replace(['.', '/'], DIRECTORY_SEPARATOR, trim($view, "\\/"));
            $candidate = $this->root . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . $relative . '.php';
            if (is_file($candidate)) {
                continue;
            }
            $key = $file . ':' . $view;
            if (isset($reported[$key])) {
                continue;
            }
            $reported[$key] = true;
            $this->add('views', 'error', $file, $this->lineAt($source, $offset), "View [{$view}] is referenced but no matching views/{$relative}.php file exists.", 'Create the view or correct the view name/path.');
        }
    }

    private function inspectDependencyCycles(): void
    {
        $graph = [];
        $edgeLocations = [];
        foreach ($this->appClasses as $class => $file) {
            $source = $this->sources[$file] ?? '';
            $graph[$class] = [];
            if (preg_match_all('/^\s*use\s+(?!function\b|const\b)([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)(?:\s+as\s+[A-Za-z_][A-Za-z0-9_]*)?\s*;/m', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[1] as $import) {
                    $target = ltrim($import[0], '\\');
                    if (isset($this->appClasses[$target]) && $target !== $class) {
                        $graph[$class][] = $target;
                        $edgeLocations[$class . '>' . $target] = [$file, $this->lineAt($source, $import[1])];
                    }
                }
            }
        }

        $visited = [];
        $active = [];
        $stack = [];
        $reported = [];
        $visit = function (string $node) use (&$visit, &$visited, &$active, &$stack, &$reported, $graph, $edgeLocations): void {
            $active[$node] = count($stack);
            $stack[] = $node;
            foreach ($graph[$node] ?? [] as $next) {
                if (isset($active[$next])) {
                    $cycle = array_slice($stack, $active[$next]);
                    $cycle[] = $next;
                    $unique = array_slice($cycle, 0, -1);
                    sort($unique);
                    $key = implode('|', $unique);
                    if (!isset($reported[$key])) {
                        $reported[$key] = true;
                        [$file, $line] = $edgeLocations[$node . '>' . $next] ?? ['', null];
                        $this->add('dependencies', 'warning', $file, $line, 'Circular app dependency detected: ' . implode(' -> ', $cycle) . '.', 'Move shared behavior to a lower-level component or invert one dependency.');
                    }
                } elseif (!isset($visited[$next])) {
                    $visit($next);
                }
            }
            array_pop($stack);
            unset($active[$node]);
            $visited[$node] = true;
        };

        foreach (array_keys($graph) as $class) {
            if (!isset($visited[$class])) {
                $visit($class);
            }
        }
    }

    private function inspectUnusedCode(): void
    {
        $appSources = array_filter(
            $this->sources,
            static fn(string $file): bool => str_starts_with($file, 'app' . DIRECTORY_SEPARATOR),
            ARRAY_FILTER_USE_KEY
        );
        $allAppText = implode("\n", $appSources);

        foreach ($this->appClasses as $class => $file) {
            $short = substr($class, strrpos($class, '\\') + 1);
            if (str_starts_with($file, 'app' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR)) {
                $pattern = '/\b' . preg_quote($short, '/') . '\b/';
                $ownSource = $this->sources[$file] ?? '';
                $otherText = str_replace($ownSource, '', $allAppText);
                if (!preg_match($pattern, $otherText)) {
                    $this->add('services', 'suggestion', $file, null, "Service [{$class}] has no statically detectable app-code reference.", 'Check container bindings, configuration-driven resolution, and dynamic calls before removing it.');
                }
            }
        }
    }

    private function inspectQueries(): void
    {
        foreach ($this->sources as $file => $source) {
            if (!str_starts_with($file, 'app' . DIRECTORY_SEPARATOR)) {
                continue;
            }

            foreach ($this->foreachBodies($source) as [$body, $offset]) {
                if (preg_match('/->\s*(?:get|first|find|findOrFail|count|exists|paginate|simplePaginate)\s*\(/', $body)) {
                    $this->add('queries', 'warning', $file, $this->lineAt($source, $offset), 'A database-style query call appears inside a foreach body and may execute once per item.', 'Move the query out of the loop or eager-load the required relation; verify with query logging.');
                }
            }
        }
    }

    private function inspectDuplicateMethods(): void
    {
        $bodies = [];
        foreach ($this->sources as $file => $source) {
            if (!str_starts_with($file, 'app' . DIRECTORY_SEPARATOR)) {
                continue;
            }
            foreach ($this->namedMethodBodies($source) as $method) {
                if (strlen($method['body']) < 100) {
                    continue;
                }
                $hash = hash('sha256', $method['body']);
                $bodies[$hash][] = [$file, $method['name'], $method['line']];
            }
        }

        foreach ($bodies as $duplicates) {
            if (count($duplicates) < 2) {
                continue;
            }
            $firstFile = $duplicates[0][0];
            foreach (array_slice($duplicates, 1) as [$file, $method, $line]) {
                if ($file === $firstFile) {
                    continue;
                }
                $this->add('duplicates', 'suggestion', $file, $line, "Method [{$method}] has an exact body match in {$firstFile}.", 'Consider extracting the shared behavior if both methods should evolve together.');
            }
        }
    }

    private function inspectArchitecture(): void
    {
        foreach ($this->appClasses as $class => $file) {
            if (!str_starts_with($file, 'app' . DIRECTORY_SEPARATOR . 'Controllers' . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $source = $this->sources[$file] ?? '';
            $lineCount = substr_count($source, "\n") + 1;
            $queryCount = preg_match_all('/::\s*(?:query|find|findOrFail|create|where)\s*\(/', $source);
            if ($lineCount >= 250 || $queryCount >= 4) {
                $this->add('architecture', 'suggestion', $file, null, "Controller [{$class}] is {$lineCount} lines long and contains {$queryCount} model/query entry point(s).", 'Consider extracting cohesive business workflows into an application service or repository.');
            }
        }
    }

    private function inspectConfiguration(): void
    {
        $runtimeSources = [];
        foreach ($this->sources as $file => $source) {
            if (str_starts_with($file, 'config' . DIRECTORY_SEPARATOR)) {
                continue;
            }
            if (str_starts_with($file, 'app' . DIRECTORY_SEPARATOR)
                || str_starts_with($file, 'routes' . DIRECTORY_SEPARATOR)
                || str_starts_with($file, 'src' . DIRECTORY_SEPARATOR)) {
                $runtimeSources[] = $source;
            }
        }
        $runtimeText = implode("\n", $runtimeSources);

        foreach ($this->configurationFiles() as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            if (!preg_match('/\b' . preg_quote($name, '/') . '\b/', $runtimeText)) {
                $this->add('configuration', 'suggestion', $file, null, "Configuration file [{$name}] has no statically detectable reference in app, routes, or framework source.", 'Configuration may be loaded or accessed dynamically; verify before deleting it.');
            }
        }
    }

    private function declaredMethods(string $source): array
    {
        $methods = [];
        if (preg_match_all('/\b(?:public|protected|private)\s+(?:static\s+)?function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $source, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[1] as $match) {
                $methods[$match[0]] = $this->lineAt($source, $match[1]);
            }
        }
        return $methods;
    }

    private function namedMethodBodies(string $source): array
    {
        $tokens = token_get_all($source);
        $results = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }
            $startLine = $tokens[$i][2];
            $cursor = $i + 1;
            while ($cursor < $count && is_array($tokens[$cursor]) && in_array($tokens[$cursor][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $cursor++;
            }
            if (($tokens[$cursor] ?? null) === '&') {
                $cursor++;
            }
            if (!is_array($tokens[$cursor] ?? null) || $tokens[$cursor][0] !== T_STRING) {
                continue;
            }
            $name = $tokens[$cursor][1];
            $bodyStart = $cursor;
            while ($bodyStart < $count && $tokens[$bodyStart] !== '{' && $tokens[$bodyStart] !== ';') {
                $bodyStart++;
            }
            if (($tokens[$bodyStart] ?? null) !== '{') {
                continue;
            }
            $depth = 0;
            $body = '';
            for ($end = $bodyStart; $end < $count; $end++) {
                $token = $tokens[$end];
                if ($token === '{') {
                    $depth++;
                } elseif ($token === '}') {
                    $depth--;
                }
                if (is_array($token)) {
                    if (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        $body .= $token[1];
                    }
                } else {
                    $body .= $token;
                }
                if ($depth === 0) {
                    break;
                }
            }
            $results[] = ['name' => $name, 'body' => $body, 'line' => $startLine];
        }
        return $results;
    }

    private function foreachBodies(string $source): array
    {
        $tokens = token_get_all($source);
        $results = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FOREACH) {
                continue;
            }
            $open = $i + 1;
            $parenDepth = 0;
            while ($open < $count) {
                $text = is_array($tokens[$open]) ? $tokens[$open][1] : $tokens[$open];
                if ($text === '(') {
                    $parenDepth++;
                } elseif ($text === ')') {
                    $parenDepth--;
                    if ($parenDepth === 0) {
                        $open++;
                        break;
                    }
                }
                $open++;
            }
            while ($open < $count && $tokens[$open] !== '{' && $tokens[$open] !== ':') {
                $open++;
            }
            if (($tokens[$open] ?? null) !== '{') {
                continue;
            }
            $depth = 1;
            $body = '';
            for ($end = $open + 1; $end < $count && $depth > 0; $end++) {
                $token = $tokens[$end];
                if ($token === '{') {
                    $depth++;
                } elseif ($token === '}') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
                $body .= is_array($token) ? $token[1] : $token;
            }
            $line = is_array($tokens[$i]) ? $tokens[$i][2] : 1;
            $results[] = [$body, $this->offsetAtLine($source, $line)];
        }
        return $results;
    }

    private function importsOf(string $source): array
    {
        $imports = [];
        if (preg_match_all('/^\s*use\s+(?!function\b|const\b)([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)(?:\s+as\s+([A-Za-z_][A-Za-z0-9_]*))?\s*;/m', $source, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $class = ltrim($match[1], '\\');
                $alias = $match[2] ?? substr($class, strrpos($class, '\\') + 1);
                $imports[$alias] = $class;
            }
        }
        return $imports;
    }

    private function resolveClass(string $name, array $imports, string $namespace): string
    {
        $name = trim($name, "\\ \t\n\r\0\x0B");
        if (isset($imports[$name])) {
            return $imports[$name];
        }
        if (str_contains($name, '\\')) {
            return $name;
        }
        return $namespace === '' ? $name : $namespace . '\\' . $name;
    }

    private function namespaceOf(string $source): string
    {
        return preg_match('/\bnamespace\s+([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)\s*[;{]/', $source, $match)
            ? trim($match[1], '\\')
            : '';
    }

    private function phpFiles(string $directory): array
    {
        $absolute = $this->root . DIRECTORY_SEPARATOR . $directory;
        if (!is_dir($absolute)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($absolute, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            if (!$entry->isFile() || strtolower($entry->getExtension()) !== 'php') {
                continue;
            }
            $files[] = substr($entry->getPathname(), strlen($this->root) + 1);
        }
        sort($files);
        return $files;
    }

    private function configurationFiles(): array
    {
        $absolute = $this->root . DIRECTORY_SEPARATOR . 'config';
        if (!is_dir($absolute)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($absolute, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            if (!$entry->isFile() || !in_array(strtolower($entry->getExtension()), ['php', 'json'], true)) {
                continue;
            }
            $files[] = substr($entry->getPathname(), strlen($this->root) + 1);
        }
        sort($files);
        return $files;
    }

    private function readSource(string $relativePath): string
    {
        $contents = @file_get_contents($this->root . DIRECTORY_SEPARATOR . $relativePath);
        if (!is_string($contents)) {
            return '';
        }

        $clean = '';
        foreach (token_get_all($contents) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $clean .= str_repeat("\n", substr_count($token[1], "\n"));
                } else {
                    $clean .= $token[1];
                }
            } else {
                $clean .= $token;
            }
        }
        return $clean;
    }

    private function lineAt(string $source, int $offset): int
    {
        return substr_count(substr($source, 0, max(0, $offset)), "\n") + 1;
    }

    private function offsetAtLine(string $source, int $line): int
    {
        if ($line <= 1) {
            return 0;
        }
        $offset = 0;
        for ($current = 1; $current < $line; $current++) {
            $next = strpos($source, "\n", $offset);
            if ($next === false) {
                return strlen($source);
            }
            $offset = $next + 1;
        }
        return $offset;
    }

    private function add(string $category, string $severity, string $file, ?int $line, string $message, ?string $suggestion = null): void
    {
        $finding = [
            'category' => $category,
            'severity' => $severity,
            'file' => str_replace(DIRECTORY_SEPARATOR, '/', $file),
            'line' => $line,
            'message' => $message,
        ];
        if ($suggestion !== null) {
            $finding['suggestion'] = $suggestion;
        }
        $key = implode('|', [$category, $severity, $finding['file'], $line ?? 0, $message]);
        foreach ($this->findings as $existing) {
            $existingKey = implode('|', [$existing['category'], $existing['severity'], $existing['file'], $existing['line'] ?? 0, $existing['message']]);
            if ($existingKey === $key) {
                return;
            }
        }
        $this->findings[] = $finding;
    }
}