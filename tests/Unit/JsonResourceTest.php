<?php

namespace Tests\Unit;

use Ace\JsonResource;
use Ace\Model;
use Ace\Request;
use PHPUnit\Framework\TestCase;

class JsonResourceTestModel extends Model
{
    public int $relationReads = 0;

    public static function tableName(): string { return 'resource_test_models'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }

    public function comments(): array
    {
        $this->relationReads++;
        return [];
    }
}

class JsonResourceTestItem extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->whenHas('name'),
            'name_upper' => $this->whenHas('name', fn($name) => strtoupper($name)),
            'nickname' => $this->whenHas('nickname'),
            'comments' => $this->whenLoaded('comments'),
            'comments_count' => $this->whenCounted('comments'),
            'likes_votes_sum' => $this->whenAggregated('likes', 'votes', 'sum'),
            'visible' => $this->when(true, fn() => 'yes'),
            'fallback' => $this->when(false, 'hidden', 'shown'),
            'nullable' => $this->whenNotNull(null),
            $this->merge(['kind' => 'item']),
            $this->mergeWhen($this->id === 2, fn() => ['featured' => true]),
            $this->mergeUnless(false, ['is_public' => true]),
        ];
    }
}

class JsonResourceTest extends TestCase
{
    public function test_conditionals_and_merges_are_resolved_without_loading_relations(): void
    {
        $model = new JsonResourceTestModel();
        $model->forceFill(['id' => 1, 'name' => 'Ada', 'nickname' => null]);

        $resolved = (new JsonResourceTestItem($model))->resolve(new Request());

        $this->assertSame([
            'data' => [
                'id' => 1,
                'name' => 'Ada',
                'name_upper' => 'ADA',
                'nickname' => null,
                'visible' => 'yes',
                'fallback' => 'shown',
                'kind' => 'item',
                'is_public' => true,
            ],
        ], $resolved);
        $this->assertSame(0, $model->relationReads);
    }

    public function test_loaded_relations_and_collection_resources_are_supported(): void
    {
        $first = new JsonResourceTestModel();
        $first->forceFill(['id' => 1, 'name' => 'Ada']);
        $first->setRelation('comments', [['id' => 9]]);

        $second = new JsonResourceTestModel();
        $second->forceFill([
            'id' => 2,
            'name' => 'Lin',
            'comments_count' => 4,
            'likes_votes_sum' => 12,
        ]);

        $collection = JsonResourceTestItem::resourceCollection([$first, $second])
            ->additional(['meta' => ['source' => 'test']]);

        $this->assertInstanceOf(JsonResource::class, $collection);
        $this->assertSame([
            'data' => [
                [
                    'id' => 1,
                    'name' => 'Ada',
                    'name_upper' => 'ADA',
                    'comments' => [['id' => 9]],
                    'visible' => 'yes',
                    'fallback' => 'shown',
                    'kind' => 'item',
                    'is_public' => true,
                ],
                [
                    'id' => 2,
                    'name' => 'Lin',
                    'name_upper' => 'LIN',
                    'comments_count' => 4,
                    'likes_votes_sum' => 12,
                    'visible' => 'yes',
                    'fallback' => 'shown',
                    'kind' => 'item',
                    'featured' => true,
                    'is_public' => true,
                ],
            ],
            'meta' => ['source' => 'test'],
        ], $collection->resolve(new Request()));
        $this->assertSame(0, $first->relationReads);
    }

    public function test_existing_array_collection_api_remains_available(): void
    {
        $model = new JsonResourceTestModel();
        $model->forceFill(['id' => 3, 'name' => 'Grace']);

        $this->assertSame([
            [
                'id' => 3,
                'name' => 'Grace',
                'name_upper' => 'GRACE',
                'visible' => 'yes',
                'fallback' => 'shown',
                'kind' => 'item',
                'is_public' => true,
            ],
        ], JsonResourceTestItem::collection([$model]));
    }

    public function test_nested_values_additional_data_and_json_encoding_are_supported(): void
    {
        $resource = (new JsonResource([
            'created_at' => new \DateTimeImmutable('2026-01-02T03:04:05+00:00'),
            'child' => new JsonResource(['name' => 'child']),
        ]))->additional(['meta' => ['version' => 1]]);

        $decoded = json_decode($resource->toResponse(), true);

        $this->assertSame('2026-01-02T03:04:05+00:00', $decoded['data']['created_at']);
        $this->assertSame(['name' => 'child'], $decoded['data']['child']);
        $this->assertSame(['version' => 1], $decoded['meta']);
    }

    public function test_fluent_resource_collection_supports_paginators(): void
    {
        $model = new JsonResourceTestModel();
        $model->forceFill(['id' => 8, 'name' => 'Katherine']);
        $paginator = new \Ace\Paginator([$model], 10, 5, 1, ['path' => '/api/models', 'query' => []]);

        $result = JsonResourceTestItem::collect($paginator)->resolve(new Request());

        $this->assertSame('Katherine', $result['data'][0]['name']);
        $this->assertSame(10, $result['meta']['total']);
        $this->assertArrayHasKey('next', $result['links']);
    }

    public function test_collection_caches_one_shot_iterables(): void
    {
        $items = (static function () {
            yield ['id' => 4, 'name' => 'Margaret'];
        })();
        $collection = JsonResourceTestItem::collect($items);

        $this->assertCount(1, $collection);
        $this->assertSame($collection->toArray(), $collection->toArray());
    }
}