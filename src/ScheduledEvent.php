<?php

namespace Ace;

use DateTimeImmutable;
use DateTimeZone;

/**
 * A single scheduled task registered on the Ace\Scheduler.
 */
class ScheduledEvent
{
    private string $expression = '* * * * *';
    private ?string $timezone = null;
    private ?string $description = null;
    private bool $withoutOverlapping = false;
    private int $lockMinutes = 5;
    /** @var callable|null */
    private $when = null;

    /** @var callable|null */
    private $callback = null;
    private ?string $command = null;
    private bool $isShellCommand = false;

    public function __construct(?string $name = null)
    {
        $this->description = $name;
    }

    public static function call(callable $callback, ?string $name = null): self
    {
        $event = new self($name);
        $event->callback = $callback;
        return $event;
    }

    public static function command(string $command, ?string $name = null): self
    {
        $event = new self($name);
        $event->command = trim($command);
        return $event;
    }

    /**
     * Schedule a raw shell command (e.g. "npm run build").
     */
    public static function exec(string $command, ?string $name = null): self
    {
        $event = self::command($command, $name);
        $event->isShellCommand = true;
        return $event;
    }

    // ---------------------------------------------------------------------
    // Frequency builders
    // ---------------------------------------------------------------------

    public function cron(string $expression): self
    {
        CronExpression::validate($expression);
        $this->expression = trim($expression);
        return $this;
    }

    public function everyMinute(): self
    {
        return $this->cron('* * * * *');
    }

    public function everyTwoMinutes(): self
    {
        return $this->cron('*/2 * * * *');
    }

    public function everyFiveMinutes(): self
    {
        return $this->cron('*/5 * * * *');
    }

    public function everyTenMinutes(): self
    {
        return $this->cron('*/10 * * * *');
    }

    public function everyFifteenMinutes(): self
    {
        return $this->cron('*/15 * * * *');
    }

    public function everyThirtyMinutes(): self
    {
        return $this->cron('0,30 * * * *');
    }

    public function hourly(): self
    {
        return $this->cron('0 * * * *');
    }

    public function hourlyAt(int $minute): self
    {
        return $this->cron($minute . ' * * * *');
    }

    public function daily(): self
    {
        return $this->cron('0 0 * * *');
    }

    public function dailyAt(string $time): self
    {
        [$hour, $minute] = $this->parseTime($time);
        return $this->cron("{$minute} {$hour} * * *");
    }

    public function twiceDaily(int $firstHour = 1, int $secondHour = 13): self
    {
        return $this->cron("0 {$firstHour},{$secondHour} * * *");
    }

    public function weekly(): self
    {
        return $this->cron('0 0 * * 0');
    }

    public function weeklyOn(int $dayOfWeek, string $time = '0:00'): self
    {
        [$hour, $minute] = $this->parseTime($time);
        return $this->cron("{$minute} {$hour} * * {$dayOfWeek}");
    }

    public function monthly(): self
    {
        return $this->cron('0 0 1 * *');
    }

    public function monthlyOn(int $dayOfMonth = 1, string $time = '0:00'): self
    {
        [$hour, $minute] = $this->parseTime($time);
        return $this->cron("{$minute} {$hour} {$dayOfMonth} * *");
    }

    public function quarterly(): self
    {
        return $this->cron('0 0 1 1-12/3 *');
    }

    public function yearly(): self
    {
        return $this->cron('0 0 1 1 *');
    }

    /**
     * Restrict the task to weekdays (Mon-Fri).
     */
    public function weekdays(): self
    {
        $parts = preg_split('/\s+/', $this->expression) ?: [];
        if (count($parts) === 5) {
            $parts[4] = '1-5';
            $this->expression = implode(' ', $parts);
        }
        return $this;
    }

    // ---------------------------------------------------------------------
    // Modifiers
    // ---------------------------------------------------------------------

    public function timezone(string $timezone): self
    {
        new DateTimeZone($timezone);
        $this->timezone = $timezone;
        return $this;
    }

    public function name(string $name): self
    {
        $this->description = $name;
        return $this;
    }

    public function description(string $description): self
    {
        $this->description = $description;
        return $this;
    }

    public function when(callable $callback): self
    {
        $this->when = $callback;
        return $this;
    }

    public function withoutOverlapping(int $lockMinutes = 5): self
    {
        $this->withoutOverlapping = true;
        $this->lockMinutes = max(1, $lockMinutes);
        return $this;
    }

    // ---------------------------------------------------------------------
    // Inspection
    // ---------------------------------------------------------------------

