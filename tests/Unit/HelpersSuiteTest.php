<?php

namespace Tests\Unit;

use Ace\Arr;
use Ace\Crypto;
use Ace\Export;
use Ace\Geo;
use Ace\Money;
use Ace\Number;
use Ace\Retry;
use Ace\Str;
use Ace\Unit;
use Ace\Url;
use PHPUnit\Framework\TestCase;

class HelpersSuiteTest extends TestCase
{
    public function testStrHelpers(): void
    {
        $this->assertSame('hello-world-2026', Str::slug('Hello, World! 2026'));
        $this->assertSame('Hello…', Str::limit('Hello World', 6));
        $this->assertSame('one two…', Str::words('one two three four', 2));
        $this->assertSame('UserProfile', Str::studly('user_profile'));
        $this->assertSame('userProfile', Str::camel('user-profile'));
        $this->assertSame('user_profile', Str::snake('UserProfile'));
        $this->assertSame('ab**ef', Str::mask('abcdef', '*', 2, 2));
        $this->assertSame(16, strlen(Str::random(16)));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', Str::uuid());
        $this->assertTrue(Str::contains('Hello Ace', 'ace', true));
        $this->assertTrue(Str::startsWith('ace_cache', 'ace_'));
        $this->assertTrue(Str::endsWith('report.pdf', ['.csv', '.pdf']));
        $this->assertSame('Hello world', Str::excerpt('<p>Hello <b>world</b></p>', 50));
    }

    public function testArrHelpers(): void
    {
        $data = ['user' => ['name' => 'Ada', 'roles' => ['admin', 'dev']]];
        $this->assertSame('Ada', Arr::get($data, 'user.name'));
        $this->assertTrue(Arr::has($data, 'user.roles'));
        Arr::set($data, 'user.email', 'ada@example.com');
        $this->assertSame('ada@example.com', Arr::get($data, 'user.email'));
        Arr::forget($data, 'user.email');
        $this->assertFalse(Arr::has($data, 'user.email'));

        $this->assertSame(['a' => 1], Arr::only(['a' => 1, 'b' => 2], ['a']));
        $this->assertSame(['b' => 2], Arr::except(['a' => 1, 'b' => 2], ['a']));
        $this->assertSame([1, 2, 3, 4], Arr::flatten([1, [2, [3, 4]]]));
        $this->assertSame(['Ada', 'Linus'], Arr::pluck([['name' => 'Ada'], ['name' => 'Linus']], 'name'));
        $this->assertSame('a', Arr::first(['a', 'b']));
        $this->assertSame('b', Arr::last(['a', 'b']));
        $this->assertSame(['x'], Arr::wrap('x'));
        $this->assertTrue(Arr::isAssoc(['a' => 1]));
        $this->assertFalse(Arr::isAssoc([1, 2]));
    }

    public function testNumberAndMoneyHelpers(): void
    {
        $this->assertSame('1,234.50', Number::format(1234.5, 2));
        $this->assertSame('1.5K', Number::abbreviate(1500));
        $this->assertSame('2M', Number::abbreviate(2000000));
        $this->assertSame('1.00 KB', Number::fileSize(1024));
        $this->assertSame('75%', Number::percent(75));
        $this->assertSame(50.0, Number::ratioPercent(1, 2));
        $this->assertSame(10, Number::clamp(99, 0, 10));
        $this->assertSame('21st', Number::ordinal(21));
        $this->assertSame('12th', Number::ordinal(12));

        $a = Money::fromMajor(10.25, 'USD');
        $b = Money::fromMinor(575, 'USD');
        $sum = $a->add($b);
        $this->assertSame(1600, $sum->minor());
        $this->assertSame('$16.00', $sum->format());
        $this->assertSame('₦1,500.00', Money::formatAmount(1500, 'NGN'));
    }

    public function testUrlHelpers(): void
    {
        $url = Url::build('https://example.com/search', ['q' => 'ace'], 'top');
        $this->assertSame('https://example.com/search?q=ace#top', $url);
        $this->assertSame('https://example.com/search?q=ace&page=2#top', Url::withQuery($url, ['page' => 2]));
        $this->assertSame('https://example.com/search#top', Url::withoutQuery($url, ['q']));
        $this->assertTrue(Url::isAbsolute($url));
        $this->assertTrue(Url::isSameHost($url, 'https://example.com/about'));
        $this->assertSame('', Url::sanitize('javascript:alert(1)'));

        $signed = Url::signed('https://example.com/download?file=1', 'secret', 60);
        $this->assertTrue(Url::verifySigned($signed, 'secret'));
        $this->assertFalse(Url::verifySigned($signed, 'wrong-secret'));
    }

    public function testGeoUnitExportRetryAndCrypto(): void
    {
        // Lagos to Abuja ~ 530-545 km
        $dist = Geo::distance(6.5244, 3.3792, 9.0765, 7.3986, 'km');
        $this->assertGreaterThan(500, $dist);
        $this->assertLessThan(600, $dist);
        $this->assertTrue(Geo::isValidCoordinates(6.5244, 3.3792));
        $this->assertFalse(Geo::isValidCoordinates(100.0, 0.0));
        $box = Geo::boundingBox(6.5244, 3.3792, 10.0);
        $this->assertLessThan($box['max_lat'], $box['min_lat']);

        $this->assertEqualsWithDelta(2.20462, Unit::weight(1, 'kg', 'lb'), 0.001);
        $this->assertEqualsWithDelta(1000.0, Unit::length(1, 'km', 'm'), 0.001);
        $this->assertEqualsWithDelta(212.0, Unit::temperature(100, 'C', 'F'), 0.001);
        $this->assertSame('1h 1m 5s', Unit::duration(3665));

        $csv = Export::toCsv([['=SUM(A1)', 'ok']], ['Formula', 'Status']);
        $this->assertStringContainsString("'=SUM(A1)", $csv);
        $parsed = Export::fromCsv($csv);
        $this->assertCount(1, $parsed);
        $this->assertSame('ok', $parsed[0]['Status']);

        if (class_exists(\ZipArchive::class)) {
            $xlsxBinary = Export::toXlsx([['Ada', 42, '=SUM(A1)']], ['Name', 'Score', 'Formula'], 'Users');
            $this->assertStringStartsWith('PK', $xlsxBinary);
        }

        $attempts = 0;
        $result = Retry::times(3, static function (int $n) use (&$attempts): string {
            $attempts = $n;
            if ($n < 2) {
                throw new \RuntimeException('transient');
            }
            return 'done';
        });
        $this->assertSame('done', $result);
        $this->assertSame(2, $attempts);

        $cipher = Crypto::encrypt('secret-message', 'test-key');
        $this->assertSame('secret-message', Crypto::decrypt($cipher, 'test-key'));
        $this->assertNull(Crypto::decrypt($cipher, 'wrong-key'));
        $sig = Crypto::hmacSign('payload', 'test-key');
        $this->assertTrue(Crypto::hmacVerify('payload', $sig, 'test-key'));
        $this->assertMatchesRegularExpression('/^\d{6}$/', Crypto::otp(6));
        $this->assertNotEmpty(Crypto::token(16));
    }
}
