#!/usr/bin/env bash
# Conservative superset of inputs re-included by the project build allowlist.
ignored_source_inputs() {
  local pattern
  local paths=()
  while IFS= read -r pattern || [[ -n "$pattern" ]]; do
    [[ "$pattern" == '!'* ]] || continue
    pattern=${pattern:1}
    [[ "$pattern" != */ ]] || pattern="${pattern}**"
    paths+=(":(glob)$pattern")
  done < .dockerignore
  [[ ${#paths[@]} -gt 0 ]] || return 1
  git ls-files --others --ignored --exclude-standard -- "${paths[@]}"
}
