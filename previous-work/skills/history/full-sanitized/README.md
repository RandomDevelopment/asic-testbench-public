# Full Sanitized Skill History

This directory preserves full public-safe historical skill contents, not only metadata.

Included:

- 6 located source `SKILL.md` snapshots;
- all 61 Skill Workshop `PROPOSAL.md` versions;
- 38 string-valued prior versions extracted from 40 rollback records.

Two rollback records represented initial skill creation and therefore had null `previousContent`; their proposal versions and disposition metadata remain available.

Proposal status and goals are listed in `../skill-workshop-index.tsv`. Rejected, stale, and quarantined versions remain historical counterexamples and must not be mistaken for current policy.

`PROPOSAL-VERSION-GROUPS.tsv` groups proposal copies by exact source hash.

Sensitive values were replaced using the same sanitizer and provenance manifest as the script archive.
