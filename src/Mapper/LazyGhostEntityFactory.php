<?php

declare(strict_types=1);

namespace Componenta\Cycle\Mapper;

use Cycle\ORM\Reference\ReferenceInterface;
use Cycle\ORM\Relation\ActiveRelationInterface;
use Cycle\ORM\Relation\HasMany;
use Cycle\ORM\Relation\ManyToMany;
use Cycle\ORM\Relation\ShadowHasMany;
use Cycle\ORM\RelationMap;

/**
 * Entity factory using PHP 8.4 lazy ghost objects.
 *
 * Replaces Cycle ORM's ProxyEntityFactory which is incompatible with PHP 8.4:
 * - private(set) properties (isPublic() returns true, hydrator skips Closure::bind)
 * - final classes (proxy cannot extend)
 * - (array) cast (mangles private(set) property names, skips virtual properties)
 *
 * Uses ReflectionClass::newLazyGhost() for constructor-less instantiation,
 * ReflectionProperty::setRawValueWithoutLazyInitialization() for hydration,
 * and WeakMap for tracking pending relation references.
 */
class LazyGhostEntityFactory
{
    /**
     * Pending relation references per entity.
     *
     * @var \WeakMap<object, array<string, array{ref: ReferenceInterface, relation: ActiveRelationInterface}>>
     */
    protected \WeakMap $pendingRefs;

    /** @var array<class-string, \ReflectionClass<object>> */
    protected array $reflectionCache = [];

    /**
     * Cached property lookups: false means "no usable property".
     *
     * @var array<class-string, array<string, \ReflectionProperty|false>>
     */
    protected array $propertyCache = [];

    /**
     * Cached non-static, non-virtual properties, independent of the ORM relation map.
     *
     * @var array<class-string, list<\ReflectionProperty>>
     */
    protected array $extractableProperties = [];

    /** @var \WeakMap<RelationMap, array<class-string, list<\ReflectionProperty>>>|null */
    private ?\WeakMap $extractableByMap = null;

    /** @var array<class-string, bool> */
    private array $dynamicPropertySupport = [];

    public function __construct()
    {
        $this->pendingRefs = new \WeakMap();
    }

    /**
     * Create an empty entity instance (without calling its constructor).
     *
     * The returned ghost resolves pending relation references on first property access.
     *
     * @param class-string $sourceClass
     */
    public function create(RelationMap $relMap, string $sourceClass): object
    {
        $reflection = $this->getReflection($sourceClass);

        return $reflection->newLazyGhost($this->createInitializer($sourceClass, $relMap));
    }

    private function isToManyRelation(ActiveRelationInterface $relation): bool
    {
        return $relation instanceof ManyToMany
            || $relation instanceof HasMany
            || $relation instanceof ShadowHasMany;
    }

