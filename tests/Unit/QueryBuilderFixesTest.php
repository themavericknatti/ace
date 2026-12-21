<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Model;

class FilterArticleModel extends Model
{
    public static function tableName(): string { return 'articles'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }
}

class QueryBuilderFixesTest extends TestCase
{
    public function test_interleaved_or_where_is_grouped_correctly(): void
    {
        $sql = FilterArticleModel::query()
            ->where('status', 'active')
            ->orWhere('status', 'pending')
            ->where('tenant_id', 5)
            ->toSql();

        $this->assertStringContainsString(
            '((`status` = :p_0_status OR `status` = :p_1_status) AND `tenant_id` = :p_2_tenantid)',
            $sql
        );
    }

    public function test_where_null_compiles_to_is_null(): void
    {
        $qb = FilterArticleModel::query()->where('deleted_at', null);
        $this->assertStringContainsString('`deleted_at` IS NULL', $qb->toSql());
        $this->assertCount(0, $qb->getBindings());

        $qb2 = FilterArticleModel::query()->where('deleted_at', '!=', null);
        $this->assertStringContainsString('`deleted_at` IS NOT NULL', $qb2->toSql());

        $qb3 = FilterArticleModel::query()->orWhereNull('deleted_at')->where('published', 1);
        $this->assertStringContainsString('IS NULL', $qb3->toSql());
    }

    public function test_multiple_order_by_columns_accumulate(): void
    {
        $sql = FilterArticleModel::query()
            ->orderBy('name', 'ASC')
            ->orderBy('id', 'DESC')
            ->toSql();

        $this->assertStringContainsString('ORDER BY `name` ASC, `id` DESC', $sql);
    }

    public function test_where_not_in_and_where_group(): void
    {
        $qb = FilterArticleModel::query()
            ->where('status', 'active')
            ->whereNotIn('id', [1, 2])
            ->whereGroup(fn($q) => $q->where('views', '>', 10)->orWhere('views', '<', 5))
            ->where('tenant_id', 3);

        $sql = $qb->toSql();
        $this->assertStringContainsString('`id` NOT IN (:notin_1_0, :notin_1_1)', $sql);
        $this->assertStringContainsString('(`views` > :grp', $sql);
        $this->assertStringContainsString('OR `views` <', $sql);
        $this->assertStringContainsString('`tenant_id` = :p_', $sql);
        $this->assertEquals('active', $qb->getBindings()['p_0_status']);
    }

    public function test_search_escapes_like_wildcards_and_is_case_insensitive(): void
    {
        $qb = FilterArticleModel::query()->search(['name', 'email'], '50%');
        $sql = $qb->toSql();

        $this->assertStringContainsString('LOWER(`name`) LIKE LOWER(:search', $sql);
        $this->assertStringContainsString('OR LOWER(`email`) LIKE', $sql);
        $this->assertStringContainsString("ESCAPE '!'", $sql);

        $binding = array_values($qb->getBindings())[0];
        $this->assertEquals('%50!%%', $binding);
    }

    public function test_offset_without_limit_includes_driver_safe_limit(): void
    {
        $sql = FilterArticleModel::query()->offset(5)->toSql();
        $this->assertMatchesRegularExpression('/OFFSET 5/', $sql);
        $this->assertMatchesRegularExpression('/LIMIT (-1|18446744073709551615) OFFSET 5/', $sql);
    }

    public function test_when_applies_condition_conditionally(): void
    {
        $qb = FilterArticleModel::query()
            ->when(true, fn($q) => $q->where('active', 1))
            ->when(false, fn($q) => $q->where('archived', 1));

        $sql = $qb->toSql();
        $this->assertStringContainsString('`active` = :p_0_active', $sql);
        $this->assertStringNotContainsString('archived', $sql);
    }
}
