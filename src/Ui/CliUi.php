<?php

namespace Ace\Ui;

/**
 * CliUi — Colored terminal UI helpers and ASCII "Spark" mascot for the Ace CLI.
 *
 * Automatically disables ANSI escape codes when output is piped, `NO_COLOR` is set,
 * or `--no-color` is passed.
 */
class CliUi
{
    private static ?bool $colorEnabled = null;

    public static function setColorEnabled(?bool $enabled): void
    {
        self::$colorEnabled = $enabled;
    }

    public static function supportsColor(): bool
    {
        if (self::$colorEnabled !== null) {
            return self::$colorEnabled;
        }
        if (getenv('NO_COLOR') !== false || in_array('--no-color', $_SERVER['argv'] ?? [], true)) {
            return self::$colorEnabled = false;
        }
        if (function_exists('stream_isatty')) {
            return self::$colorEnabled = @stream_isatty(STDOUT);
        }
        return self::$colorEnabled = false;
    }

    public static function color(string $text, string $code): string
    {
        if (!self::supportsColor() || $text === '') {
            return $text;
        }
        return "\033[{$code}m{$text}\033[0m";
    }

    public static function bold(string $text): string
    {
        return self::color($text, '1');
    }

    public static function dim(string $text): string
    {
        return self::color($text, '2');
    }

    public static function green(string $text): string
    {
        return self::color($text, '32');
    }

    public static function cyan(string $text): string
    {
        return self::color($text, '36');
    }

    public static function yellow(string $text): string
    {
        return self::color($text, '33');
    }

    public static function red(string $text): string
    {
        return self::color($text, '31');
    }

    public static function magenta(string $text): string
    {
        return self::color($text, '35');
    }

