<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\QueryFilter;
use Ace\Request;
use Ace\Exceptions\ValidationException;
use Tests\Unit\FilterArticleModel;

class QueryFilterTest extends TestCase
{
    protected function tearDown(): void
    {
        $_GET = [];
        $_SERVER = [];
    }

    public function test_applies_filters_search_and_sort(): void
    {
        $_GET = [
            'search' => 'john',
            'filter' => [
                'status' => 'active',
                'views' => ['gte' => '100'],
                'id' => ['in' => '1,2,3'],
            ],
            'sort' => 'name,-id',
        ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/articles';

        $filter = QueryFilter::for(new Request())
            ->filters(['status', 'views', 'id'])
            ->searchable(['name', 'email'])
            ->sortable(['name', 'id'])
            ->apply(FilterArticleModel::query());

        $sql = $filter->builder()->toSql();
        $bindings = $filter->builder()->getBindings();

        $this->assertStringContainsString('`status` = :p_0_status', $sql);
        $this->assertStringContainsString('`views` >= :p_1_views', $sql);
        $this->assertStringContainsString('`id` IN (', $sql);
        $this->assertStringContainsString('LOWER(`name`) LIKE', $sql);
        $this->assertStringContainsString('ORDER BY `name` ASC, `id` DESC', $sql);
        $this->assertEquals('active', $bindings['p_0_status']);
        $this->assertEquals('100', $bindings['p_1_views']);
    }

    public function test_invalid_filter_or_sort_throws_validation_exception(): void
    {
        $_GET = [
            'filter' => ['password_hash' => 'x'],
            'sort' => 'secret_column',
        ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/articles';

        try {
            QueryFilter::for(new Request())
                ->filters(['status'])
                ->sortable(['name'])
                ->apply(FilterArticleModel::query());
            $this->fail('Expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertEquals(422, $e->getCode());
            $errors = $e->errors();
            $this->assertArrayHasKey('filter.password_hash', $errors);
            $this->assertArrayHasKey('sort', $errors);
        }
    }

    public function test_per_page_is_clamped_to_max(): void
    {
        $_GET = ['per_page' => '9999'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/articles';

        $filter = QueryFilter::for(new Request())->perPage(15, 100);
        $this->assertEquals(100, $filter->requestedPerPage());

        $_GET = ['per_page' => '0'];
        $filter2 = QueryFilter::for(new Request())->perPage(15, 100);
        $this->assertEquals(1, $filter2->requestedPerPage());
    }

    public function test_offset_operator_with_null_boolean_works(): void
    {
        $_GET = ['filter' => ['views' => ['null' => 'true']], 'sort' => '-name'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/articles';

        $filter = QueryFilter::for(new Request())
            ->filters(['views'])
            ->sortable(['name'])
            ->apply(FilterArticleModel::query());

        $sql = $filter->builder()->toSql();
        $this->assertStringContainsString('`views` IS NULL', $sql);
        $this->assertStringContainsString('ORDER BY `name` DESC', $sql);
    }
}
