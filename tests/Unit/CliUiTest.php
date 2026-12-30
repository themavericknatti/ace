<?php

namespace Tests\Unit;

use Ace\Ui\CliUi;
use PHPUnit\Framework\TestCase;

class CliUiTest extends TestCase
{
    protected function tearDown(): void
    {
        CliUi::setColorEnabled(null);
        parent::tearDown();
    }

    public function testSparkRendersMoodsAndBubble(): void
    {
        CliUi::setColorEnabled(false);

        $happy = CliUi::spark('happy', 'All good!');
        $this->assertStringContainsString('• •', $happy);
        $this->assertStringContainsString('<- All good!', $happy);

        $error = CliUi::spark('error');
        $this->assertStringContainsString('x x', $error);
    }

    public function testBannerAndGroupedHelp(): void
    {
        CliUi::setColorEnabled(false);

        $banner = CliUi::banner('1.4.3', 'development');
        $this->assertStringContainsString('ACE FRAMEWORK v1.4.3', $banner);
        $this->assertStringContainsString('DEV', $banner);
        $this->assertStringNotContainsString('.-+-.', $banner);

        $help = CliUi::renderHelp();
        $this->assertStringContainsString('Compiler & Quality', $help);
        $this->assertStringContainsString('Database & Schema', $help);
        $this->assertStringContainsString('compile:watch', $help);
        $this->assertStringContainsString('ui:install', $help);
        $this->assertStringContainsString('ui:install [ace|bootstrap|tailwind] [--force]', $help);
        $this->assertStringContainsString('live:install [--force]', $help);
    }

    public function testSuggestFindsClosestCommand(): void
    {
        $known = ['compile', 'compile:watch', 'migrate', 'route:list'];
        $this->assertSame('compile', CliUi::suggest('comiple', $known));
        $this->assertSame('migrate', CliUi::suggest('migrat', $known));
        $this->assertNull(CliUi::suggest('zzzzzzzz', $known));
    }
}