    /**
     * Render Spark, the Ace mascot, in compact ASCII art.
     */
    public static function spark(string $mood = 'happy', ?string $bubble = null): string
    {
        $mood = strtolower(trim($mood));
        [$eyes, $mouth, $accentCode] = match ($mood) {
            'error' => ['x x', ' ~ ', '31'],
            'warning', 'warn' => ['• •', ' - ', '33'],
            'curious' => ['o o', ' o ', '36'],
            'sleep' => ['- -', ' _ ', '90'],
            'celebrate' => ['^ ^', '\\_/', '32'],
            default => ['• •', ' ‿ ', '36'],
        };

        $antenna = self::color('   o', $accentCode);
        $top = self::color(' .-+-.', $accentCode);
        $face = self::color(' |', $accentCode) . $eyes . self::color('|', $accentCode);
        $chin = self::color(' |', $accentCode) . $mouth . self::color('|', $accentCode);
        $bottom = self::color(" '-+-'", $accentCode);

        $lines = [$antenna, $top, $face, $chin, $bottom];
        if ($bubble !== null && $bubble !== '') {
            $lines[2] .= '  ' . self::color('<- ' . $bubble, $accentCode);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Render a clean, compact Ace CLI header banner (no ASCII logo).
     */
    public static function banner(string $version, string $env = 'development', string $mood = 'happy', ?string $subtitle = null): string
    {
        $envBadge = match (strtolower($env)) {
            'production', 'prod' => self::color(' PROD ', '1;37;41'),
            'testing', 'test' => self::color(' TEST ', '1;30;43'),
            default => self::color(' DEV ', '1;30;46'),
        };

        $title = self::bold(self::cyan('⚡ ACE FRAMEWORK')) . ' ' . self::dim("v{$version}") . '  ' . $envBadge;
        $sub = $subtitle ?? 'CLI Command Runner · PHP ' . PHP_VERSION;
        $rule = self::dim(str_repeat('─', 60));

        return "\n  {$title}\n  " . self::dim($sub) . "\n{$rule}\n";
    }

    public static function section(string $title): string
    {
        return "\n" . self::bold(self::cyan("▸ {$title}")) . "\n";
    }

    public static function command(string $signature, string $description): string
    {
        $padded = str_pad($signature, 36, ' ');
        return '  ' . self::green($padded) . ' ' . self::dim($description) . "\n";
    }

    public static function ok(string $message): string
    {
        return '  ' . self::green('✔') . ' ' . $message . "\n";
    }

    public static function warn(string $message): string
    {
        return '  ' . self::yellow('!') . ' ' . $message . "\n";
    }

    public static function error(string $message): string
    {
        return '  ' . self::red('✖') . ' ' . $message . "\n";
    }

    public static function info(string $message): string
    {
        return '  ' . self::cyan('i') . ' ' . $message . "\n";
    }

    /**
     * Render a cleanly grouped help screen.
     */
    public static function renderHelp(): string
    {
        $out = '';
        $out .= self::dim('  Usage: ') . self::bold('php ace <command> [options]') . "\n";

        $groups = [
            'Core' => [
                ['serve', 'Start the local development server'],
                ['inspect [--json]', 'Statically inspect routes, views, models, dependencies, and app code'],
                ['route:list [--method=X] [--path=X]', 'List registered routes'],
                ['openapi:export [--output=FILE] [--path=X] [--stdout]', 'Generate an OpenAPI 3.1 JSON document'],
                ['tinker', 'Start the interactive PHP REPL console'],
                ['test', 'Run the PHPUnit test suite'],
                ['health', 'Run environment, storage, and DB checks'],
                ['down [--secret=token]', 'Enable maintenance mode'],
                ['up', 'Disable maintenance mode'],
                ['version, -V', 'Show framework version'],
            ],
            'Compiler & Quality' => [
                ['compile [--fresh] [--strict]', 'Compile and check app/, routes/, config/, views/'],
                ['compile --wait', 'Pause on errors and recompile automatically on fix'],
                ['compile --prod', 'Fresh strict compile + config cache + deploy tips'],
                ['compile:watch [--interval=1]', 'Watch files and update the dev browser overlay'],
                ['view:lint [path] [--json]', 'Lint view templates for unbalanced directives'],
            ],
            'Database & Schema' => [
                ['migrate', 'Run pending database migrations'],
                ['migrate:rollback', 'Roll back the last migration batch'],
                ['migrate:status', 'Show migration status'],
                ['db:seed [--class=Name]', 'Seed the database with test records'],
                ['schema:check [--model=X]', 'Compare live tables against model schemas'],
                ['schema:sync [--model=X]', 'Create missing schema tables/columns/indexes'],
                ['schema:sql <Model>', 'Print CREATE SQL (--driver=mysql|sqlite|pgsql)'],
            ],
            'Generators' => [
                ['make:controller <Name>', 'Generate a Controller class'],
                ['make:model <Name>', 'Generate an ActiveRecord Model class'],
                ['make:service <Name>', 'Generate a domain Service class'],
                ['make:repository <Name>', 'Generate a data Repository class'],
                ['make:policy <Name>', 'Generate an authorization Policy class'],
                ['make:request <Name>', 'Generate a FormRequest validator class'],
                ['make:middleware <Name>', 'Generate a Middleware class'],
                ['make:action <Name>', 'Generate a single-purpose Action class'],
                ['make:job <Name>', 'Generate a background Job class'],
                ['make:event / make:listener', 'Generate Event / Listener classes'],
                ['make:migration / make:seeder', 'Generate Migration / Seeder files'],
                ['make:layout / make:template', 'Generate layout / visual template'],
                ['ui:install [ace|bootstrap|tailwind] [--force]', 'Install the ready-made view component kit'],
                ['live:install [--force]', 'Install the lightweight Ace Live request script'],
            ],
            'Queue, Scheduler & API' => [
                ['queue:work', 'Process pending jobs (--queue --sleep --tries)'],
                ['queue:failed', 'List permanently failed background jobs'],
                ['queue:retry <id|all>', 'Retry failed jobs'],
                ['queue:clear [queue]', 'Clear pending jobs from queue'],
                ['schedule:run [--force]', 'Run due scheduled tasks from routes/console.php'],
                ['schedule:list', 'List scheduled tasks and next run time'],
                ['make:apikey <Name>', 'Generate a frontend API key'],
                ['apikey:list', 'List registered API keys'],
                ['apikey:revoke <prefix>', 'Deactivate an API key by prefix'],
                ['idempotency:purge', 'Delete expired idempotency keys'],
            ],
            'Cache & Views' => [
                ['config:cache / config:clear', 'Cache or clear resolved configuration'],
                ['cache:clear', 'Flush application cache entries'],
                ['view:clear', 'Wipe cached compiled view templates'],
            ],
        ];

        foreach ($groups as $section => $commands) {
            $out .= self::section($section);
            foreach ($commands as [$sig, $desc]) {
                $out .= self::command($sig, $desc);
            }
        }

        $out .= "\n" . self::dim('  Tip: Add --no-color to disable ANSI colors or --json where supported.') . "\n\n";
        return $out;
    }

    /**
     * Suggest the closest matching command for typos.
     *
     * @param string[] $knownCommands
     */
    public static function suggest(string $input, array $knownCommands): ?string
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach ($knownCommands as $cmd) {
            $dist = levenshtein(strtolower($input), strtolower($cmd));
            if ($dist < $bestDistance && $dist <= 3) {
                $bestDistance = $dist;
                $best = $cmd;
            }
        }
        return $best;
    }
}
