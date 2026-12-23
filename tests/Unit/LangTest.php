<?php

namespace Tests\Unit;

use Ace\Lang;
use PHPUnit\Framework\TestCase;

class LangTest extends TestCase
{
    private string $langDir;

    protected function setUp(): void
    {
        $this->langDir = sys_get_temp_dir() . '/ace_lang_test_' . uniqid();
        mkdir($this->langDir . '/en', 0755, true);
        mkdir($this->langDir . '/fr', 0755, true);

        file_put_contents($this->langDir . '/en/messages.php', "<?php return [
            'welcome' => 'Welcome, :name!',
            'greeting' => 'Hello :NAME',
            'nested' => ['deep' => 'Deep value'],
            'only_in_en' => 'English only',
        ];");
        file_put_contents($this->langDir . '/fr/messages.php', "<?php return [
            'welcome' => 'Bienvenue, :name !',
            'french_only' => 'Seulement en français',
        ];");
        file_put_contents($this->langDir . '/fr.json', json_encode([
            'Sign in' => 'Se connecter',
        ]));

        Lang::configure('en', 'en', $this->langDir);
    }

    protected function tearDown(): void
    {
        Lang::configure('en', 'en', null);
        $this->cleanup($this->langDir);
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
            if (is_dir($path)) {
                $this->cleanup($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    public function test_translates_file_keys_with_placeholder_replacement(): void
    {
        $this->assertSame('Welcome, Ada!', trans('messages.welcome', ['name' => 'Ada']));
        $this->assertSame('Hello ada', Lang::get('messages.greeting', ['name' => 'ada']));
    }

    public function test_supports_nested_translation_arrays(): void
    {
        $this->assertSame('Deep value', trans('messages.nested.deep'));
    }

    public function test_falls_back_to_fallback_locale(): void
    {
        Lang::setLocale('fr');

        $this->assertSame('Bienvenue, Ada !', trans('messages.welcome', ['name' => 'Ada']));
        $this->assertSame('Seulement en français', trans('messages.french_only'));
        $this->assertSame('English only', trans('messages.only_in_en'));
    }

    public function test_translates_json_keys_for_current_locale_only(): void
    {
        Lang::setLocale('fr');
        $this->assertSame('Se connecter', trans('Sign in'));

        Lang::setLocale('en');
        $this->assertSame('Sign in', trans('Sign in'));
    }

    public function test_missing_key_returns_key_and_has_reports_existence(): void
    {
        $this->assertSame('messages.does_not_exist', trans('messages.does_not_exist'));
        $this->assertTrue(Lang::has('messages.welcome'));
        $this->assertTrue(Lang::has('messages.only_in_en', 'fr'));
        $this->assertFalse(Lang::has('messages.does_not_exist', 'zz'));
    }

    public function test_lang_helper_alias(): void
    {
        $this->assertSame('Welcome, Grace!', lang('messages.welcome', ['name' => 'Grace']));
    }
}