    /**
     * Hydrate an entity with column values and relation data.
     *
     * Two-phase approach is critical for BelongsTo relations:
     * Cycle ORM passes both the inner key (e.g. `role_id`) and the relation
     * (e.g. `role` as ReferenceInterface) in $data. Setting scalar properties before
     * registering relation refs can trigger the ghost initializer via the fallback path
     * (dynamic property assignment), leaving relation properties uninitialized forever.
     *
     * @param array<string, mixed> $data
     */
    public function upgrade(RelationMap $relMap, object $entity, array $data): object
    {
        $reflection = $this->getReflection($entity::class);
        $relations = $relMap->getRelations();
        $isLazyUninitialized = $reflection->isUninitializedLazyObject($entity);

        $pending = $this->pendingRefs[$entity] ?? [];
        $scalarData = [];
        $eagerRelations = [];

        foreach ($data as $property => $value) {
            $relation = $relations[$property] ?? null;

            if ($relation !== null && $value instanceof ReferenceInterface) {
                $prop = $this->getProperty($reflection, $property);

                if ($prop === null && $this->allowsDynamicProperties($reflection)
                    && $this->findDeclaredProperty($reflection, $property) === null
                ) {
                    // An absent dynamic property cannot be marked lazy.
                    // Defer resolution until all scalar fields and pending
                    // references have been published.
                    unset($pending[$property]);
                    $eagerRelations[$property] = ['ref' => $value, 'relation' => $relation, 'prop' => null];
                    continue;
                }

                // A previously hydrated property is no longer lazy, even
                // when other properties keep the entity itself uninitialized.
                // Storing a pending reference for it would expose stale data.
                if ($isLazyUninitialized && ($prop === null || $prop->isLazy($entity))) {
                    $pending[$property] = ['ref' => $value, 'relation' => $relation];
                } else {
                    unset($pending[$property]);
                    if ($prop !== null && !($prop->isReadOnly() && $prop->isInitialized($entity))) {
                        $eagerRelations[$property] = ['ref' => $value, 'relation' => $relation, 'prop' => $prop];
                    }
                }
            } else {
                unset($pending[$property]);
                $scalarData[$property] = $value;
            }
        }

        if ($pending !== []) {
            $this->pendingRefs[$entity] = $pending;
        } else {
            unset($this->pendingRefs[$entity]);
        }

        // Hydrate declared storage before invoking any user code or triggering
        // the ghost initializer through a dynamic property assignment.
        $dynamicData = [];
        foreach ($scalarData as $property => $value) {
            $prop = $this->getProperty($reflection, $property);

            if ($prop !== null) {
                if ($prop->isReadOnly() && !$prop->isLazy($entity) && $prop->isInitialized($entity)) {
                    continue;
                }

                $prop->setRawValueWithoutLazyInitialization($entity, $value);
            } else {
                $declared = $this->findDeclaredProperty($reflection, $property);
                if ($declared !== null) {
                    // Static and computed properties are not ORM storage fields.
                    continue;
                }

                // Schema-only fields need not be exposed on the entity. Honor
                // explicit dynamic-property support, but never suppress failures.
                if ($reflection->hasMethod('__set') || $this->allowsDynamicProperties($reflection)
                    || property_exists($entity, $property)
                ) {
                    $dynamicData[$property] = $value;
                }
            }
        }

        // Dynamic assignment (including __set) can initialize the ghost.
        // Keep its input order, but never expose partially hydrated fields.
        foreach ($dynamicData as $property => $value) {
            $entity->{$property} = $value;
        }

        // Resolution can execute application code or recursively load a
        // related entity. Do not expose an incomplete scalar or pending-ref
        // state to that code, or republish a stale pending snapshot afterward.
        foreach ($eagerRelations as $property => $info) {
            $prop = $info['prop'];
            if ($prop !== null && $prop->isReadOnly() && !$prop->isLazy($entity) && $prop->isInitialized($entity)) {
                continue;
            }

            $relation = $info['relation'];
            $resolved = $relation->collect($relation->resolve($info['ref'], true));
            if ($prop === null) {
                $entity->{$property} = $resolved;
            } elseif (!($prop->isReadOnly() && !$prop->isLazy($entity) && $prop->isInitialized($entity))) {
                $prop->setRawValueWithoutLazyInitialization($entity, $resolved);
            }
        }

        if ($isLazyUninitialized && !isset($this->pendingRefs[$entity]) && $reflection->isUninitializedLazyObject($entity)) {
            $reflection->initializeLazyObject($entity);
        }

        return $entity;
    }

    /**
     * Extract all non-relation property values.
     *
     * @return array<string, mixed>
     */
    public function extractData(RelationMap $relMap, object $entity): array
    {
        $result = [];
        $class = $entity::class;

        foreach ($this->getExtractableProperties($class, $relMap) as $prop) {
            // isInitialized() itself can initialize a lazy object. A lazy
            // scalar that has never been written still has its declared default.
            if ($prop->isLazy($entity)) {
                if ($prop->hasDefaultValue()) {
                    $result[$prop->getName()] = $prop->getDefaultValue();
                }
                continue;
            }
            if ($prop->isInitialized($entity)) {
                $result[$prop->getName()] = $prop->getRawValue($entity);
            }
        }

        // Avoid a method call on the ordinary, already-known class path.
        if ($this->dynamicPropertySupport[$class] ?? $this->allowsDynamicProperties($this->getReflection($class))) {
            $relations = $relMap->getRelations();
            foreach ($this->dynamicValues($entity) as $name => $value) {
                if (!isset($relations[$name]) && !array_key_exists($name, $result)) {
                    $result[$name] = $value;
                }
            }
        }

        return $result;
    }

