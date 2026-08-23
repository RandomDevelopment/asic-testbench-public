#!/usr/bin/env python3
"""Resolve OpenClaw sessions, inject easy-test updates, and format closeout."""

from __future__ import annotations

import argparse
import json
import subprocess
import sys
import time
from pathlib import Path
from typing import Any


class NotifyError(RuntimeError):
    pass


def run_openclaw(args: list[str], timeout: int) -> dict[str, Any]:
    try:
        completed = subprocess.run(
            ["openclaw", *args],
            check=False,
            capture_output=True,
            text=True,
            timeout=timeout,
        )
    except FileNotFoundError as exc:
        raise NotifyError("openclaw CLI is not installed") from exc
    except subprocess.TimeoutExpired as exc:
        raise NotifyError(f"openclaw CLI timed out after {timeout}s") from exc

    if completed.returncode != 0:
        detail = completed.stderr.strip() or completed.stdout.strip() or "no output"
        raise NotifyError(f"openclaw CLI exited {completed.returncode}: {detail}")
    try:
        payload = json.loads(completed.stdout)
    except json.JSONDecodeError as exc:
        raise NotifyError("openclaw CLI returned invalid JSON") from exc
    if not isinstance(payload, dict):
        raise NotifyError("openclaw CLI returned a non-object JSON response")
    return payload


def resolve_session(value: str, agent_id: str) -> str:
    listing = run_openclaw(
        ["sessions", "--agent", agent_id, "--limit", "all", "--json"],
        timeout=60,
    )
    sessions = listing.get("sessions")
    if not isinstance(sessions, list):
        raise NotifyError("OpenClaw session listing did not contain sessions")
    matches = [
        item
        for item in sessions
        if isinstance(item, dict)
        and (item.get("key") == value or item.get("sessionId") == value)
    ]
    if len(matches) != 1:
        raise NotifyError(f"session id/key did not resolve uniquely: {value}")
    key = matches[0].get("key")
    if not isinstance(key, str) or not key:
        raise NotifyError("resolved session has no session key")
    return key


def inject(session_key: str, message: str, label: str, attempts: int) -> dict[str, Any]:
    params = json.dumps(
        {"sessionKey": session_key, "message": message, "label": label},
        separators=(",", ":"),
    )
    last_error = "chat.inject was not attempted"
    for attempt in range(1, attempts + 1):
        try:
            response = run_openclaw(
                [
                    "gateway",
                    "call",
                    "chat.inject",
                    "--json",
                    "--timeout",
                    "60000",
                    "--params",
                    params,
                ],
                timeout=90,
            )
            if response.get("ok") is True and response.get("messageId"):
                return response
            last_error = f"chat.inject did not confirm delivery: {response}"
        except NotifyError as exc:
            last_error = str(exc)
        if attempt < attempts:
            time.sleep(15)
    raise NotifyError(f"{last_error}; attempts={attempts}")


def read_json(path: Path) -> Any | None:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError):
        return None


def hashrate_value(value: Any) -> str:
    if isinstance(value, dict):
        value = value.get("value")
    if isinstance(value, (int, float)):
        return f"{value:g} TH/s"
    return "hashrate unavailable"


def format_terminal(output_dir: Path, exit_code: int, blocker: str) -> str:
    final_report = read_json(output_dir / "final-report.json")
    finalization = read_json(output_dir / "finalization-result.json")
    reports_by_ip: dict[str, dict[str, Any]] = {}
    if isinstance(final_report, list):
        reports_by_ip = {
            str(item.get("ip")): item
            for item in final_report
            if isinstance(item, dict) and item.get("ip")
        }

    lines = [
        "Easy miner test completed." if exit_code == 0 else f"Easy miner test stopped with exit code {exit_code}."
    ]
    results = finalization.get("results") if isinstance(finalization, dict) else None
    if isinstance(results, list) and results:
        for result in results:
            if not isinstance(result, dict):
                continue
            ip = str(result.get("ip") or "unknown IP")
            report = reports_by_ip.get(ip, {})
            params = report.get("sqlite_ready_fields") if isinstance(report, dict) else {}
            if not isinstance(params, dict):
                params = {}
            readback = result.get("sqlite_readback")
            if not isinstance(readback, dict):
                readback = {}
            post = report.get("post_test_state") if isinstance(report, dict) else {}
            if not isinstance(post, dict):
                post = {}
            unit = params.get("unit") or report.get("model") or "model unavailable"
            serial = report.get("serial_number") or "serial unavailable"
            status = result.get("status") or report.get("status") or "UNKNOWN"
            fault = readback.get("status_summary") or report.get("result_reason") or "no result detail"
            row = result.get("sqlite_row_id") or "none"
            print_job = result.get("print_job_id") or "none"
            print_verified = result.get("print_verified") is True
            report_path = result.get("report_path") or "none"
            paused = post.get("verified_paused") is True
            stopped = f"paused={str(paused).lower()}, {hashrate_value(post.get('hashrate'))}"
            lines.append(
                f"- {ip}: {status}, {unit}, serial {serial}, {fault}; "
                f"SQLite row {row}; print job {print_job}, verified={str(print_verified).lower()}; "
                f"{stopped}; report {report_path}"
            )
    elif reports_by_ip:
        for ip, report in reports_by_ip.items():
            post = report.get("post_test_state")
            if not isinstance(post, dict):
                post = {}
            params = report.get("sqlite_ready_fields")
            if not isinstance(params, dict):
                params = {}
            lines.append(
                f"- {ip}: {report.get('status', 'UNKNOWN')}, "
                f"{params.get('unit') or report.get('model') or 'model unavailable'}, "
                f"serial {report.get('serial_number') or 'unavailable'}, "
                f"paused={str(post.get('verified_paused') is True).lower()}, "
                f"{hashrate_value(post.get('hashrate'))}"
            )
    else:
        lines.append("- No finalized miner report was produced.")

    if blocker:
        lines.append(f"Blocker: {blocker}")
    lines.append(f"Artifacts: {output_dir}")
    return "\n".join(lines)


def parser() -> argparse.ArgumentParser:
    root = argparse.ArgumentParser()
    sub = root.add_subparsers(dest="command", required=True)

    resolve = sub.add_parser("resolve")
    resolve.add_argument("--session", required=True)
    resolve.add_argument("--agent", default="main")

    send = sub.add_parser("inject")
    send.add_argument("--session-key", required=True)
    send.add_argument("--message", required=True)
    send.add_argument("--label", default="Easy Miner Test")
    send.add_argument("--attempts", type=int, choices=range(1, 4), default=1)

    terminal = sub.add_parser("terminal")
    terminal.add_argument("--output-dir", type=Path, required=True)
    terminal.add_argument("--exit-code", type=int, required=True)
    terminal.add_argument("--blocker", default="")
    return root


def main() -> int:
    args = parser().parse_args()
    try:
        if args.command == "resolve":
            print(resolve_session(args.session, args.agent))
        elif args.command == "inject":
            print(
                json.dumps(
                    inject(args.session_key, args.message, args.label, args.attempts),
                    separators=(",", ":"),
                )
            )
        else:
            print(format_terminal(args.output_dir, args.exit_code, args.blocker))
    except NotifyError as exc:
        print(str(exc), file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
