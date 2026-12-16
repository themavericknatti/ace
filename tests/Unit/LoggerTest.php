<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Logger;

class LoggerTest extends TestCase
{
    private string $logFile;
    private ?string $previousRequestId = null;

    protected function setUp(): void
    {
        $this->logFile = sys_get_temp_dir() . '/ace_logger_test_' . bin2hex(random_bytes(4)) . '.log';
        $this->previousRequestId = Logger::getRequestId();
        Logger::setLogFile($this->logFile);
        Logger::setRequestId('req-123');
        Logger::configure([
            'enabled' => true,
            'format' => 'text',
            'level' => 'debug',
            'file' => $this->logFile,
        ]);
    }

    protected function tearDown(): void
    {
        unset($_ENV['LOG_FORMAT']);
        Logger::configure([
            'enabled' => true,
            'format' => 'text',
            'level' => 'debug',
            'file' => null,
        ]);
        Logger::setLogFile(null);
        Logger::setRequestId($this->previousRequestId);
        if (is_file($this->logFile)) {
            @unlink($this->logFile);
        }
    }

    public function test_json_log_format_includes_request_id_and_context(): void
    {
        Logger::configure([
            'enabled' => true,
            'format' => 'json',
            'level' => 'debug',
            'file' => $this->logFile,
        ]);
        Logger::info('Order processed', ['order_id' => 42]);

        $lines = file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertNotEmpty($lines);
        $record = json_decode((string) end($lines), true);

        $this->assertIsArray($record);
        $this->assertEquals('info', $record['level']);
        $this->assertEquals('Order processed', $record['message']);
        $this->assertEquals('req-123', $record['request_id']);
        $this->assertEquals(42, $record['context']['order_id']);
        $this->assertArrayHasKey('timestamp', $record);
    }

    public function test_text_log_format_includes_request_id(): void
    {
        Logger::warning('Disk almost full', ['percent' => 92]);

        $content = (string) file_get_contents($this->logFile);
        $this->assertStringContainsString('[WARNING] [req-123] Disk almost full', $content);
        $this->assertStringContainsString('{"percent":92}', $content);
    }

    public function test_logger_can_be_disabled_or_filtered_by_level(): void
    {
        Logger::configure([
            'enabled' => false,
            'format' => 'text',
            'level' => 'debug',
            'file' => $this->logFile,
        ]);
        Logger::info('should not be written');
        $this->assertFalse(is_file($this->logFile));

        Logger::configure([
            'enabled' => true,
            'format' => 'text',
            'level' => 'error',
            'file' => $this->logFile,
        ]);
        Logger::info('below threshold');
        Logger::error('written');

        $content = (string) file_get_contents($this->logFile);
        $this->assertStringNotContainsString('below threshold', $content);
        $this->assertStringContainsString('[ERROR] [req-123] written', $content);
    }
}
