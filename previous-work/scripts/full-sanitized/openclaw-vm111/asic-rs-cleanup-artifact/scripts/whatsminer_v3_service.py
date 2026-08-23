#!/usr/bin/env python3
"""Send a WhatsMiner V3 service command.

This is a narrow fallback for cases where the MCP wrapper returns only
success:false for pause/resume and the raw miner response is needed.
"""

import argparse
import base64
import hashlib
import json
import socket
import struct
import time


def rpc(ip, payload, port=4433, timeout=6):
    data = json.dumps(payload, separators=(",", ":")).encode()
    with socket.create_connection((ip, port), timeout=timeout) as sock:
        sock.settimeout(timeout)
        sock.sendall(struct.pack("<I", len(data)))
        sock.sendall(data)
        header = sock.recv(4)
        if len(header) != 4:
            raise RuntimeError(f"short length header: {header!r}")
        length = struct.unpack("<I", header)[0]
        chunks = []
        remaining = length
        while remaining:
            chunk = sock.recv(remaining)
            if not chunk:
                raise RuntimeError("connection closed while reading response")
            chunks.append(chunk)
            remaining -= len(chunk)
    return json.loads(b"".join(chunks).decode())


def token_for(command, password, salt, timestamp):
    material = f"{command}{password}{salt}{timestamp}".encode()
    digest = hashlib.sha256(material).digest()
    token_bytes = bytearray(base64.b64encode(digest))
    if len(token_bytes) > 8:
        token_bytes[8] = 0
        token_bytes = token_bytes[:8]
    return token_bytes.decode(errors="ignore").rstrip("\x00")


def send_service(ip, service, account, password):
    salt_response = rpc(ip, {"cmd": "get.device.info", "param": "salt"})
    salt = salt_response.get("msg", {}).get("salt")
    if not salt:
        raise RuntimeError(f"no salt in response: {salt_response}")

    ts = int(time.time())
    command = "set.miner.service"
    payload = {
        "cmd": command,
        "param": service,
        "token": token_for(command, password, salt, ts),
        "account": account,
        "ts": ts,
    }
    return {"salt_response": salt_response, "service_response": rpc(ip, payload)}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("ip")
    parser.add_argument("service", choices=["start", "stop", "enable", "disable"])
    parser.add_argument("--account", default="super")
    parser.add_argument("--password", default="admin")
    args = parser.parse_args()
    print(json.dumps(send_service(args.ip, args.service, args.account, args.password), indent=2))


if __name__ == "__main__":
    main()
