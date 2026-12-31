# Schema implementation notes

Database / Schema Design v1.1 remains authoritative. Phase 1 consists of six dependency-ordered application migrations and six equivalent MySQL 8.4 SQL files. Shield owns identity tables; its migrations must run before DawaTrack. The pinned Shield 1.4.1 `users.id` contract is `INT UNSIGNED NOT NULL PRIMARY KEY` on InnoDB, so only DawaTrack columns referencing Shield users use `INT UNSIGNED`. DawaTrack-owned IDs remain `BIGINT UNSIGNED`.

All business tables use InnoDB and `utf8mb4_unicode_ci`. UUIDs, normalized hostnames, correlation identifiers, and branding hexadecimal colours use intentional ASCII binary comparison. Timestamps are UTC `DATETIME(6)`.

The one-Shop Phase 1 invariant remains serialized in onboarding rather than enforced by `UNIQUE(tenant_id)`. `audit_events.actor_device_id` is present and nullable; its FK is intentionally deferred to Phase 7.

Phase 2 WP1 required no DDL. WP2 adds only the approved `sync_changes` notification/index table after its Generation, Tenant and Shop parents. It stores resource identity and ordering, never business payload. Application code continues to insert `NULL` for `audit_events.actor_device_id`; Device attribution remains deferred to Phase 7.

Each migration executes complete SQL strings directly. No generic semicolon parser is used. Normal migrations deliberately omit `IF NOT EXISTS`: physical schema drift must fail loudly instead of being hidden.

MySQL DDL is implicitly committed. A failed, unrecorded migration can therefore leave its earlier statements behind. Recovery for a disposable database is to verify the target, drop/recreate it, and rerun from an empty baseline—not to forge migration-history rows.

## Phase 2 WP3 no-DDL decision

The implemented Owner, Platform, and support Audit queries use the v1.1 `audit_events` scope/time, resource, actor, correlation, and category indexes. WP3 adds no migration, table, column, copy, support-session record, or saved-filter structure. Runtime MySQL query-plan review remains blocked with the carried database verification debt; an index was not added without that evidence.

## Phase 3 WP1

WP1 adds only `products` and `stock_positions`. Product creation atomically materializes the current Shop's zero `UNESTABLISHED` position. Stock quantity/cost/pointer have no generic mutation boundary; threshold is independently mutable and versioned. `stock_positions.last_movement_id` is nullable without an FK until the WP2 parent exists. Stock-position change notifications use the Product public UUID as the logical Shop-scoped position identity because frozen v1.1 gives `stock_positions` no separate public UUID.

## Phase 3 WP2

WP2 adds `stock_intakes`, `stock_intake_items`, `stock_movements`, then the scoped position-pointer FK. Duplicate Product lines are legal. Draft rows are mutable/discardable; posted evidence has no update/delete boundary. `sale_item_id` and `reconciliation_variance_id` exist and are indexed but their scoped FKs are deliberately owned by Phase 4 and Phase 7. Only `INTAKE_ITEM` sources and `OPENING`/`STOCK_INTAKE` commands are exposed now.

## Phase 3 WP3 no-DDL decision

WP3 adds no feature table or migration. Existing `MANUAL`/`REVERSAL` source shapes, reason columns, unique direct-reversal guard, Intake reversal/replacement links and immutable movement snapshots represent all WP3 evidence. No adjustment/shadow table is justified.

## Phase 3 WP4 closure

WP4 adds no DDL or index. Product, Intake and movement queries are capped and deterministically ordered; existing v1.1 scope/status/time/product indexes remain the reviewed access paths. Runtime `EXPLAIN` evidence belongs to owner acceptance before any index is justified. The operator diagnostic is read-only and does not establish a repair source of truth. Phase 4 owns the actual scoped `sale_item_id` FK after `sale_items` exists; Phase 7 owns the reconciliation parent/FK.

## Phase 5 WP4 derived statement

Implemented as read-only query over accepted existing schema. Group Sales-owned adjustment effects by commercial source; normal/inverse payment headers affect debt once, allocations explain them. Source ordering uses disjoint DECIMAL surrogate keys internally. No schema change, statement persistence, mutable balance/status or Phase10 cursor table. See Phase5 WP4 contracts and release/closure handover.


## Phase 7 WP1

registered_devices is schema v1.1 §16.1; deferred audit_events.actor_device_id parent FK now exists after Device migration. Service validates active same-Shop Device authority as well as FK existence. No offline trust/provision/sync state is fabricated; last_validated_at is set only after explicit current-cookie validation. Historical session/financial-count and all prior migration definitions remain unchanged.


## Phase 7 WP2

Standard Cash uses existing session/financial-count definitions and actual-baseline rollover. New Stock counts/variances/notes/Staff contexts/Device acknowledgements follow v1.1; supporting scope keys let variance FKs prove source count belongs to the same control. ACK/EXCLUDED is insert-once, no pending row/table. Relevant-set membership is typed per-Device start Audit plus count/digest, never rewritten from live Device list. Actual/variance draft fields satisfy existing CHECKs but remain hidden in blind DTOs. Stock adjustment FK/lifecycle remains WP3.


## Phase 7 WP3

Stock counts retain expected quantity/cost in approved rows; causal per-Product start Audit freezes name/unit/cost-state/version and membership digest. The deferred scoped Stock Movement variance FK is now activated with a MySQL8.4 candidate key. No adjustment-status table or mutable balance is introduced. See [integration contract](../Phase-7/Phase_7_WP3_Integration_Contracts.md).

## Phase 10 WP3

One offline_user_provisions row per registered Device and membership. Composite foreign keys bind the Device to Tenant/Shop and membership to Tenant/user through the new uq_offline_member_identity parent index. The mutable row carries latest validation and permissions hash. Older encrypted assertions remain local. Expiry is evaluated from the deadline independently of ACTIVE status. No PIN, password or profile key column. See [setup and rollback](../Phase-10/WP3_Verification.md).

## Phase 10 WP4

Browser only. Dexie DawaTrackTrust v2 adds six stores to the WP3 profile and grant database. Preserve both schema declarations. Install the generated assets and worker together. No MySQL migration or seed. See the [index map, upgrade and recovery notes](../Phase-10/WP4_Verification.md).

## Phase 10 WP5

device_sync_cursors has one row per registered Device and generation, with a scoped Device FK and a check that acknowledgement never exceeds delivery. WP5 leaves last_pushed_client_sequence alone. A Device row cannot establish a membership's local coverage. Dexie v3 adds downloads and pages, retaining v1 and v2 stores. See [WP5](../Phase-10/WP5_Verification.md).

## Phase 10 WP6

sync_receipts binds the Device and membership through the scoped provision FK and verifies the actor with the membership identity FK. The Device sequence is unique across generations. Only ACCEPTED, REJECTED and NEEDS_ATTENTION can commit. The optional idempotency key stays null for C06. The protected grant remains in the browser. minimum_valid_version starts at the current version during upgrade and advances on re-enrolment after revocation. Ordinary renewal preserves it. Never reset cursor progress or repopulate missing receipts by guessing. Dexie v4 adds leaders keyed by Device and deliveries by operation. [WP6](../Phase-10/WP6_Verification.md).

## Phase 10 WP10

device_sync_cursors gains count_version for conditional pause and release, count_paused_at for freshness, count_position for acknowledged coverage and count_sequence for the submitted prefix. Unknown remains null. No new server accounting tables. Dexie v5 adds countHolds by device and encrypted countSheets by profile and revision. [Contract](../Phase-10/WP10_Contract.md)
