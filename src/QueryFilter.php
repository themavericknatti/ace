<?php

namespace Ace;

use Ace\Exceptions\ValidationException;

/**
 * QueryFilter — Whitelisted search, filtering, sorting and pagination from request input.
 *
 * Supported query string syntax:
 *   ?search=term                    (searches searchable() columns)
 *   ?filter[status]=active          (equality; whitelist via filters())
 *   ?filter[price][gte]=100         (operators: eq, ne, gt, gte, lt, lte, like, in, not_in, null, not_null)
 *   ?filter[id][in]=1,2,3           (comma-separated list)
 *   ?sort=name,-created_at          (- prefix = descending; whitelist via sortable())
 *   ?page=2&per_page=25             (per_page clamped to maxPerPage)
 *
 * Usage:
 *   $filter = QueryFilter::for($request)
 *       ->filters(['status', 'category_id'])
 *       ->searchable(['name', 'email'])
 *       ->sortable(['name', 'created_at'])
 *       ->defaultSort('-created_at');
 *   $paginator = $filter->apply(User::query())->paginate();
 */
class QueryFilter
{
    protected Request $request;

    /** @var string[]|null null means all filter columns are allowed */
    protected ?array $allowedFilters = null;
    protected array $searchable = [];
    protected array $sortable = [];
    protected ?string $defaultSort = null;
    protected int $defaultPerPage = 15;
    protected int $maxPerPage = 100;
    protected bool $strict = true;
    protected array $errors = [];

    protected QueryBuilder $builder;

    public function __construct(?Request $request = null)
    {
        $app = isset(Application::$app) ? Application::$app : null;
        $this->request = $request ?? ($app?->request ?? new Request());
        $this->maxPerPage = (int) ($app?->config['pagination']['max_per_page'] ?? 100);
    }

    public static function for(?Request $request = null): self
    {
        return new self($request);
    }

    public function filters(array $columns): self
    {
        $this->allowedFilters = array_values(array_map('strval', $columns));
        return $this;
    }

    public function searchable(array $columns): self
    {
        $this->searchable = array_values(array_map('strval', $columns));
        return $this;
    }

    public function sortable(array $columns): self
    {
        $this->sortable = array_values(array_map('strval', $columns));
        return $this;
    }

    public function defaultSort(string $sort): self
    {
        $this->defaultSort = $sort;
        return $this;
    }

    public function perPage(int $default, ?int $max = null): self
    {
        $this->defaultPerPage = max(1, $default);
        if ($max !== null) {
            $this->maxPerPage = max(1, $max);
        }
        return $this;
    }

    public function strict(bool $strict = true): self
    {
        $this->strict = $strict;
        return $this;
    }

    /**
     * Apply the parsed filters/search/sort to the given query builder.
     */
    public function apply(QueryBuilder $builder): self
    {
        $this->builder = $builder;

        $this->applyFilters();
        $this->applySearch();
        $this->applySort();

        if (!empty($this->errors) && $this->strict) {
            throw ValidationException::withErrors($this->errors);
        }

        return $this;
    }

    /**
     * Paginate the applied query using the requested page/per_page (clamped).
     */
    public function paginate(?int $perPage = null, ?int $page = null): Paginator
    {
        $perPage = $perPage ?? $this->requestedPerPage();
        $page = $page ?? $this->requestedPage();

        return $this->builder->paginate($perPage, $page, 'page', $this->maxPerPage);
    }

    public function builder(): QueryBuilder
    {
        return $this->builder;
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public function requestedPage(): int
    {
        $raw = $this->request->query('page', 1);
        return is_numeric($raw) ? max(1, (int) $raw) : 1;
    }

    public function requestedPerPage(): int
    {
        $raw = $this->request->query('per_page', $this->defaultPerPage);
        $perPage = is_numeric($raw) ? (int) $raw : $this->defaultPerPage;
        return max(1, min($perPage, $this->maxPerPage));
    }

    /**
     * Maximum accepted per_page value.
     */
    public function maxPerPage(): int
    {
        return $this->maxPerPage;
    }

    protected function applyFilters(): void
    {
        $filters = $this->request->query('filter', []);
        if (!is_array($filters)) {
            return;
        }

        foreach ($filters as $column => $value) {
            $column = (string) $column;
            if (!$this->isFilterAllowed($column)) {
                $this->addError('filter.' . $column, 'Unknown or disallowed filter.');
                continue;
            }

            if (is_array($value)) {
                // Operator map: filter[price][gte]=100
                foreach ($value as $operator => $operatorValue) {
                    $operator = strtolower((string) $operator);
                    if (!$this->applyFilterOperator($column, $operator, $operatorValue)) {
                        $this->addError('filter.' . $column, 'Unsupported filter operator: ' . $operator);
                    }
                }
                continue;
            }

            // Simple equality: filter[status]=active
            $this->builder->where($column, $value);
        }
    }

    protected function applyFilterOperator(string $column, string $operator, mixed $value): bool
    {
        switch ($operator) {
            case 'eq':
            case '=':
                $this->builder->where($column, $value);
                return true;
            case 'ne':
            case 'neq':
            case '!=':
                $this->builder->where($column, '!=', $value);
                return true;
            case 'gt':
            case '>':
                $this->builder->where($column, '>', $value);
                return true;
            case 'gte':
            case '>=':
                $this->builder->where($column, '>=', $value);
                return true;
            case 'lt':
            case '<':
                $this->builder->where($column, '<', $value);
                return true;
            case 'lte':
            case '<=':
                $this->builder->where($column, '<=', $value);
                return true;
            case 'like':
                $this->builder->whereLike($column, (string) $value, 'AND', true);
                return true;
            case 'in':
                $values = is_array($value) ? $value : array_map('trim', explode(',', (string) $value));
                $values = array_values(array_filter($values, static fn($v) => $v !== ''));
                $this->builder->whereIn($column, $values);
                return true;
            case 'not_in':
                $values = is_array($value) ? $value : array_map('trim', explode(',', (string) $value));
                $values = array_values(array_filter($values, static fn($v) => $v !== ''));
                $this->builder->whereNotIn($column, $values);
                return true;
            case 'null':
                $whereNull = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
                if ($whereNull) {
                    $this->builder->whereNull($column);
                } else {
                    $this->builder->whereNotNull($column);
                }
                return true;
            case 'not_null':
                $this->builder->whereNotNull($column);
                return true;
        }

        return false;
    }

    protected function applySearch(): void
    {
        $term = $this->request->query('search', $this->request->query('q', ''));
        if (!is_string($term) || trim($term) === '' || empty($this->searchable)) {
            return;
        }

        $this->builder->search($this->searchable, $term);
    }

    protected function applySort(): void
    {
        $sort = $this->request->query('sort', $this->defaultSort);
        if (!is_string($sort) || trim($sort) === '') {
            return;
        }

        foreach (explode(',', $sort) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            $descending = str_starts_with($part, '-');
            $column = ltrim($part, '+-');

            if (!$this->isSortAllowed($column)) {
                $this->addError('sort', 'Unknown or disallowed sort field: ' . $column);
                continue;
            }

            $this->builder->orderBy($column, $descending ? 'DESC' : 'ASC');
        }
    }

    protected function isFilterAllowed(string $column): bool
    {
        if ($this->allowedFilters === null) {
            return true;
        }
        return in_array($column, $this->allowedFilters, true);
    }

    protected function isSortAllowed(string $column): bool
    {
        if (empty($this->sortable)) {
            return false;
        }
        return in_array($column, $this->sortable, true);
    }

    protected function addError(string $key, string $message): void
    {
        $this->errors[$key][] = $message;
    }
}
