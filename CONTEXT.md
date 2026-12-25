# Context — Articulate Core

Glossary of domain terms used across this repo. Devoid of implementation detail by design —
see ADRs under https://articulate-orm.github.io/reference/ (source: `articulate-orm/articulate-orm.github.io`) for the "why" behind specific decisions.

## Slices

- **Slice (context-bounded entity)**: An entity class that maps a table for one bounded context;
  one table may have many slices (e.g. `LoginUser`/`AdminUser` both on `users`). The project's
  primary differentiator from standard ORMs. Avoid: view entity, partial entity.
- **Sibling**: Another slice that maps the same table. Avoid: twin, alias class.
- **Read-only slice**: A slice that reads its table and never writes it: no insert, update,
  delete or mapping table change. A sibling may still write the same rows. Avoid: view entity,
  immutable entity (its objects can be changed in memory; flushing them is refused).

## Caching

- **Second-level cache (L2 cache, entity cache)**: Per-`(class, primaryKey)` cache of a single
  entity's raw row data, behind a PSR-6 pool. Owned by `SecondLevelCache` +
  `EntityCacheCoordinator` (`src/Modules/EntityManager/`). Read/written only by
  `EntityManager::find()`.
- **Collection cache (query-region cache)**: Cache of the ordered list of primary keys matched by
  a `QueryBuilder` query — not the row data itself. Opt-in via `QueryBuilder::cacheable()`. On a
  hit, each cached id is resolved through the existing second-level cache / managed-entity-store
  hydration path, never duplicating row data between the two caches. Owned by the new
  `src/Modules/Cache/` module (`CollectionCache`/`CollectionCacheInterface`/
  `NullCollectionCache`), consulted from `QueryBuilder` via a `QueryResultSecondLevelCache`
  collaborator.
- **Result cache**: The pre-existing, unrelated `QueryResultCache` (`enableResultCache()`).
  Caches raw SQL result rows keyed by SQL text + bound params, with no entity-identity awareness.
  Invalidated by a single global generation counter bumped on every flush — distinct mechanism
  from both caches above, not touched by the collection-cache feature.
- **Root table**: The table of the entity a cacheable query hydrates — the one whose ids the
  cached list holds.
- **Dependency table**: Any table other than the root table that a cacheable query reads —
  through a join or a subquery — or that the caller declares as one. Its rows shape *which*
  root ids match, but none of its ids appear in the cached list.
- **Table generation**: A counter, one per database table, bumped once per flush by any insert,
  update or delete to that table (mapping tables included, when the unit of work writes pivot rows). A cached list is keyed by the generation of its root table and
  of every dependency table, so any write to any table the query read makes the list stop
  matching — it ages out via TTL. Coarse by design: correctness over hit rate.
  Avoid: reverse index, insert generation, per-table generation counter (superseded mechanisms).
- **Slices in the caches**: Sibling slices sharing a table/PK resolve to the same cache identity
  in the entity cache, and share one table generation in the collection cache — no separate
  handling needed for this case in either cache.

## Flush

- **Entity update**: One slice's dirty properties for one entity, written by that slice's own
  UPDATE. The only kind of update that can carry an optimistic-lock version check.
- **Merged update**: A single UPDATE combining the dirty columns of several sibling slices on
  the same row. Never versioned — a slice with a `#[Version]` column is never merged.
- **Versioned row write**: An entity update (UPDATE or soft-delete) that bumps and checks its
  slice's own `#[Version]` column; zero matched rows is a lost update. Owned by
  `VersionedRowWrite`. Avoid: locked update, version bump.
- **Lost update**: A versioned row write that matches no row, because the tracked version is
  stale or the row is gone. Surfaces as `OptimisticLockException`. Avoid: lock conflict.

## Optimistic locking

- **Version column**: A counter column that a slice owns through its own `#[Version]` property,
  and that protects that slice's writes against lost updates. Avoid: lock column, revision.
- **Guard set**: The columns a version column protects: the persisted columns of the slice that
  owns it, minus the primary key and the version column itself. Avoid: covered columns,
  protected columns.
- **Acknowledgement**: A slice's declaration that it writes into a sibling's guard set without
  taking part in that guard's lost-update detection. Avoid: opt-out, waiver.
- **Rival counters**: Two different version columns on one table whose guard sets overlap.
  Avoid: competing versions, duplicate versions.
- **Unacknowledged guarded write**: A slice persisting a column in a sibling's guard set with
  neither its own `#[Version]` over that version column nor an acknowledgement of it.
- **Plain version column**: A sibling's version column mapped by a slice as an ordinary property,
  letting it overwrite the counter.