    public function getExpression(): string
    {
        return $this->expression;
    }

    public function getTimezone(): ?string
    {
        return $this->timezone;
    }

    public function getDescription(): string
    {
        if ($this->description !== null && $this->description !== '') {
            return $this->description;
        }
        if ($this->command !== null) {
            return $this->command;
        }
        return 'Closure';
    }

    public function isClosure(): bool
    {
        return $this->callback !== null;
    }

    public function getCommand(): ?string
    {
        return $this->command;
    }

    public function isDue(?int $timestamp = null): bool
    {
        $timestamp = $timestamp ?? time();
        if (!CronExpression::matches($this->expression, $timestamp, $this->timezone)) {
            return false;
        }
        if ($this->when !== null && !($this->when)()) {
            return false;
        }
        return true;
    }

    public function nextRunDate(?int $fromTimestamp = null): ?DateTimeImmutable
    {
        $next = CronExpression::nextRunTime($this->expression, $fromTimestamp ?? time(), $this->timezone);
        if ($next === null) {
            return null;
        }
        $tz = ($this->timezone !== null && $this->timezone !== '')
            ? new DateTimeZone($this->timezone)
            : new DateTimeZone(date_default_timezone_get());
        return (new DateTimeImmutable('@' . $next))->setTimezone($tz);
    }

    // ---------------------------------------------------------------------
    // Execution
    // ---------------------------------------------------------------------

    /**
     * @return array{name: string, skipped: bool, exit_code: int, output: string, duration_ms: float}
     */
    public function run(): array
    {
        $started = microtime(true);
        $name = $this->getDescription();

        if ($this->withoutOverlapping) {
            $lock = $this->acquireLock();
            if ($lock === null) {
                return [
                    'name' => $name,
                    'skipped' => true,
                    'exit_code' => 0,
                    'output' => 'Skipped: task is still running (overlap lock held).',
                    'duration_ms' => round((microtime(true) - $started) * 1000, 2),
                ];
            }
        } else {
            $lock = null;
        }

        try {
            [$exitCode, $output] = $this->execute();
        } finally {
            if ($lock !== null) {
                @flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        return [
            'name' => $name,
            'skipped' => false,
            'exit_code' => $exitCode,
            'output' => $output,
            'duration_ms' => round((microtime(true) - $started) * 1000, 2),
        ];
    }

    /**
     * @return array{0: int, 1: string}
     */
    protected function execute(): array
    {
        if ($this->callback !== null) {
            ob_start();
            try {
                $result = ($this->callback)();
            } finally {
                $captured = (string) ob_get_clean();
            }

            $exitCode = 0;
            $output = $captured;
            if (is_int($result)) {
                $exitCode = $result;
            } elseif (is_string($result) && $result !== '') {
                $output .= $result;
            }

            return [$exitCode, $output];
        }

        if ($this->command === null) {
            return [0, ''];
        }

        if ($this->isShellCommand) {
            return $this->runShellCommand($this->command);
        }

        // "command" events run `php ace <command>` in the project root.
        $rootDir = isset(Application::$ROOT_DIR) ? Application::$ROOT_DIR : dirname(__DIR__);
        $acePath = rtrim($rootDir, '/\\') . '/ace';
        return $this->runShellCommand(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($acePath) . ' ' . $this->command);
    }

    /**
     * @return array{0: int, 1: string}
     */
    protected function runShellCommand(string $command): array
    {
        $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return [1, "Unable to start command: {$command}"];
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return [$exitCode, trim((string) $stdout . "\n" . (string) $stderr)];
    }

    /**
     * @return resource|null
     */
    protected function acquireLock()
    {
        $rootDir = isset(Application::$ROOT_DIR) ? Application::$ROOT_DIR : dirname(__DIR__);
        $lockDir = rtrim($rootDir, '/\\') . '/storage/framework';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0755, true);
        }

        $lockFile = $lockDir . '/schedule-' . sha1($this->getDescription() . '|' . $this->expression) . '.lock';
        $handle = @fopen($lockFile, 'c');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }

        // Best-effort cleanup: drop locks that have not been touched recently.
        if (filemtime($lockFile) < time() - ($this->lockMinutes * 60)) {
            @touch($lockFile);
        }

        return $handle;
    }

    /**
     * @return array{0: int, 1: int}
     */
    protected function parseTime(string $time): array
    {
        $parts = explode(':', trim($time));
        $hour = (int) ($parts[0] ?? 0);
        $minute = (int) ($parts[1] ?? 0);
        return [max(0, min(23, $hour)), max(0, min(59, $minute))];
    }
}
