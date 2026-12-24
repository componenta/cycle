<?php

declare(strict_types=1);

namespace Componenta\Cycle\Mapper;

use Cycle\ORM\Mapper\DatabaseMapper;
use Cycle\ORM\Mapper\Traits\SingleTableTrait;
use Cycle\ORM\ORMInterface;
use Cycle\ORM\SchemaInterface;

/**
 * Mapper using PHP 8.4 lazy ghost objects instead of Cycle ORM proxy classes.
 *
 * Structurally identical to Cycle\ORM\Mapper\Mapper but delegates entity
 * creation and hydration to LazyGhostEntityFactory instead of ProxyEntityFactory.
 *
 * Supports single-table inheritance via SingleTableTrait.
 */
class LazyGhostMapper extends DatabaseMapper
{
    use SingleTableTrait;

    /** @var class-string */
    protected string $entity;

    /** @var array<array-key, class-string> */
    protected array $children = [];

    protected LazyGhostEntityFactory $entityFactory;

    public function __construct(
        ORMInterface $orm,
        string $role,
        LazyGhostEntityFactory $entityFactory = new LazyGhostEntityFactory()
    ) {
        parent::__construct($orm, $role);

        $this->schema = $orm->getSchema();
        $entity = $this->schema->define($role, SchemaInterface::ENTITY);
        $children = $this->schema->define($role, SchemaInterface::CHILDREN) ?? [];
        $discriminator = $this->schema->define($role, SchemaInterface::DISCRIMINATOR) ?? $this->discriminator;
        if (!is_string($entity) || !class_exists($entity) || !is_array($children) || !is_string($discriminator)) {
            throw new \InvalidArgumentException("Invalid entity schema for role '$role'.");
        }
        $this->entity = $entity;
        foreach ($children as $alias => $class) {
            if (!is_string($class) || !class_exists($class)) {
                throw new \InvalidArgumentException("Invalid child entity for role '$role'.");
            }
            $this->children[$alias] = $class;
        }
        $this->discriminator = $discriminator;

        $this->entityFactory = $entityFactory;
    }

    /** @param array<string, mixed> $data */
    public function init(array $data, ?string $role = null): object
    {
        $class = $this->resolveClass($data, $role);

        if (!class_exists($class)) {
            throw new \InvalidArgumentException("Unknown entity class '$class'.");
        }

        return $this->entityFactory->create($this->relationMap, $class);
    }

    /** @param array<string, mixed> $data */
    public function hydrate(object $entity, array $data): object
    {
        $this->entityFactory->upgrade($this->relationMap, $entity, $data);

        return $entity;
    }

    /** @return array<string, mixed> */
    public function extract(object $entity): array
    {
        return $this->entityFactory->extractAll($this->relationMap, $entity);
    }

    /** @return array<string, mixed> */
    public function fetchFields(object $entity): array
    {
        $values = \array_intersect_key(
            $this->entityFactory->extractData($this->relationMap, $entity),
            $this->columns + $this->parentColumns,
        );

        $discriminator = $this->getDiscriminatorValues($entity);
        if (isset($discriminator[$this->discriminator])) {
            $values += [$this->discriminator => $discriminator[$this->discriminator]];
        }

        return $values;
    }

    /** @return array<string, mixed> */
    public function fetchRelations(object $entity): array
    {
        return $this->entityFactory->extractRelations($this->relationMap, $entity);
    }
}
