<?php

namespace Ace;

class HealthCheck
{
    /**
     * Run a set of environment/runtime checks suitable for deploy smoke tests and `/health` endpoints.
     *
     * @return array<int, array{name: string, ok: bool, detail: string}>
     */
    public static function run(?Application $app = null, ?string $rootDir = null, ?\Throwable $bootError = null): array
    {
        if ($rootDir === null) {
            $rootDir = isset(Application::$ROOT_DIR) ? Application::$ROOT_DIR : dirname(__DIR__);
        }
        $rootDir = rtrim($rootDir, '/\\');

        $checks = [];

        $phpOk = version_compare(PHP_VERSION, '8.2.0', '>=');
        $checks[] = ['name' => 'php', 'ok' => $phpOk, 'detail' => PHP_VERSION];

        foreach (['pdo', 'curl', 'json'] as $ext) {
            $loaded = extension_loaded($ext);
            $checks[] = ['name' => "ext-{$ext}", 'ok' => $loaded, 'detail' => $loaded ? 'loaded' : 'missing'];
        }

        foreach (['storage', 'storage/logs', 'storage/framework', 'storage/cache', 'storage/views'] as $relative) {
            $path = $rootDir . '/' . $relative;
            $ok = is_dir($path) && is_writable($path);
            $detail = !is_dir($path) ? 'missing' : ($ok ? 'writable' : 'not writable');
            $checks[] = ['name' => $relative, 'ok' => $ok, 'detail' => $detail];
        }

        if ($app !== null && $app->db !== null) {
            try {
                $statement = $app->db->prepare('SELECT 1');
                $statement->execute();
                $ok = (int) $statement->fetchColumn() === 1;
                $detail = $ok ? 'connected' : 'unexpected response';
            } catch (\Throwable $e) {
                $ok = false;
                $detail = $e->getMessage();
            }
            $checks[] = ['name' => 'database', 'ok' => $ok, 'detail' => $detail];
        } else {
            $detail = $bootError !== null
                ? $bootError->getMessage()
                : 'database connection not configured or failed to boot';
            $checks[] = ['name' => 'database', 'ok' => false, 'detail' => $detail];
        }

        return $checks;
    }

    /**
     * Inspect OPcache and JIT settings (PHP cannot force-enable these at runtime; set them in php.ini).
     *
     * @return array{enabled: bool, validate_timestamps: bool, jit: string, recommended_ok: bool}
     */
    public static function opcacheStatus(): array
    {
        $enabled = function_exists('opcache_get_status')
            && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN);
        $validateTimestamps = filter_var(ini_get('opcache.validate_timestamps'), FILTER_VALIDATE_BOOLEAN);
        $jit = (string) (ini_get('opcache.jit') ?: 'off');
        $jitEnabled = !in_array(strtolower($jit), ['', '0', 'off', 'disable'], true);

        return [
            'enabled' => $enabled,
            'validate_timestamps' => $validateTimestamps,
            'jit' => $jit,
            'recommended_ok' => $enabled && !$validateTimestamps && $jitEnabled,
        ];
    }

    /**
     * @param array<int, array{name: string, ok: bool, detail: string}> $checks
     */
    public static function ok(array $checks): bool
    {
        foreach ($checks as $check) {
            if (empty($check['ok'])) {
                return false;
            }
        }
        return true;
    }
}
