# Private Previous-Work Import Tools

`build-manifest.py` creates a content-free JSON inventory for an ignored raw archive. It records relative paths, byte counts, modification timestamps, and SHA-256 hashes without copying file contents into tracked files.

Example:

```bash
python3 tools/import/build-manifest.py \
  --root previous-work-private/raw \
  --output previous-work-private/manifest.json
```

Review imported files before copying anything from `previous-work-private/` into a tracked directory. A hash manifest proves provenance, but it does not prove that the content is safe to publish or safe to execute.

`build-sanitized-archive.py` exports all located script sources and historical skill contents into tracked public-safe folders while preserving source SHA-256 provenance:

```bash
python3 tools/import/build-sanitized-archive.py \
  --raw-root previous-work-private/raw \
  --repo-root . \
  --replace-existing
```

Use `--replace-existing` only to regenerate the two exact output roots and manifest after reviewing sanitizer changes.
