<?php

namespace Ace\Ui;

use Ace\Exceptions\AuthorizationException;
use Ace\Exceptions\ModelNotFoundException;
use Ace\Exceptions\ValidationException;
use Ace\Exceptions\ViteManifestException;

/**
 * ErrorExplainer — Translates runtime exceptions into plain-English descriptions,
 * actionable fix suggestions, and fuzzy "Did you mean...?" matches.
 */
class ErrorExplainer
{
    /**
     * Explain a throwable with a title, plain-English description, suggestions, and optional CLI command.
     *
     * @return array{title: string, description: string, suggestions: string[], command: ?string}|null
     */
    public static function explain(\Throwable $exception): ?array
    {
        $hints = self::analyze($exception);
        return $hints[0] ?? null;
    }

    /**
     * Return all matching solutions in the `[['title' => ..., 'action' => ...]]` format
     * consumed by Ace's error views (e.g. views/errors/500.php).
     *
     * @return array<int, array{title: string, action: string, command?: string}>
     */
    public static function hints(\Throwable $exception): array
    {
        $out = [];
        foreach (self::analyze($exception) as $solution) {
            $action = $solution['description'];
            if (!empty($solution['suggestions'])) {
                $action .= ' ' . implode(' ', $solution['suggestions']);
            }
            if (!empty($solution['command'])) {
                $action .= ' Command: `' . $solution['command'] . '`.';
            }
            $entry = [
                'title' => $solution['title'],
                'action' => trim($action),
            ];
            if (!empty($solution['command'])) {
                $entry['command'] = $solution['command'];
            }
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * @return array<int, array{title: string, description: string, suggestions: string[], command: ?string}>
     */
    private static function analyze(\Throwable $exception): array
    {
        $solutions = [];
        $msg = $exception->getMessage();

        // 1. Known Ace exceptions
        if ($exception instanceof ModelNotFoundException) {
            $solutions[] = [
                'title' => 'Record Not Found',
                'description' => 'The requested database record does not exist or may have been soft-deleted.',
                'suggestions' => ['Verify the ID/route parameter or handle missing records before calling findOrFail().'],
                'command' => null,
            ];
        } elseif ($exception instanceof ValidationException) {
            $solutions[] = [
                'title' => 'Validation Failed',
                'description' => 'One or more submitted fields did not satisfy the validation rules.',
                'suggestions' => ['Inspect the returned errors map and check your FormRequest or Validator rules.'],
                'command' => null,
            ];
        } elseif ($exception instanceof AuthorizationException) {
            $solutions[] = [
                'title' => 'Permission Denied',
                'description' => 'The current user is not authorized to perform this action.',
                'suggestions' => ['Check the corresponding Policy class under app/Policies/ or Gate definition.'],
                'command' => null,
            ];
        } elseif ($exception instanceof ViteManifestException) {
            $solutions[] = [
                'title' => 'Missing Vite Manifest',
                'description' => 'Compiled frontend assets could not be located.',
                'suggestions' => ['Build your assets for production or start the Vite dev server.'],
                'command' => 'npm run build',
            ];
        }

        // 2. Database / PDO errors
        if (str_contains($msg, 'Access denied for user')
            || str_contains($msg, 'Database Connection Failed')
            || str_contains($msg, 'Connection refused')
            || str_contains($msg, 'Unknown database')
            || str_contains($msg, 'SQLSTATE[HY000] [2002]')
            || str_contains($msg, 'SQLSTATE[HY000] [1045]')) {
            $solutions[] = [
                'title' => 'Database Connection Issue',
                'description' => 'Ace could not connect to the database server with the current credentials.',
                'suggestions' => ['Verify DB_HOST, DB_PORT, DB_NAME, DB_USER, and DB_PASS in your .env file and ensure the DB service is running.'],
                'command' => 'php ace health',
            ];
        }

        if (str_contains($msg, 'SQLSTATE[42S02]')
            || str_contains($msg, "doesn't exist")
            || str_contains($msg, 'Base table or view not found')
            || (str_contains($msg, 'Table ') && str_contains($msg, 'not found'))) {
            $solutions[] = [
                'title' => 'Missing Database Table',
                'description' => 'The query referenced a table that does not exist yet in the active database.',
                'suggestions' => ['Run pending migrations or sync model schemas.'],
                'command' => 'php ace migrate',
            ];
        }

        if (str_contains($msg, 'SQLSTATE[42S22]') || str_contains($msg, 'Unknown column')) {
            $solutions[] = [
                'title' => 'Missing Database Column',
                'description' => 'A query tried to read or write a column that is not present on the table.',
                'suggestions' => ['Check the column name spelling or sync/migrate the latest schema changes.'],
                'command' => 'php ace schema:check',
            ];
        }

        if (str_contains($msg, 'SQLSTATE[23000]') || str_contains($msg, 'Duplicate entry') || str_contains($msg, 'Integrity constraint violation')) {
            $solutions[] = [
                'title' => 'Database Constraint Violation',
                'description' => 'The write violated a UNIQUE, NOT NULL, or FOREIGN KEY constraint.',
                'suggestions' => ['Ensure required fields are present, foreign IDs exist, and unique values are validated before saving.'],
                'command' => null,
            ];
        }

        // 3. Call to undefined method Foo::bar() — fuzzy "Did you mean?"
        if (preg_match('/Call to undefined method ([A-Za-z0-9_\\\\]+)::([A-Za-z_][A-Za-z0-9_]*)\(\)/', $msg, $m)) {
            $className = ltrim($m[1], '\\');
            $missingMethod = $m[2];
            $suggestions = [];
            if (class_exists($className) || interface_exists($className)) {
                $closest = self::suggestClosest($missingMethod, get_class_methods($className));
                if ($closest !== null) {
                    $suggestions[] = "Did you mean {$className}::{$closest}()?";
                }
            }
            $suggestions[] = "Verify that {$missingMethod}() is defined and public on {$className}.";
            $solutions[] = [
                'title' => 'Undefined Method Call',
                'description' => "Method '{$missingMethod}()' does not exist on '{$className}'.",
                'suggestions' => $suggestions,
                'command' => null,
            ];
        }

        // 4. Class not found
        if (preg_match('/Class ["\']([A-Za-z0-9_\\\\]+)["\'] not found/', $msg, $m)) {
            $className = $m[1];
            $solutions[] = [
                'title' => 'Class Not Found',
                'description' => "PHP could not autoload '{$className}'.",
                'suggestions' => ['Check the `use` import and PSR-4 namespace/filename match, then refresh the autoloader if needed.'],
                'command' => 'composer dump-autoload',
            ];
        }

        // 5. Undefined variable / array key
        if (preg_match('/Undefined variable \$?([A-Za-z_][A-Za-z0-9_]*)/', $msg, $m)) {
            $solutions[] = [
                'title' => 'Undefined Variable',
                'description' => "Variable '\${$m[1]}' was read before being assigned.",
                'suggestions' => ["Initialize '\${$m[1]}' before use, pass it into the view, or run the compiler to catch it early."],
                'command' => 'php ace compile',
            ];
        } elseif (preg_match('/Undefined array key ["\']?([^"\']+)["\']?/', $msg, $m)) {
            $solutions[] = [
                'title' => 'Undefined Array Key',
                'description' => "Key '{$m[1]}' does not exist in the array.",
                'suggestions' => ["Use null-coalescing (\$array['{$m[1]}'] ?? null) or Arr::get(\$array, '{$m[1]}')."],
                'command' => null,
            ];
        }

        // 6. Type mismatch
        if (str_contains($msg, 'must be of type')) {
            $solutions[] = [
                'title' => 'Argument Type Mismatch',
                'description' => 'A function or method received a value with an incompatible type.',
                'suggestions' => ['Check the caller passing the argument or allow null/union types if appropriate.'],
                'command' => null,
            ];
        }

        // 7. Filesystem permissions
        if (str_contains($msg, 'Permission denied') || str_contains($msg, 'Failed to open stream') || str_contains($msg, 'mkdir():')) {
            $solutions[] = [
                'title' => 'Folder Write Permissions',
                'description' => 'The web server user does not have permission to access or write this path.',
                'suggestions' => ['Ensure storage/ and public/uploads/ are writable by PHP.'],
                'command' => 'chmod -R 775 storage public/uploads',
            ];
        }

        // 8. Missing PHP extension
        if (str_contains($msg, 'Class "PDO"') || str_contains($msg, 'curl_init') || str_contains($msg, 'finfo_open') || str_contains($msg, 'mb_')) {
            $solutions[] = [
                'title' => 'Missing PHP Extension',
                'description' => 'A required PHP extension is disabled or missing in php.ini.',
                'suggestions' => ['Enable pdo_mysql, curl, fileinfo, and mbstring in php.ini and restart PHP.'],
                'command' => 'php ace health',
            ];
        }

        // 9. Memory / timeout
        if (str_contains($msg, 'Allowed memory size') || str_contains($msg, 'Maximum execution time')) {
            $solutions[] = [
                'title' => 'Resource Limit Reached',
                'description' => 'This request exceeded PHP memory or execution time limits.',
                'suggestions' => ['Use pagination, getArrays()/raw(), or move heavy work into a background Queue job.'],
                'command' => null,
            ];
        }

        return $solutions;
    }

    /**
     * Format an exception's explanation for clean CLI output.
     */
    public static function formatCli(\Throwable $exception): string
    {
        $solution = self::explain($exception);
        if ($solution === null) {
            return '';
        }

        $out = CliUi::warn($solution['title'] . ': ' . $solution['description']);
        foreach ($solution['suggestions'] as $suggestion) {
            $out .= CliUi::info('Fix: ' . $suggestion);
        }
        if (!empty($solution['command'])) {
            $out .= CliUi::info('Run: ' . $solution['command']);
        }
        return $out;
    }

    /**
     * Find the closest matching identifier using Levenshtein distance.
     *
     * @param string[] $candidates
     */
    public static function suggestClosest(string $needle, array $candidates, int $maxDistance = 3): ?string
    {
        $best = null;
        $bestDist = PHP_INT_MAX;
        $lowerNeedle = strtolower($needle);

        foreach ($candidates as $candidate) {
            $dist = levenshtein($lowerNeedle, strtolower((string) $candidate));
            if ($dist < $bestDist && $dist <= $maxDistance) {
                $bestDist = $dist;
                $best = (string) $candidate;
            }
        }
        return $best;
    }
}
