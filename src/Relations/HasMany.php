<?php

namespace Ace\Relations;

use Ace\Model;

/**
 * HasMany — One-to-Many Relationship
 *
 * Example:
 *   // User model:
 *   public function posts(): HasMany {
 *       return $this->hasMany(Post::class);
 *   }
 *
 * Usage:
 *   $user->posts; // array of Post instances
 *   $user->posts()->where('status', 'active')->orderBy('id', 'DESC')->get();
 */
class HasMany extends Relation
{
    protected string $foreignKey;
    protected string $localKey;

    public function __construct(Model $parent, string $relatedClass, ?string $foreignKey = null, ?string $localKey = null)
    {
        $this->localKey = $localKey ?? $parent->primaryKey();

        if ($foreignKey === null) {
            $shortName = strtolower((new \ReflectionClass($parent))->getShortName());
            $this->foreignKey = $shortName . '_id';
        } else {
            $this->foreignKey = $foreignKey;
        }

        parent::__construct($parent, $relatedClass);
    }

    protected function addConstraints(): void
    {
        $localVal = $this->parent->attributes[$this->localKey] ?? $this->parent->{$this->localKey} ?? null;
        if ($localVal !== null) {
            $this->query->where($this->foreignKey, $localVal);
        } else {
            // Unsaved model: match nothing
            $this->query->whereRaw('0 = 1');
        }
    }

    public function getForeignKey(): string
    {
        return $this->foreignKey;
    }

    public function getLocalKey(): string
    {
        return $this->localKey;
    }

    public function getResults(): array
    {
        return $this->query->get();
    }

    public function eagerLoad(array $parents, string $relationName): void
    {
        $values = [];
        foreach ($parents as $parent) {
            $value = $parent->{$this->localKey};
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
        $records = $this->relatedClass::query()->onConnection($this->query->getConnectionName())->whereIn($this->foreignKey, $values)->get();
        $grouped = [];
        foreach ($records as $record) {
            $key = (string)$record->{$this->foreignKey};
            $grouped[$key][] = $record;
        }
        foreach ($parents as $parent) {
            $key = (string)$parent->{$this->localKey};
            $parent->setRelation($relationName, $grouped[$key] ?? []);
        }
    }
}
