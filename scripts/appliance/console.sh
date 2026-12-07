#!/bin/bash
set -eu
script_dir=$(dirname "$0")
helper="${TESTBENCH_RELEASE_DIR:-/usr/lib/testbench-release}/console_banner.py"
if [[ ! -f "$helper" && -f "$script_dir/console_banner.py" ]]; then
  helper="$script_dir/console_banner.py"
fi
exec python3 -B "$helper" "$@"
