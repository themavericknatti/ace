<?php

namespace Ace;

/**
 * Task scheduler: register recurring closures / CLI commands and run them
 * from cron (`php ace schedule:run`) or manually.
 */
class Scheduler
{
    /** @var ScheduledEvent[] */
    private array $events = [];
    private string $rootDir;

    public function __construct(?string $rootDir = null)
    {
        $rootDir = $rootDir ?? (isset(Application::$ROOT_DIR) ? Application::$ROOT_DIR : dirname(__DIR__));
        $this->rootDir = rtrim($rootDir, '/\\');
    }

    /**
     * Schedule a closure.
     */
    public function call(callable $callback, ?string $name = null): ScheduledEvent
    {
        $event = ScheduledEvent::call($callback, $name);
        $this->events[] = $event;
        return $event;
    }

    /**
     * Schedule an Ace CLI command (`php ace <command>`).
     */
    public function command(string $command, ?string $name = null): ScheduledEvent
    {
        $event = ScheduledEvent::command($command, $name);
        $this->events[] = $event;
        return $event;
    }

    /**
     * Schedule a raw shell command.
     */
    public function exec(string $command, ?string $name = null): ScheduledEvent
    {
        $event = ScheduledEvent::exec($command, $name);
        $this->events[] = $event;
        return $event;
    }

    /**
     * Register an already-built event.
     */
    public function add(ScheduledEvent $event): ScheduledEvent
    {
        $this->events[] = $event;
        return $event;
    }

    /**
     * @return ScheduledEvent[]
     */
    public function events(): array
    {
        return $this->events;
    }

    public function count(): int
    {
        return count($this->events);
    }

    /**
     * Load schedule definitions from a file (typically routes/console.php).
     * Inside the file the $schedule variable is a Scheduler instance and
     * $rootDir is the application root path.
     */
    public function load(string $file): void
    {
        if (!is_file($file)) {
            return;
        }

        $loader = static function (string $__file, Scheduler $schedule, string $rootDir): void {
            require $__file;
        };
        $loader($file, $this, $this->rootDir);
    }

    /**
     * Events due at the given timestamp (defaults to now).
     *
     * @return ScheduledEvent[]
     */
    public function due(?int $timestamp = null): array
    {
        $timestamp = $timestamp ?? time();
        return array_values(array_filter(
            $this->events,
            static fn(ScheduledEvent $event) => $event->isDue($timestamp)
        ));
    }

    /**
     * Run due events (or all events when $force is true).
     *
     * @return array<int, array{name: string, skipped: bool, exit_code: int, output: string, duration_ms: float}>
     */
    public function run(bool $force = false, ?int $timestamp = null): array
    {
        $timestamp = $timestamp ?? time();
        $results = [];

        foreach ($this->events as $event) {
            if (!$force && !$event->isDue($timestamp)) {
                continue;
            }

            $result = $event->run();
            $results[] = $result;

            if ($result['skipped']) {
                Logger::warning('Scheduled task skipped', ['task' => $result['name']]);
            } elseif ($result['exit_code'] !== 0) {
                Logger::error('Scheduled task failed', [
                    'task' => $result['name'],
                    'exit_code' => $result['exit_code'],
                    'output' => $result['output'],
                ]);
            } else {
                Logger::info('Scheduled task completed', [
                    'task' => $result['name'],
                    'duration_ms' => $result['duration_ms'],
                ]);
            }
        }

        return $results;
    }
}
