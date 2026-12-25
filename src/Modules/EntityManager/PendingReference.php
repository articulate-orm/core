<?php

namespace Articulate\Modules\EntityManager;

/**
 * Foreign key value of a relation whose target has no ID yet. Change sets are computed before
 * inserts run, so the ID is read when the UPDATE is executed.
 */
final readonly class PendingReference {
    public function __construct(public object $entity)
    {
    }
}
