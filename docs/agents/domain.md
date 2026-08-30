# Domain docs

This repository uses a **single-context** domain layout. There is one context, one set of binding sources.

## Reading order for implementation

1. Read `PROJECT_SPEC.md` at the repository root.
2. Read `FEATURES.md` at the repository root.
3. Read `docs/architecture/migration-decisions.md`.
4. Read `docs/architecture/configuration-profiles.md`.
5. Read root `CONTEXT.md` when it is present.
6. Read relevant ADRs under `docs/adr/` when they are present.

Treat `PROJECT_SPEC.md`, `FEATURES.md`, and `docs/architecture/` as binding.

## Lazy context files

Missing future context files are not errors and must not be created speculatively. Workflow tools such as `domain-modeling` create `CONTEXT.md` and ADRs under `docs/adr/` lazily, only when terms or decisions are resolved.

## Vocabulary

Use terminology defined in `CONTEXT.md` when it exists. If `CONTEXT.md` does not exist yet, use plain, consistent terms and surface any conflict with an accepted architecture decision rather than silently overriding it.
