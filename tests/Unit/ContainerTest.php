<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Container;

class ContainerTest extends TestCase
{
    public function test_binding_and_instance_support(): void
    {
        $container = new Container();
        $container->singleton(\stdClass::class);

        $this->assertTrue($container->has(\stdClass::class));
        $this->assertTrue($container->bound(\stdClass::class));
        $this->assertInstanceOf(\stdClass::class, $container->resolve(\stdClass::class));
    }

    public function test_callable_method_injection(): void
    {
        $container = new Container();
        $instance = new class {
            public function sum(int $a, int $b = 2): int
            {
                return $a + $b;
            }
        };

        $this->assertEquals(7, $container->call([$instance, 'sum'], ['a' => 5]));
    }
}
