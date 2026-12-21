<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Validator;

class ValidatorFixesTest extends TestCase
{
    public function test_regex_rule_with_pipe_is_not_split(): void
    {
        $validator = Validator::make(
            ['code' => 'abc'],
            ['code' => 'required|regex:/^(abc|xyz)$/']
        );

        $this->assertTrue($validator->passes(), implode(', ', array_merge(...array_values($validator->errors()))));
    }

    public function test_regex_rule_still_fails_invalid_values(): void
    {
        $validator = Validator::make(
            ['code' => 'nope'],
            ['code' => 'required|regex:/^(abc|xyz)$/']
        );

        $this->assertTrue($validator->fails());
    }

    public function test_nullable_and_sometimes_rules(): void
    {
        $validator = Validator::make(
            ['name' => 'Jane', 'bio' => ''],
            [
                'name' => 'required|string|max:20',
                'bio' => 'nullable|string|max:10',
                'nickname' => 'sometimes|required|string',
            ]
        );

        $this->assertTrue($validator->passes());
        $this->assertArrayHasKey('bio', $validator->validated());
        $this->assertNull($validator->validated()['bio']);
        $this->assertArrayNotHasKey('nickname', $validator->validated());
    }

    public function test_min_max_use_string_length_unless_numeric_rule_present(): void
    {
        $stringTooLong = Validator::make(
            ['code' => '123456'],
            ['code' => 'string|max:5']
        );
        $this->assertTrue($stringTooLong->fails());

        $numericOk = Validator::make(
            ['amount' => '123456'],
            ['amount' => 'numeric|max:999999']
        );
        $this->assertTrue($numericOk->passes());

        $numericTooHigh = Validator::make(
            ['amount' => '1000'],
            ['amount' => 'numeric|max:999']
        );
        $this->assertTrue($numericTooHigh->fails());
    }

    public function test_new_basic_rules(): void
    {
        $validator = Validator::make(
            [
                'tags' => ['a', 'b'],
                'ip' => '127.0.0.1',
                'uuid' => '123e4567-e89b-12d3-a456-426614174000',
                'flag' => 'true',
            ],
            [
                'tags' => 'array',
                'ip' => 'ip',
                'uuid' => 'uuid',
                'flag' => 'boolean',
            ]
        );

        $this->assertTrue($validator->passes());
        $this->assertTrue($validator->validated()['tags'] === ['a', 'b']);
    }
}
