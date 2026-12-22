<?php

namespace Ace\Relations;

use Ace\Model;

/**
 * BelongsTo — Inverse One-to-One or Many-to-One Relationship
 *
 * Example:
 *   // Post model:
 *   public function user(): BelongsTo {
 *       return $this->belongsTo(User::class);
 *   }
 *
 * Usage:
 *   $post->user; // User instance or null
 *   $post->user()->first();
 */
class BelongsTo extends Relation
{
    protected string $foreignKey;
    protected string $ownerKey;

    public function __construct(Model $parent, string $relatedClass, ?string $foreignKey = null, ?string $ownerKey = null)
    {
        $relatedInstance = new $relatedClass();
        $this->ownerKey = $ownerKey ?? $relatedInstance->primaryKey();

        if ($foreignKey === null) {
            $shortName = strtolower((new \ReflectionClass($relatedClass))->getShortName());
            $this->foreignKey = $shortName . '_id';
        } else {
            $this->foreignKey = $foreignKey;
        }

        parent::__construct($parent, $relatedClass);
    }

    protected function addConstraints(): void
    {
        $foreignVal = $this->parent->attributes[$this->foreignKey] ?? $this->parent->{$this->foreignKey} ?? null;
        if ($foreignVal !== null) {
            $this->query->where($this->ownerKey, $foreignVal);
        } else {
            $this->query->whereRaw('0 = 1');
        }
    }

    public function getForeignKey(): string
    {
        return $this->foreignKey;
    }

    public function getOwnerKey(): string
    {
        return $this->ownerKey;
    }

    public function getResults(): ?Model
    {
        return $this->query->first();
    }

    public function eagerLoad(array $parents, string $relationName): void
    {
        $values = [];
        foreach ($parents as $parent) {
            $value = $parent->{$this->foreignKey};
            if ($value !== null) {
                $values[] = $value;
            }
        }
        $values = array_values(array_unique($values));
        $records = $values === [] ? [] : $this->relatedClass::query()->onConnection($this->query->getConnectionName())->whereIn($this->ownerKey, $values)->get();
        $grouped = [];
        foreach ($records as $record) {
            $grouped[(string)$record->{$this->ownerKey}] = $record;
        }
        foreach ($parents as $parent) {
            $key = (string)$parent->{$this->foreignKey};
            $parent->setRelation($relationName, $grouped[$key] ?? null);
        }
    }
}
