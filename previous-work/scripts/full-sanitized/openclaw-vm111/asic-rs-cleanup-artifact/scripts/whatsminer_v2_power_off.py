#!/usr/bin/env python3
"""Send WhatsMiner V2 power_off using the miner's write-API unlock path."""

import argparse
import base64
import hashlib
import json
import socket
import subprocess

UNLOCK_CLIENT = "heatcore"
UNLOCK_MAGIC = "3804fe31981418ce711a31d94bc69651"


def recv_all(sock):
    chunks = []
    while True:
        chunk = sock.recv(4096)
        if not chunk:
            break
        chunks.append(chunk)
    return b"".join(chunks).decode(errors="replace").strip()


def rpc_once(ip, payload, port=4028, timeout=8):
    with socket.create_connection((ip, port), timeout=timeout) as sock:
        sock.settimeout(timeout)
        sock.sendall(json.dumps(payload, separators=(",", ":")).encode())
        return recv_all(sock)


def md5crypt_part(password, salt):
    result = subprocess.check_output(
        ["openssl", "passwd", "-1", "-salt", salt, password],
        text=True,
    ).strip()
    return result.split("$")[3]


def aes_ecb_base64(key_text, data_text):
    key_hex = hashlib.sha256(key_text.encode()).hexdigest()
    data = data_text.encode()
    data += b"\x00" * ((16 - (len(data) % 16)) % 16)
    enc = subprocess.check_output(
        ["openssl", "enc", "-aes-256-ecb", "-K", key_hex, "-nosalt", "-nopad"],
        input=data,
    )
    return base64.b64encode(enc).decode()


def aes_ecb_decrypt(key_text, b64_text):
    key_hex = hashlib.sha256(key_text.encode()).hexdigest()
    dec = subprocess.check_output(
        ["openssl", "enc", "-d", "-aes-256-ecb", "-K", key_hex, "-nosalt", "-nopad"],
        input=base64.b64decode(b64_text),
    )
    return dec.rstrip(b"\x00").decode(errors="replace")


def get_token_data(ip, password):
    data = json.loads(rpc_once(ip, {"command": "get_token"}))
    msg = data["Msg"]
    pwd_md5 = md5crypt_part(password, msg["salt"])
    host_sign = md5crypt_part(pwd_md5 + msg["time"], msg["newsalt"])
    return pwd_md5, host_sign, data


def unlock_write_api(ip, password, timeout=8):
    with socket.create_connection((ip, 4028), timeout=timeout) as sock:
        sock.settimeout(timeout)
        sock.sendall(
            json.dumps(
                {
                    "command": "open_write_api",
                    "client": UNLOCK_CLIENT,
                    "enable": True,
                },
                separators=(",", ":"),
            ).encode()
        )
        first = sock.recv(4096).decode(errors="replace").strip()
        first_data = json.loads(first)
        msg = first_data["Msg"]
        pwd_md5 = md5crypt_part(password, msg["salt"])
        token_data = f"{msg['time']}{msg['newsalt']}{UNLOCK_MAGIC}{pwd_md5}"
        token = hashlib.md5(token_data.encode()).hexdigest()
        sock.sendall(json.dumps({"token": token}, separators=(",", ":")).encode())
        try:
            second = sock.recv(4096).decode(errors="replace").strip()
        except TimeoutError:
            second = ""
    return {"open_write_api": first_data, "unlock_response": second}


def privileged_command(ip, command, parameter, password):
    pwd_md5, host_sign, token_raw = get_token_data(ip, password)
    request = {"command": command, "parameter": parameter, "token": host_sign}
    encrypted = aes_ecb_base64(pwd_md5, json.dumps(request, separators=(",", ":")))
    response_text = rpc_once(ip, {"enc": 1, "data": encrypted})
    response = json.loads(response_text)
    if isinstance(response, dict) and "enc" in response:
        response = json.loads(aes_ecb_decrypt(pwd_md5, response["enc"]))
    return {"token_raw": token_raw, "response": response}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("ip")
    parser.add_argument("--password", default="admin")
    args = parser.parse_args()

    result = {"initial": privileged_command(args.ip, "power_off", {"respbefore": "true"}, args.password)}
    initial_status = json.dumps(result["initial"]["response"]).lower()
    if "permission" in initial_status or "fail" in initial_status or "access write" in initial_status:
        result["unlock"] = unlock_write_api(args.ip, args.password)
        result["retry"] = privileged_command(args.ip, "power_off", {"respbefore": "true"}, args.password)
    print(json.dumps(result, indent=2))


if __name__ == "__main__":
    main()
