<?php

namespace Ace\Relations;

use Ace\Application;
use Ace\Model;
use PDO;

/**
 * BelongsToMany — Many-to-Many Relationship via Pivot Table
 *
 * Example:
 *   // User model:
 *   public function roles(): BelongsToMany {
 *       return $this->belongsToMany(Role::class, 'role_user', 'user_id', 'role_id');
 *   }
 *
 * Usage:
 *   $user->roles; // array of Role instances
 *   $user->roles()->where('name', 'admin')->get();
 *   $user->roles()->attach($roleId);
 *   $user->roles()->detach($roleId);
 *   $user->roles()->sync([1, 2, 3]);
 */
class BelongsToMany extends Relation
{
    protected string $pivotTable;
    protected string $foreignPivotKey;
    protected string $relatedPivotKey;
    protected string $parentKey;
    protected string $relatedKey;

    public function __construct(
        Model $parent,
        string $relatedClass,
        ?string $pivotTable = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null
    ) {
        $this->parentKey = $parentKey ?? $parent->primaryKey();
        $relatedInstance = new $relatedClass();
        $this->relatedKey = $relatedKey ?? $relatedInstance->primaryKey();

        $parentShort = strtolower((new \ReflectionClass($parent))->getShortName());
        $relatedShort = strtolower((new \ReflectionClass($relatedClass))->getShortName());

        $this->foreignPivotKey = $foreignPivotKey ?? $parentShort . '_id';
        $this->relatedPivotKey = $relatedPivotKey ?? $relatedShort . '_id';

        if ($pivotTable === null) {
            // Default convention: alphabetical order of model singular names separated by underscore
            $names = [$parentShort, $relatedShort];
            sort($names);
            $this->pivotTable = implode('_', $names);
        } else {
            $this->pivotTable = $pivotTable;
        }

        parent::__construct($parent, $relatedClass);
    }

    protected function addConstraints(): void
    {
        $parentVal = $this->parent->attributes[$this->parentKey] ?? $this->parent->{$this->parentKey} ?? null;
        $relatedTable = $this->relatedClass::tableName();

        // Join the pivot table
        $this->query->join(
            $this->pivotTable,
            "{$this->pivotTable}.{$this->relatedPivotKey}",
            '=',
            "{$relatedTable}.{$this->relatedKey}"
        );

        // Select related table columns
        $this->query->select("{$relatedTable}.*");

        if ($parentVal !== null) {
            $this->query->where("{$this->pivotTable}.{$this->foreignPivotKey}", $parentVal);
        } else {
            $this->query->whereRaw('0 = 1');
        }
    }

    public function getPivotTable(): string
    {
        return $this->pivotTable;
    }

    public function getForeignPivotKey(): string
    {
        return $this->foreignPivotKey;
    }

    public function getRelatedPivotKey(): string
    {
        return $this->relatedPivotKey;
    }

    public function getParentKey(): string
    {
        return $this->parentKey;
    }

    public function getRelatedKey(): string
    {
        return $this->relatedKey;
    }

    public function getResults(): array
    {
        return $this->query->get();
    }

    /**
     * Eager-load the related models in a single pivot join query.
     */
    public function eagerLoad(array $parents, string $relationName): void
    {
        $values = [];
        foreach ($parents as $parent) {
            $value = $parent->{$this->parentKey};
            if ($value !== null) {
                $values[] = $value;
            }
        }
        $values = array_values(array_unique($values));

        if (empty($values)) {
            foreach ($parents as $parent) {
                $parent->setRelation($relationName, []);
            }
            return;
        }

        $relatedTable = $this->relatedClass::tableName();
        $pivot = $this->quoteIdentifier($this->pivotTable);
        $parentAlias = '__ace_pivot_parent';

        $query = $this->relatedClass::query()
            ->onConnection($this->query->getConnectionName())
            ->select($relatedTable . '.*')
            ->addSelectRaw(
                $pivot . '.' . $this->quoteIdentifier($this->foreignPivotKey) . ' AS ' . $this->quoteIdentifier($parentAlias)
            )
            ->join(
                $this->pivotTable,
                $this->pivotTable . '.' . $this->relatedPivotKey,
                '=',
                $relatedTable . '.' . $this->relatedKey
            )
            ->whereIn($this->pivotTable . '.' . $this->foreignPivotKey, $values);

        $records = $query->get();
        $grouped = [];
        foreach ($records as $record) {
            $parentKey = $record->raw($parentAlias) ?? $record->{$parentAlias};
            $record->makeHidden($parentAlias);
            $grouped[(string) $parentKey][] = $record;
        }

        foreach ($parents as $parent) {
            $key = (string) $parent->{$this->parentKey};
            $parent->setRelation($relationName, $grouped[$key] ?? []);
        }
    }

