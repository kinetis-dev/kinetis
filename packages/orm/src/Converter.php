<?php

declare(strict_types=1);

namespace Kinetis\Orm;

/**
 * Maps one value-object class to the scalar its column stores, for a
 * property carrying #[Column(converter: ...)].
 *
 * An implementation is final, has no required constructor parameter and
 * holds no state: the ORM builds one per entity property and keeps it for
 * the worker's lifetime. null never reaches it; a nullable property type
 * admits null on its own.
 *
 * @template T of object
 */
interface Converter
{
    /**
     * The column value for $value, an instance of T. A throw here is an
     * application defect and propagates unchanged.
     *
     * @param T $value
     */
    public function toDatabase(object $value): int|float|string|bool;

    /**
     * The T a column value stands for. $value is what the driver returned,
     * so an integer column may arrive as its decimal string; parsing it is
     * this method's job. A throw is reported as a MappingException naming
     * the entity, property, table and column, with the throw as previous.
     *
     * @return T
     */
    public function fromDatabase(int|float|string|bool $value): object;
}
