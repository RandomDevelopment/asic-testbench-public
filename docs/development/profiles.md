# Versioned profiles

Administrators install the committed non-secret defaults from the Profiles page. MegaMiner, Random Development, and Generic/custom each get an independent record and version. The initial defaults deliberately contain no pools, firmware artifacts, customer data, or instance secrets.

The page supports viewing a version, cloning its allowed fields into a new profile, saving changes as a new version, and selecting an exact version for a site. Database triggers reject UPDATE and DELETE on profile versions, including raw SQL. Every version records its creator, sequence, document, SHA-256 hash, and creation time. Site selections reference a version ID, never a mutable profile name. A new edit leaves earlier selections unchanged.

Supported fields are firmware catalog manifest identifiers, non-secret pool URLs and worker templates, secret references, worker naming, report template, test duration, print default, and final-state policy. Only the standard report template is currently supported. Firmware-specific settings remain empty until a compatibility contract exists. Catalog identifiers are references, not executable tools or private URLs. Templates allow miner/site/slot placeholders and simple worker-name characters. Pool URLs cannot embed credentials. Test duration must be at least 1800 seconds. A leave-running policy is data and still requires future explicit workflow authorization before execution.

Unknown fields and unsafe templates fail validation. Instance pool passwords belong in the future secret store and are referenced by identifiers; they are never included in version data. Workflow runs retain a restrictive foreign key to `profile_versions.id`. [Continuous timed profiles](timed-tests.md) preserve that exact version through timing and evaluation inputs. Reports must retain it as ADR-0008 requires.

Run `./scripts/testing/run.sh database --filter ProfileTest`, the complete application suite, and the browser command. Tests cover independent defaults, append-only edits, raw-SQL immutability, site selection, cloning, denied operator writes, unsafe configuration rejection, and Livewire rendering.

Site selection writes its previous and new version, administrator actor, and time in a selection event in the same transaction as the site update. Missing selections show validation feedback before any database change. Historical selections are preserved; the current site foreign key remains the active configuration.

Default installation locks its owned database lease row through transaction commit. Selection-table creation can resume without replacing history. A separate resumable migration protects existing selection rows from updates and deletes.

A resumable migration also prevents updates to profile identity records, preserving the exact name used by every historical version. Loading, editing, cloning, and selecting an existing version verify its stored SHA-256 hash and validate its configuration. A corrupt version produces configuration validation feedback before exposing its document or changing a site selection.

Legacy immutable documents record schema version 1. New defaults use schema 2 for [continuous timing policy](timed-tests.md). Its validator has fixed fields and rules independent of installation defaults. Future contract changes must add a new validator and explicit compatibility handling, while retaining the version 1 validator. Unknown contracts fail before viewing or selection. The resumable migration assigns version 1 to existing documents without rewriting their bytes, hashes, or immutability triggers. Rollback refuses to discard any later contract identifier.

Publishing a new profile version or selecting one for a site requires distinct, admitted, reviewed, unrevoked catalog manifest IDs with verified private bytes. Historical schema 1 and 2 versions containing duplicate identifiers remain readable and can be loaded, corrected and saved or cloned into a new version. These admission checks never rewrite historical configuration bytes or hashes.

Cloning selects and loads the clone's initial version. Subsequent saves publish only to that clone.

Startup timeout must exceed one initial sampling cadence plus the cadence-rounded stabilization period. The first observation need not coincide with verified resume. With 61-second stabilization and 60-second sampling, the timeout must exceed 180 seconds. Equal deadlines cannot admit a completing stabilization observation. Collection delays and unhealthy observations can still exhaust the startup window.

The required sensor count per board is limited to one or two. The current component parser extracts only `chip_temp_c` and `pcb_temp_c`; profiles requiring more sensors are rejected before publication or selection. Supporting more sensors requires a parser and profile-contract change.
