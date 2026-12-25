# Changelog

All notable changes to `articulate-orm/core` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

- **Fixed:** `flush()` wrote changes made to `readOnly` entities, including changed owning-side
  many-to-many collections. It now throws `ReadOnlyEntityException` before any `preUpdate` callback
  or write, and keeps throwing until the change is reverted or the entity is detached or cleared.
  `persist()` and `remove()` now reject lazy proxies of read-only entities too.
- **Fixed:** after an insert, `find()` and `QueryBuilder` returned a second instance of the same row,
  so changes to one of the two could be lost. They now return the inserted instance. It is not
  re-read from the database: values the database filled in (column defaults, triggers) and relations
  you did not assign are not loaded; call `refresh()` for column values. Inside a caller-owned
  transaction the entity stays in the identity map even if you roll back after `flush()`.
- **Fixed:** the Quick Start in `README.md` and `AI.md` now sets a `RepositoryFactory`, and the
  "No RepositoryFactory configured" message shows the call.
- **Fixed:** entities with `DateTime` or bool columns looked changed as soon as they were loaded,
  causing needless `UPDATE`s, `preUpdate` calls and `#[Version]` bumps. An entity is now dirty only
  when what it would write differs from what was loaded, including a mutable value changed in place.
  A change made by `postLoad` still counts as a change.
- **Fixed:** changing only a to-one relation of a loaded entity was not written. It now is, including
  setting it to `null`.
- **Fixed:** a table named after a reserved word (`user`, `order`) caused a syntax error. The name is
  now quoted in generated SQL. Column references you write yourself (`user.id`) are not rewritten.
- **Changed:** `getReference()` returns a PHP lazy object, an instance of the entity class itself,
  instead of a generated proxy. It is no longer a `ProxyInterface`; check for an unloaded one with
  `ReflectionClass::isUninitializedLazyObject()`. A missing row throws `EntityNotFoundException` on
  the first access to anything but the primary key. Composite primary keys are rejected.
- **Fixed:** the old reference could not be read, written or used as a foreign key, and made every
  later `flush()` throw.
- **Fixed:** a `lazy: true` `ManyToOne` or owning `OneToOne` was `null` on entities loaded with
  `find()` and `findAll()`.
- **Fixed:** relations of `QueryBuilder` results (including repository finders and one-to-many
  children) were `null`, eager and lazy alike: the default column list had no foreign key columns.
  Eager relations now load, which costs queries that did not run before, and default-select rows
  (also with the array hydrator) include those columns. A child's back-reference is the parent
  instance. A second-level cache pool filled by an earlier version holds rows without these columns
  until their TTL expires; clear it on upgrade.
- **Fixed:** after a failed `flush()`, retrying saved the rows but silently lost many-to-many mapping
  rows, because the collections were already marked clean. A failed `flush()` now leaves collections
  with their pending changes and takes back the IDs it generated (a `readonly` ID cannot be reset).
  A rollback of your own transaction after `flush()` returned is still not visible to the ORM.
- **Fixed:** on PostgreSQL, a migration's `down()` restored a `nextval(...)` default as a quoted string. It
  now restores the expression, and re-creates the sequence first when a dropped column is being
  restored. The re-created sequence starts at 1 and is not owned by the column.
- **Fixed:** `articulate:diff` reversed the statements within one table's `down()` as well as the table
  order, so a multi-statement PostgreSQL rollback ran backwards.
- **Fixed:** on PostgreSQL, a column default of `''`, one containing a single quote, or a multi-line one
  was read back with its cast or doubled quotes, so `articulate:diff` and `articulate:validate` reported
  drift forever and the generated `down()` restored the wrong default.
- **Fixed:** `down()` recreated a dropped table without any columns. It now restores columns, primary key,
  indexes, single-column foreign keys with their `ON DELETE` rule, and MySQL `AUTO_INCREMENT`. Restored
  and reverted columns also keep their length and precision, and `CURRENT_TIMESTAMP` / `now()` defaults are
  no longer quoted. `DatabaseSchemaReaderInterface` gains
  `getPrimaryKeyColumns()`; custom implementations must add it.
- **Fixed:** on PostgreSQL, `articulate:diff` dropped the sequence default of a `SERIAL` key mapped without
  a default, breaking inserts.

## [2.1.0]

- New `QueryBuilder::cacheable(?int $ttl = null, array $dependsOn = [], ?string $name = null)`: opt a query into the collection (query-region)
  second-level cache. The matched id-list is cached; entities resolve from the identity map or the
  per-entity second-level cache, and any unresolvable id discards the whole cached list and re-queries.
  Silent no-op without a configured `secondLevelCache` pool, for `lock()` queries, aggregates,
  custom hydrators and composite primary keys.
- Second-level cache keys (collection and per-entity) are now namespaced per connection
  (`Connection::getCacheNamespace()`), so connections to different databases can share one pool
  safely. Existing per-entity entries are not reused after upgrading.
