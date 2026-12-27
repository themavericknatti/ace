<?php

namespace Tests\Unit;

use Ace\Exceptions\ModelNotFoundException;
use Ace\Str;
use Ace\Ui\ErrorExplainer;
use PHPUnit\Framework\TestCase;

class ErrorExplainerTest extends TestCase
{
    public function testExplainsUndefinedMethodWithFuzzySuggestion(): void
    {
        $e = new \Error('Call to undefined method ' . Str::class . '::slugg()');
        $sol = ErrorExplainer::explain($e);

        $this->assertNotNull($sol);
        $this->assertSame('Undefined Method Call', $sol['title']);
        $this->assertStringContainsString('slug()', implode(' ', $sol['suggestions']));
    }

    public function testExplainsDatabaseAndMissingClassErrors(): void
    {
        $tableErr = new \RuntimeException("SQLSTATE[42S02]: Base table or view not found: Table 'ace_db.orders' doesn't exist");
        $tableSol = ErrorExplainer::explain($tableErr);
        $this->assertSame('Missing Database Table', $tableSol['title']);
        $this->assertSame('php ace migrate', $tableSol['command']);

        $classErr = new \Error('Class "App\\Services\\MissingService" not found');
        $classSol = ErrorExplainer::explain($classErr);
        $this->assertSame('Class Not Found', $classSol['title']);
        $this->assertSame('composer dump-autoload', $classSol['command']);

        $keyErr = new \ErrorException('Undefined array key "email"');
        $keySol = ErrorExplainer::explain($keyErr);
        $this->assertSame('Undefined Array Key', $keySol['title']);
        $this->assertStringContainsString('Arr::get', implode(' ', $keySol['suggestions']));
    }

    public function testHintsFormatCompatibleWithErrorView(): void
    {
        $e = new ModelNotFoundException('App\\Models\\User', 42);
        $hints = ErrorExplainer::hints($e);

        $this->assertNotEmpty($hints);
        $this->assertArrayHasKey('title', $hints[0]);
        $this->assertArrayHasKey('action', $hints[0]);
        $this->assertSame('Record Not Found', $hints[0]['title']);
    }
}
