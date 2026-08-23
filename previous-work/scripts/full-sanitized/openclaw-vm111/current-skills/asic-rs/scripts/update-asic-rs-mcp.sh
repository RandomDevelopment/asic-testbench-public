#!/usr/bin/env bash
set -euo pipefail

repo=${ASIC_RS_REPO:-/home/user/.openclaw/repos/asic-rs}
bin=${ASIC_RS_MCP_BIN:-/home/user/.cargo/bin/asic-rs-mcp}
config=${ASIC_RS_MCP_CONFIG:-/home/user/.openclaw/workspace/config/asic-rs-mcp.toml}

if [[ ! -d "$repo/.git" ]]; then
  echo "ERROR: missing asic-rs git checkout at $repo" >&2
  exit 1
fi

cd "$repo"
git status --short
git fetch --all --prune
git pull --ff-only
cargo build --release --bin asic-rs-mcp
install -m 0755 target/release/asic-rs-mcp "$bin"
"$bin" --help >/dev/null
[[ -f "$config" ]] || { echo "ERROR: missing MCP config at $config" >&2; exit 1; }
echo "Installed $bin from $repo"
