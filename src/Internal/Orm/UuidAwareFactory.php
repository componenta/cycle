<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Orm;

use Cycle\Database\DatabaseInterface;
use Cycle\ORM\Collection\CollectionFactoryInterface;
use Cycle\ORM\FactoryInterface;
use Cycle\ORM\MapperInterface;
use Cycle\ORM\ORMInterface;
use Cycle\ORM\Parser\TypecastInterface;
use Cycle\ORM\Relation\RelationInterface;
use Cycle\ORM\RepositoryInterface;
use Cycle\ORM\SchemaInterface;
use Cycle\ORM\Select;
use Cycle\ORM\Select\LoaderInterface;
use Cycle\ORM\Select\Source;
use Cycle\ORM\Select\SourceInterface;
use Cycle\ORM\Service\SourceProviderInterface;

/** @internal ORM::with() can reuse the factory with a completely different schema. */
final class UuidAwareFactory implements FactoryInterface
{
    /** @var \WeakMap<SchemaInterface, \WeakMap<DatabaseInterface, UuidDatabase>|false> */
    private \WeakMap $databases;

    public function __construct(private readonly FactoryInterface $factory)
    {
        $this->databases = new \WeakMap();
    }

    public function source(SchemaInterface $schema, string $role): SourceInterface
    {
        $source = $this->factory->source($schema, $role);
        if (!$source instanceof Source) {
            return $source;
        }
        $instances = $this->databases[$schema] ??= $this->connections($schema);
        if ($instances === false) {
            return $source;
        }

        // Cycle checks database identity for joins. Aliases share one wrapper,
        // while distinct connections (including different prefixes) stay separate.
        $db = $source->getDatabase();
        $mapped = $instances[$db] ??= new UuidDatabase($db, new UuidColumns());
        $table = $source->getTable();
        $mapped->columns->register($this->factory, $schema, $mapped, $table, $role);
        return (new Source($mapped, $table))->withScope($source->getScope());
    }

    /** @return \WeakMap<DatabaseInterface, UuidDatabase>|false */
    private function connections(SchemaInterface $schema): \WeakMap|false
    {
        foreach ($schema->getRoles() as $role) {
            if (!is_string($role)) {
                throw new \InvalidArgumentException('Expected an ORM role name.');
            }
            $rules = $schema->define($role, SchemaInterface::TYPECAST);
            if (is_array($rules) && in_array('uuid', $rules, true)) {
                /** @var \WeakMap<DatabaseInterface, UuidDatabase> $connections */
                $connections = new \WeakMap();
                return $connections;
            }
        }
        return false;
    }

    public function database(?string $database = null): DatabaseInterface
    {
        return $this->factory->database($database);
    }

    /** @param array<array-key, mixed> $parameters */
    public function make(string $alias, array $parameters = []): mixed
    {
        return $this->factory->make($alias, $parameters);
    }

    public function mapper(ORMInterface $orm, string $role): MapperInterface
    {
        return $this->factory->mapper($orm, $role);
    }

    public function loader(
        SchemaInterface $schema,
        SourceProviderInterface $sourceProvider,
        string $role,
        string $relation,
    ): LoaderInterface {
        return $this->factory->loader($schema, $sourceProvider, $role, $relation);
    }

    /**
     * @template TEntity of object
     * @param non-empty-string|class-string<TEntity> $role
     * @param Select<object>|null $select
     * @return ($role is class-string<TEntity> ? RepositoryInterface<TEntity> : RepositoryInterface<object>)
     */
    public function repository(ORMInterface $orm, SchemaInterface $schema, string $role, ?Select $select): RepositoryInterface
    {
        /** @var ($role is class-string<TEntity> ? RepositoryInterface<TEntity> : RepositoryInterface<object>) $repository */
        $repository = $this->factory->repository($orm, $schema, $role, $select);
        return $repository;
    }

    public function typecast(SchemaInterface $schema, DatabaseInterface $database, string $role): ?TypecastInterface
    {
        if ($database instanceof UuidDatabase && ($prepared = $database->columns->takeTypecast($role)) !== null) {
            return $prepared;
        }
        return $this->factory->typecast($schema, $database, $role);
    }

    /** @return CollectionFactoryInterface<mixed> */
    public function collection(?string $name = null): CollectionFactoryInterface
    {
        return $this->factory->collection($name);
    }

    public function relation(ORMInterface $orm, SchemaInterface $schema, string $role, string $relation): RelationInterface
    {
        return $this->factory->relation($orm, $schema, $role, $relation);
    }

    /** @param array<int, mixed> $defaults */
    public function withDefaultSchemaClasses(array $defaults): self
    {
        return new self($this->factory->withDefaultSchemaClasses($defaults));
    }

    /** @param CollectionFactoryInterface<mixed> $factory */
    public function withCollectionFactory(
        string $alias,
        CollectionFactoryInterface $factory,
        ?string $interface = null,
    ): self {
        return new self($this->factory->withCollectionFactory($alias, $factory, $interface));
    }
}