- Table-generation invalidation: every table has one generation counter (`l2qgen_` + sha256 of
  connection namespace and table, randomly seeded). A flush bumps it once per written table, for
  inserts, entity updates, merged updates, hard deletes and soft deletes. A cached id-list is keyed
  by its root table's generation, so any such write makes it stop matching, including an update that
  moves a row into or out of the cached predicate and a merged update across sibling slices.
  Raw SQL does not invalidate by itself. Design:
  [ADR-0003](https://articulate-orm.github.io/reference/adr-0003-collection-cache-table-generation-invalidation/).
- Joined tables are dependency tables of a `cacheable()` query: the key folds in the generation of
  every table reached via `join`/`leftJoin`/`rightJoin`/`crossJoin` (alias stripped, self-join counted
  once), read in one batched pool call, so a write to a joined table invalidates the list. Trade-off:
  more writes now evict a joined list, lowering its hit rate.
- Subquery tables are dependency tables of a `cacheable()` query: a `QueryBuilder` subquery passed to
  `whereExists`/`orWhereExists`/`whereIn`/`whereNotIn` contributes its own table, its joins, its own
  `dependsOn` tables and its nested subqueries (recursively), so a write to any of them invalidates the list. Raw-SQL subqueries
  are not detected.
- `cacheable(?int $ttl = null, array $dependsOn = [])`: declare extra dependency tables by name for
  reads the builder can't detect (`whereRaw`, raw join conditions). Merged and deduplicated with
  detected tables (declaring one already detected keeps the same key) and kept across `resetJoins()`.
  Undeclared raw-SQL dependencies are not detected.
- Mapping (pivot) tables written by the unit of work bump their table generation once per flush:
  pivot rows deleted along with a removed entity and many-to-many / morph-to-many collection sync
  (inserts, pivot-data updates, deletes). A cached list joining a mapping table is invalidated.
- **Fixed:** an entity query with joins now qualifies its default column list with the FROM table or
  alias, so columns shared with a joined table (or a self-join) are no longer ambiguous.
- `QueryBuilder` `insert()`/`update()`/`delete()` bump the target table's generation.
- `cacheable(name:)` gives a cached list its own generation; `EntityManager::invalidateCacheNames()`
  drops every list cached under a name, and `invalidateTables()` covers writes the ORM never sees
  (raw SQL, another process).
- Schema prefixes are ignored when keying table generations, so `shop.products` is invalidated by a
  write to `products`.
- **Fixed:** `DateTime` and array values are converted on insert and update, and `DateTimeImmutable`
  properties are hydrated as `DateTimeImmutable`.
- **Fixed:** a plain array assigned to an owning-side many-to-many relation of a new entity wrote no
  pivot rows.
- All collection-cache keys (`l2q_`, `l2qgen_`) contain only PSR-6-safe characters (no `:`), so
  strict pools such as Symfony Cache accept them.
- `symfony/cache` added as a dev dependency (PSR-6 key validation in tests).
- **Changed:** the per-entity second-level cache is enabled only by `secondLevelCache:`. It no longer
  falls back to the `resultCache:` pool, so configuring `resultCache:` alone leaves `find()` uncached.
  Pass the same pool as `secondLevelCache:` to keep the previous behaviour.
- **Fixed:** `find()` with an id whose PHP type differs from the primary-key property (e.g. a string
  route parameter for an `int` id) cached the row under a key `flush()` never evicted, serving stale
  data until TTL. Ids are now canonicalized to the primary-key property's type before keying.
- `SecondLevelCache::setMany()` fetches all items with one `getItems()` call instead of one
  `getItem()` per row, cutting a `cacheable()` miss from N+1 to a constant number of round trips.

## [2.0.0]

- Optimistic locking moves from a **row-wide** version model to a **per-slice** one (BREAKING). See `docs/adr/0001-per-slice-version-guards.md`.
- `#[Version]` now guards only its **guard set** — the `#[Property]` columns declared
  on the slice that owns it, minus the primary key and the version column itself. A
  slice touching none of a guard set's columns emits no version SQL and cannot conflict
  with it. A cosmetic write no longer raises spurious `OptimisticLockException`s in the
  slice that actually cares about lost updates. A table may carry several independent
  `#[Version]` columns, one per concern.
- `#[Version]` now implies `#[Property]` and accepts an optional column name,
  `#[Version(name: 'lock_version')]`, with the same semantics as `#[Property(name:)]`.
  A bare `#[Version]` property persists on its own.
- `#[VersionAware(['column', ...])]` is now an **inert acknowledgement marker**: no SET,
  no WHERE, no bump at runtime. It only names the version columns a slice knowingly writes
  through without taking on their lost-update detection, so `articulate:validate` treats
  the crossing as consciously declared rather than a gap.
- `articulate:validate` version checks rewritten to the per-slice model: it errors on
  **rival counters** (two distinct `#[Version]` columns with overlapping guard sets, never
  downgraded) and on a slice persisting a column inside another slice's guard set without
  its own `#[Version]` or a `#[VersionAware]` acknowledgement. A new `--lenient` flag
  downgrades the missing-acknowledgement error to a warning.
- `articulate:validate` errors on a slice mapping another slice's `#[Version]` column as
  a plain `#[Property]`, which could otherwise overwrite the counter unchecked. Never
  downgraded; `#[VersionAware]` does not clear it.

## [1.2.1]

- Patch release on the 1.2.x line.
- Package moved to the `articulate-orm` org and renamed `denisyu-1/articulate` → `articulate-orm/core`.

## [1.2.0]

- Optimistic locking (row-wide `#[Version]` / `#[VersionAware]` model, superseded by the
  per-slice rework above).