    private static function relationName(int|string $key): string
    {
        if (!is_string($key) || $key === '') {
            throw new \InvalidArgumentException('Expected a non-empty relation name.');
        }
        return $key;
    }

    /**
     * Extract relation values.
     *
     * For pending (unresolved) references, returns the ReferenceInterface
     * without triggering resolution (preserves laziness for ORM internals).
     *
     * @return array<string, mixed>
     */
    public function extractRelations(RelationMap $relMap, object $entity): array
    {
        $result = [];
        $pending = $this->pendingRefs[$entity] ?? [];
        $reflection = $this->getReflection($entity::class);
        $dynamic = null;

        foreach (array_keys($relMap->getRelations()) as $key) {
            $name = self::relationName($key);
            if (isset($pending[$name])) {
                $result[$name] = $pending[$name]['ref'];
                continue;
            }

            $prop = $this->getProperty($reflection, $name);

            if ($prop === null) {
                if ($this->supportsDynamicProperties($entity)) {
                    $dynamic ??= $this->dynamicValues($entity);
                    if (array_key_exists($name, $dynamic)) {
                        $result[$name] = $dynamic[$name];
                    }
                }
                continue;
            }
            if ($prop->isLazy($entity)) {
                if ($prop->hasDefaultValue()) {
                    $result[$name] = $prop->getDefaultValue();
                }
            } elseif ($prop->isInitialized($entity)) {
                $result[$name] = $prop->getRawValue($entity);
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function extractAll(RelationMap $relMap, object $entity): array
    {
        return $this->extractData($relMap, $entity) + $this->extractRelations($relMap, $entity);
    }

    /**
     * Fired on first access to any uninitialized property: resolves all pending
     * relation references, fills any remaining ToMany relation property with an
     * empty collection (Cycle does not pass values for unloaded ToMany relations,
     * leaving the typed property otherwise uninitialized), and clears the WeakMap
     * entry.
     *
     * @param class-string $class
     */
    protected function createInitializer(string $class, RelationMap $relMap): callable
    {
        return function (object $entity) use ($class, $relMap): void {
            $refs = $this->pendingRefs[$entity] ?? [];
            $reflection = $this->getReflection($class);

            foreach ($refs as $name => $info) {
                $resolved = $info['relation']->collect(
                    $info['relation']->resolve($info['ref'], true),
                );

                $prop = $this->getProperty($reflection, $name);
                $prop?->setRawValueWithoutLazyInitialization($entity, $resolved);
            }

            foreach ($relMap->getRelations() as $name => $relation) {
                if (isset($refs[$name]) || !$this->isToManyRelation($relation)) {
                    continue;
                }

                $prop = $this->getProperty($reflection, $name);

                if ($prop === null || $prop->isInitialized($entity)) {
                    continue;
                }

                $prop->setRawValueWithoutLazyInitialization($entity, $relation->collect([]));
            }

            unset($this->pendingRefs[$entity]);
        };
    }

    /**
     * @param class-string $class
     * @return \ReflectionClass<object>
     */
    protected function getReflection(string $class): \ReflectionClass
    {
        return $this->reflectionCache[$class] ??= new \ReflectionClass($class);
    }

    /**
     * Returns null for non-existent, static, or virtual (hook-only) properties.
     * @param \ReflectionClass<object> $reflection
     */
    protected function getProperty(\ReflectionClass $reflection, string $name): ?\ReflectionProperty
    {
        $className = $reflection->getName();

        if (!\array_key_exists($name, $this->propertyCache[$className] ?? [])) {
            $this->propertyCache[$className][$name] = $this->resolveProperty($reflection, $name);
        }

        $cached = $this->propertyCache[$className][$name];

        return $cached === false ? null : $cached;
    }

    /**
     * Class metadata is shared; relation exclusions use the current map.
     *
     * @param class-string $class
     * @return list<\ReflectionProperty>
     */
    protected function getExtractableProperties(string $class, RelationMap $relMap): array
    {
        // RelationMap is immutable after construction. Only the default
        // implementation can assume its protected class metadata is stable.
        $cacheable = static::class === self::class;
        if ($cacheable && isset($this->extractableByMap[$relMap][$class])) {
            return $this->extractableByMap[$relMap][$class];
        }

        if (!isset($this->extractableProperties[$class])) {
            $reflection = $this->getReflection($class);
            $properties = [];

            // Resolve each name exactly as upgrade() does, preferring the most-derived declaration.
            $names = [];
            for ($current = $reflection; $current !== false; $current = $current->getParentClass()) {
                foreach ($current->getProperties() as $prop) {
                    $names[$prop->getName()] = true;
                }
            }
            foreach (array_keys($names) as $name) {
                $prop = $this->getProperty($reflection, $name);
                if ($prop !== null) {
                    $properties[] = $prop;
                }
            }

            $this->extractableProperties[$class] = $properties;
        }

        $relations = $relMap->getRelations();

        if ($cacheable && $relations === []) {
            return $this->extractableProperties[$class];
        }

        $properties = array_values(array_filter(
            $this->extractableProperties[$class],
            static fn (\ReflectionProperty $property): bool => !isset($relations[$property->getName()]),
        ));

        if ($cacheable) {
            $cache = $this->extractableByMap ??= new \WeakMap();
            $byClass = $cache[$relMap] ?? [];
            $byClass[$class] = $properties;
            $cache[$relMap] = $byClass;
        }

        return $properties;
    }

    /** @param \ReflectionClass<object> $reflection */
    protected function resolveProperty(\ReflectionClass $reflection, string $name): \ReflectionProperty|false
    {
        $prop = $this->findDeclaredProperty($reflection, $name);
        if ($prop === null || $prop->isStatic() || $prop->isVirtual()) {
            return false;
        }

        return $prop;
    }

    /** @param \ReflectionClass<object> $reflection */
    private function findDeclaredProperty(\ReflectionClass $reflection, string $name): ?\ReflectionProperty
    {
        for ($current = $reflection; $current !== false; $current = $current->getParentClass()) {
            if ($current->hasProperty($name)) {
                return $current->getProperty($name);
            }
        }

        return null;
    }

    private function supportsDynamicProperties(object $entity): bool
    {
        return $this->dynamicPropertySupport[$entity::class]
            ?? $this->allowsDynamicProperties($this->getReflection($entity::class));
    }

    /** @return array<string, mixed> */
    private function dynamicValues(object $entity): array
    {
        $reflection = $this->getReflection($entity::class);
        $result = [];

        // Raw storage inspection does not invoke getters or initialize ghosts.
        foreach (get_mangled_object_vars($entity) as $name => $value) {
            if (is_string($name) && !str_starts_with($name, "\0")
                && $this->findDeclaredProperty($reflection, $name) === null
            ) {
                $result[$name] = $value;
            }
        }

        return $result;
    }

    /** @param \ReflectionClass<object> $reflection */
    private function allowsDynamicProperties(\ReflectionClass $reflection): bool
    {
        $class = $reflection->getName();
        if (isset($this->dynamicPropertySupport[$class])) {
            return $this->dynamicPropertySupport[$class];
        }

        if ($class === \stdClass::class || $reflection->isSubclassOf(\stdClass::class)) {
            return $this->dynamicPropertySupport[$class] = true;
        }

        for ($current = $reflection; $current !== false; $current = $current->getParentClass()) {
            if ($current->getAttributes(\AllowDynamicProperties::class) !== []) {
                return $this->dynamicPropertySupport[$class] = true;
            }
        }

        return $this->dynamicPropertySupport[$class] = false;
    }
}
