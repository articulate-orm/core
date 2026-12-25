<?php

namespace Articulate\Modules\EntityManager;

use Articulate\Schema\EntityRegistrarInterface;

final class ActiveUnitOfWorkRegistrar implements EntityRegistrarInterface {
    public function __construct(
        private readonly UnitOfWorkRegistry $unitOfWorkRegistry,
    ) {
    }

    public function registerManaged(object $entity, array $rawData): void
    {
        $this->unitOfWorkRegistry->registerHydrated($entity, $rawData);
    }
}
