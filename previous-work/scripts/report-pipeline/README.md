# Deterministic Report Pipeline

These files are public-safe copies from the 2026-08-22 `miner-testing` skill:

- `fetch_miner_snapshot.py` reads live miner data through the firmware API fallback.
- `build_miner_report_params.py` converts source evidence into a strict parameter contract.
- `render_miner_report.py` validates that contract and renders deterministic plain text.
- `examples/s19j-pro-96t-pass.json` is a synthetic passing example updated to the renderer's current strict contract.

This split is worth preserving in ASIC Testbench. Device access, policy decisions, and presentation should remain separate.

Known limitations:

- The snapshot helper is VNish-specific and uses the known fresh-install default credential as a narrow fallback.
- The builder does not decide whether the evidence is trustworthy. Callers must supply identity-consistent observations.
- A passing report omits the `Result` section by design. Failed reports may contain concise fault evidence.
- Report rendering is not proof that the miner ran for the required interval. Runtime evidence and persisted samples must be validated before building the final parameters.
- The scripts do not own printing, SQLite indexing, owner verification, sticker verification, or final pause verification.
- The source skill's example had drifted behind the renderer. It still used separate pool, board, and chip fields after the renderer changed to `boards_summary` and exact-key validation. The tracked example fixes that mismatch; the exact stale source remains in the ignored raw archive.

Run the synthetic example with:

```bash
python3 previous-work/scripts/report-pipeline/render_miner_report.py \
  --input previous-work/scripts/report-pipeline/examples/s19j-pro-96t-pass.json
```
