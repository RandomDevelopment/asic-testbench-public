#!/usr/bin/env python3
"""Return one verified ASIC.rs MinerData object as JSON."""

from __future__ import annotations

import argparse
import ipaddress
import json
import selectors
import subprocess
import sys
import time
from pathlib import Path


MCP_BINARY = Path("/home/user/.cargo/bin/asic-rs-mcp")
MCP_CONFIG = Path("/home/user/.openclaw/workspace/config/asic-rs-mcp.toml")


def receive(proc: subprocess.Popen[str], expected_id: int, timeout: float) -> dict:
    selector = selectors.DefaultSelector()
    assert proc.stdout is not None
    selector.register(proc.stdout, selectors.EVENT_READ)
    deadline = time.monotonic() + timeout
    try:
        while time.monotonic() < deadline:
            events = selector.select(max(0.1, deadline - time.monotonic()))
            if not events:
                continue
            line = proc.stdout.readline()
            if not line:
                raise RuntimeError("ASIC.rs MCP closed its output stream")
            try:
                message = json.loads(line)
            except json.JSONDecodeError:
                continue
            if message.get("id") == expected_id:
                return message
    finally:
        selector.close()
    raise TimeoutError(f"ASIC.rs MCP response {expected_id} timed out")


def send(proc: subprocess.Popen[str], message: dict) -> None:
    assert proc.stdin is not None
    proc.stdin.write(json.dumps(message, separators=(",", ":")) + "\n")
    proc.stdin.flush()


def call_get_miner_data(ip: str) -> dict:
    if not MCP_BINARY.is_file():
        raise RuntimeError(f"ASIC.rs MCP binary is missing: {MCP_BINARY}")
    if not MCP_CONFIG.is_file():
        raise RuntimeError(f"ASIC.rs MCP config is missing: {MCP_CONFIG}")

    proc = subprocess.Popen(
        [str(MCP_BINARY), "--config", str(MCP_CONFIG)],
        stdin=subprocess.PIPE,
        stdout=subprocess.PIPE,
        stderr=subprocess.DEVNULL,
        text=True,
        bufsize=1,
    )
    try:
        send(
            proc,
            {
                "jsonrpc": "2.0",
                "id": 1,
                "method": "initialize",
                "params": {
                    "protocolVersion": "2025-06-18",
                    "capabilities": {},
                    "clientInfo": {"name": "manual-powershell-launcher", "version": "1.0"},
                },
            },
        )
        initialized = receive(proc, 1, 30)
        if initialized.get("error"):
            raise RuntimeError(f"ASIC.rs initialization failed: {initialized['error']}")

        send(proc, {"jsonrpc": "2.0", "method": "notifications/initialized", "params": {}})
        send(
            proc,
            {
                "jsonrpc": "2.0",
                "id": 2,
                "method": "tools/call",
                "params": {"name": "get_miner_data", "arguments": {"ip": ip}},
            },
        )
        response = receive(proc, 2, 120)
        if response.get("error"):
            raise RuntimeError(f"ASIC.rs get_miner_data failed: {response['error']}")
        result = response.get("result") or {}
        if result.get("isError"):
            raise RuntimeError("ASIC.rs returned a miner access error")
        for item in result.get("content") or []:
            if item.get("type") == "text":
                payload = json.loads(item.get("text") or "null")
                if not isinstance(payload, dict):
                    raise RuntimeError("ASIC.rs returned a non-object miner payload")
                return payload
        raise RuntimeError("ASIC.rs returned no JSON miner payload")
    finally:
        if proc.poll() is None:
            proc.terminate()
            try:
                proc.wait(timeout=3)
            except subprocess.TimeoutExpired:
                proc.kill()
                proc.wait(timeout=3)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--ip", required=True)
    args = parser.parse_args()

    try:
        address = ipaddress.ip_address(args.ip)
        if address not in ipaddress.ip_network("192.0.2.220/22"):
            raise ValueError("address is outside 192.0.2.220/22")
        miner = call_get_miner_data(str(address))
        device = miner.get("device_info") or {}
        board_value = miner.get("control_board_version")
        if isinstance(board_value, dict):
            board_value = board_value.get("name")
        payload = {
            "ip": str(address),
            "mac": miner.get("mac"),
            "serial_number": miner.get("serial_number"),
            "make": device.get("make"),
            "model": device.get("model"),
            "firmware": device.get("firmware"),
            "firmware_version": miner.get("firmware_version"),
            "control_board": board_value,
        }
        required = ("mac", "model", "firmware", "control_board")
        missing = [key for key in required if not payload.get(key)]
        if missing:
            raise RuntimeError("ASIC.rs identity is missing: " + ", ".join(missing))
    except Exception as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1

    print(json.dumps(payload, separators=(",", ":")))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