    protected function database(): ?\Ace\Database
    {
        return $this->query->getDatabase() ?? (Application::$app->db ?? null);
    }

    protected function parentValue(): int|string|null
    {
        return $this->parent->attributes[$this->parentKey] ?? $this->parent->{$this->parentKey} ?? null;
    }

    /**
     * Attach a related ID to the pivot table.
     */
    public function attach(int|string $id, array $attributes = []): bool
    {
        $db = $this->database();
        if (!$db) {
            return false;
        }

        $parentVal = $this->parentValue();
        if ($parentVal === null) {
            return false;
        }

        $record = array_merge($attributes, [
            $this->foreignPivotKey => $parentVal,
            $this->relatedPivotKey => $id,
        ]);

        $columns = array_keys($record);
        $fields = implode(', ', array_map(fn($col) => $this->quoteIdentifier($col), $columns));
        $placeholders = implode(', ', array_map(fn($col) => ":$col", $columns));

        $table = $this->quoteIdentifier($this->pivotTable);
        $stmt = $db->prepare("INSERT INTO {$table} ($fields) VALUES ($placeholders)");
        return $stmt->execute($record);
    }

    /**
     * Detach related ID(s) from the pivot table.
     */
    public function detach(int|string|array|null $ids = null): int
    {
        $db = $this->database();
        if (!$db) {
            return 0;
        }

        $parentVal = $this->parentValue();
        if ($parentVal === null) {
            return 0;
        }

        $table = $this->quoteIdentifier($this->pivotTable);
        $foreignKey = $this->quoteIdentifier($this->foreignPivotKey);

        if ($ids === null) {
            // Detach all
            $stmt = $db->prepare("DELETE FROM {$table} WHERE {$foreignKey} = :pid");
            $stmt->execute(['pid' => $parentVal]);
            return $stmt->rowCount();
        }

        $idList = is_array($ids) ? $ids : [$ids];
        if (empty($idList)) {
            return 0;
        }

        $relatedKey = $this->quoteIdentifier($this->relatedPivotKey);
        $placeholders = implode(',', array_fill(0, count($idList), '?'));
        $stmt = $db->prepare("DELETE FROM {$table} WHERE {$foreignKey} = ? AND {$relatedKey} IN ($placeholders)");
        $stmt->execute(array_merge([$parentVal], array_values($idList)));
        return $stmt->rowCount();
    }

    /**
     * Synchronize pivot records with a given list of IDs inside a transaction.
     *
     * @return array{attached: array, detached: array, updated: array}
     */
    public function sync(array $ids, bool $detaching = true): array
    {
        $db = $this->database();
        if (!$db) {
            return ['attached' => [], 'detached' => [], 'updated' => []];
        }

        $parentVal = $this->parentValue();
        if ($parentVal === null) {
            return ['attached' => [], 'detached' => [], 'updated' => []];
        }

        $ids = array_values(array_unique($ids));

        return $db->transaction(function () use ($ids, $detaching, $parentVal, $db): array {
            $table = $this->quoteIdentifier($this->pivotTable);
            $foreignKey = $this->quoteIdentifier($this->foreignPivotKey);
            $relatedKey = $this->quoteIdentifier($this->relatedPivotKey);

            $stmt = $db->prepare("SELECT {$relatedKey} FROM {$table} WHERE {$foreignKey} = :pid");
            $stmt->execute(['pid' => $parentVal]);
            $existing = array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

            $target = array_map('strval', $ids);
            $detachIds = $detaching ? array_values(array_diff($existing, $target)) : [];
            $attachIds = array_values(array_diff($target, $existing));

            if (!empty($detachIds)) {
                $this->detach($detachIds);
            }
            foreach ($attachIds as $id) {
                $this->attach($id);
            }

            return [
                'attached' => $attachIds,
                'detached' => $detachIds,
                'updated' => [],
            ];
        });
    }

    /**
     * Attach IDs that are not already present without detaching existing ones.
     */
    public function syncWithoutDetaching(array $ids): array
    {
        return $this->sync($ids, false);
    }
}
