<?php

namespace Tests\Unit;

use Ace\Application;
use Ace\CronExpression;
use Ace\ScheduledEvent;
use Ace\Scheduler;
use PHPUnit\Framework\TestCase;

class SchedulerTest extends TestCase
{
    private bool $hadPreviousRoot = false;
    private ?string $previousRoot = null;
    private string $tempRoot;

    protected function setUp(): void
    {
        $this->hadPreviousRoot = isset(Application::$ROOT_DIR);
        $this->previousRoot = $this->hadPreviousRoot ? Application::$ROOT_DIR : null;

        $this->tempRoot = sys_get_temp_dir() . '/ace_scheduler_test_' . uniqid();
        mkdir($this->tempRoot . '/storage/framework', 0755, true);
        mkdir($this->tempRoot . '/storage/logs', 0755, true);
        Application::$ROOT_DIR = $this->tempRoot;
        \Ace\Logger::setLogFile($this->tempRoot . '/storage/logs/app.log');
    }

    protected function tearDown(): void
    {
        \Ace\Logger::setLogFile(null);
        if ($this->hadPreviousRoot && $this->previousRoot !== null) {
            Application::$ROOT_DIR = $this->previousRoot;
        }
        $this->cleanup($this->tempRoot);
    }

    private function cleanup(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->cleanup($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    public function test_cron_expression_matches_fields(): void
    {
        $ts = strtotime('2026-01-04 02:30:00 UTC'); // Sunday

        $this->assertTrue(CronExpression::matches('* * * * *', $ts));
        $this->assertTrue(CronExpression::matches('30 2 * * *', $ts));
        $this->assertFalse(CronExpression::matches('31 2 * * *', $ts));
        $this->assertFalse(CronExpression::matches('30 3 * * *', $ts));
        $this->assertTrue(CronExpression::matches('*/15 * * * *', $ts));
        $this->assertTrue(CronExpression::matches('30 */2 * * *', $ts));

        // Sunday can be written as 0 or 7.
        $this->assertTrue(CronExpression::matches('30 2 * * 0', $ts));
        $this->assertTrue(CronExpression::matches('30 2 * * 7', $ts));
        $this->assertFalse(CronExpression::matches('30 2 * * 1-5', $ts));
    }

    public function test_cron_expression_supports_lists_and_dom_dow_union(): void
    {
        $ts = strtotime('2026-01-01 09:00:00 UTC'); // Thursday, 1st

        $this->assertTrue(CronExpression::matches('0 9,17 * * *', $ts));
        $this->assertTrue(CronExpression::matches('0 9 1 * 5', $ts)); // DOM (1) OR DOW (Friday)
        $this->assertFalse(CronExpression::matches('0 9 2 * 5', $ts));
    }

    public function test_cron_expression_rejects_invalid_expressions(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CronExpression::validate('* * *');
    }

    public function test_cron_expression_rejects_out_of_range_values(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CronExpression::validate('61 * * * *');
    }

    public function test_next_run_time_calculates_upcoming_occurrence(): void
    {
        $from = strtotime('2026-01-01 01:00:00 UTC');
        $next = CronExpression::nextRunTime('0 2 * * *', $from, 'UTC');

        $this->assertSame(strtotime('2026-01-01 02:00:00 UTC'), $next);

        $weekly = CronExpression::nextRunTime('30 2 * * 0', $from, 'UTC');
        $this->assertSame(strtotime('2026-01-04 02:30:00 UTC'), $weekly);
    }

    public function test_frequency_builders_produce_expected_expressions(): void
    {
        $this->assertSame('* * * * *', (new ScheduledEvent())->everyMinute()->getExpression());
        $this->assertSame('*/5 * * * *', (new ScheduledEvent())->everyFiveMinutes()->getExpression());
        $this->assertSame('30 2 * * *', (new ScheduledEvent())->dailyAt('02:30')->getExpression());
        $this->assertSame('0 1,13 * * *', (new ScheduledEvent())->twiceDaily()->getExpression());
        $this->assertSame('15 3 * * 1', (new ScheduledEvent())->weeklyOn(1, '03:15')->getExpression());
        $this->assertSame('0 0 1 * *', (new ScheduledEvent())->monthly()->getExpression());
        $this->assertSame('0 0 * * 1-5', (new ScheduledEvent())->daily()->weekdays()->getExpression());
    }

    public function test_is_due_respects_timestamp_and_timezone(): void
    {
        $event = (new ScheduledEvent('daily report'))->dailyAt('02:30');

        $this->assertTrue($event->isDue(strtotime('2026-01-01 02:30:00 UTC')));
        $this->assertFalse($event->isDue(strtotime('2026-01-01 02:31:00 UTC')));

        $lagos = (new ScheduledEvent('lagos report'))->dailyAt('02:30')->timezone('Africa/Lagos');
        // 02:30 Lagos (UTC+1) is 01:30 UTC.
        $this->assertTrue($lagos->isDue(strtotime('2026-01-01 01:30:00 UTC')));
        $this->assertFalse($lagos->isDue(strtotime('2026-01-01 02:30:00 UTC')));
    }

    public function test_when_condition_blocks_execution(): void
    {
        $event = ScheduledEvent::call(fn() => 'ran', 'conditional')
            ->everyMinute()
            ->when(fn() => false);

        $this->assertFalse($event->isDue());
    }

    public function test_scheduler_runs_due_closures_and_captures_output(): void
    {
        $scheduler = new Scheduler($this->tempRoot);
        $scheduler->call(function () {
            echo 'hello ';
            return 0;
        }, 'echo task')->everyMinute();
        $scheduler->call(fn() => 'ignored', 'not due')->dailyAt('23:59');

        $results = $scheduler->run(false, strtotime('2026-01-01 10:00:00 UTC'));

        $this->assertCount(1, $results);
        $this->assertSame('echo task', $results[0]['name']);
        $this->assertSame('hello ', $results[0]['output']);
        $this->assertSame(0, $results[0]['exit_code']);
        $this->assertFalse($results[0]['skipped']);
    }

    public function test_force_flag_runs_events_outside_their_schedule(): void
    {
        $scheduler = new Scheduler($this->tempRoot);
        $scheduler->call(fn() => 'forced', 'nightly')->dailyAt('23:59');

        $results = $scheduler->run(true, strtotime('2026-01-01 10:00:00 UTC'));

        $this->assertCount(1, $results);
        $this->assertSame('forced', $results[0]['output']);
    }

    public function test_non_zero_return_code_is_reported(): void
    {
        $scheduler = new Scheduler($this->tempRoot);
        $scheduler->call(fn() => 2, 'failing')->everyMinute();

        $results = $scheduler->run(false, strtotime('2026-01-01 10:00:00 UTC'));

        $this->assertSame(2, $results[0]['exit_code']);
    }

    public function test_without_overlapping_skips_while_lock_is_held(): void
    {
        $event = ScheduledEvent::call(function () use (&$event) {
            $nested = $event->run();
            return $nested['skipped'] ? 'nested-skipped' : 'nested-ran';
        }, 'overlap-guard')->everyMinute()->withoutOverlapping();

        $result = $event->run();

        $this->assertFalse($result['skipped']);
        $this->assertSame('nested-skipped', $result['output']);
    }

    public function test_exec_runs_shell_commands(): void
    {
        $scheduler = new Scheduler($this->tempRoot);
        $result = $scheduler->exec('echo ace-scheduler-ok', 'shell task')->everyMinute()->run();

        $this->assertSame(0, $result['exit_code']);
        $this->assertStringContainsString('ace-scheduler-ok', $result['output']);
    }

    public function test_load_reads_schedule_definitions_file(): void
    {
        $file = $this->tempRoot . '/console.php';
        file_put_contents($file, '<?php $schedule->call(fn() => "loaded", "from-file")->everyFiveMinutes();');

        $scheduler = new Scheduler($this->tempRoot);
        $scheduler->load($file);

        $this->assertSame(1, $scheduler->count());
        $this->assertSame('from-file', $scheduler->events()[0]->getDescription());
        $this->assertSame('*/5 * * * *', $scheduler->events()[0]->getExpression());
    }
}
