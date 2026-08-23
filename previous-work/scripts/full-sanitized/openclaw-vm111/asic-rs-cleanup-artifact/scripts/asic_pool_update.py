#!/usr/bin/env python3
import argparse
import asyncio
import ipaddress
import json
import os
import sys
from dataclasses import asdict, dataclass
from pathlib import Path

ROOT = Path('/home/user/.openclaw/workspace/skills/asic-rs')
if str(ROOT / 'python') not in sys.path:
    sys.path.insert(0, str(ROOT / 'python'))

from pyasic_rs import MinerFactory, Pool, PoolGroup  # type: ignore

DEFAULT_POOLS = [
    {
        'url': 'stratum+tcp://pool1.example.invalid:3333',
        'username_tmpl': '<REDACTED_SECRET>',
        'password': '<REDACTED_SECRET>',
    },
    {
        'url': 'stratum+tcp://pool2.example.invalid:3333',
        'username_tmpl': '<REDACTED_SECRET>',
        'password': '<REDACTED_SECRET>',
    },
    {
        'url': 'stratum+tcp://pool3.example.invalid:3333',
        'username_tmpl': '<REDACTED_SECRET>',
        'password': '<REDACTED_SECRET>',
    },
]


@dataclass
class MinerSummary:
    ip: str
    mac: str | None = None
    model: str | None = None
    maker: str | None = None
    supports_pools_config: bool | None = None
    current_pools: list | None = None
    applied: bool | None = None
    verified_pools: list | None = None
    verify_attempts: list | None = None
    verify_ok: bool | None = None
    attach_mode: str | None = None
    auth_used: str | None = None
    attach_attempts: list[str] | None = None
    error: str | None = None


DEFAULT_CREDENTIALS = ["<REDACTED_SECRET>"]


def normalize_mac(mac: str | None) -> str | None:
    if not mac:
        return None
    return ''.join(ch for ch in mac.lower() if ch.isalnum())


def pool_groups_for_mac(mac: str) -> list:
    pools = []
    for entry in DEFAULT_POOLS:
        pools.append(Pool(
            url=entry['url'],
            username=entry['username_tmpl'].format(minermac=mac),
            password=entry['password'],
        ))
    return [PoolGroup(name='default', quota=1, pools=pools)]


def intended_pool_specs(mac: str) -> list[tuple[str, str]]:
    return [
        (entry['url'], entry['username_tmpl'].format(minermac=mac))
        for entry in DEFAULT_POOLS
    ]


def flatten_pool_text(value) -> str:
    if value is None:
        return ''
    if isinstance(value, str):
        return value
    return json.dumps(value, sort_keys=True, default=lambda o: getattr(o, '__dict__', str(o)))


def pools_match_expected(value, expected: list[tuple[str, str]]) -> bool:
    text = flatten_pool_text(value)
    if not all(url in text and user in text for url, user in expected):
        return False
    for url, user in expected:
        if text.count(url) != 1 or text.count(user) != 1:
            return False
    return True


async def read_pools_with_fallback(miner):
    try:
        return await miner.get_pools_config()
    except Exception:
        try:
            return await miner.get_pools()
        except Exception:
            return None


async def summarize_miner(miner, apply: bool) -> MinerSummary:
    ip = None
    try:
        data = await miner.get_data()
    except Exception:
        data = None
    try:
        ip = str(getattr(miner, 'ip', None) or getattr(data, 'ip', None) or 'unknown')
    except Exception:
        ip = 'unknown'
    out = MinerSummary(ip=ip)
    try:
        mac = await miner.get_mac()
        out.mac = mac
    except Exception:
        pass
    try:
        out.supports_pools_config = miner.supports_pools_config()
    except Exception:
        out.supports_pools_config = None
    for attr, key in [('model', 'model'), ('make', 'maker')]:
        try:
            val = getattr(data, key, None) if data is not None else None
            if attr == 'model':
                out.model = str(val) if val is not None else out.model
            else:
                out.maker = str(val) if val is not None else out.maker
        except Exception:
            pass
    pools = await read_pools_with_fallback(miner)
    if pools is not None:
        out.current_pools = json.loads(json.dumps(pools, default=lambda o: getattr(o, '__dict__', str(o))))
    else:
        out.current_pools = None

    if not apply:
        return out

    if out.supports_pools_config is False:
        out.error = 'backend does not support pool config writes'
        return out
    mac_norm = normalize_mac(out.mac)
    if not mac_norm:
        out.error = 'could not read miner MAC'
        return out
    try:
        groups = pool_groups_for_mac(mac_norm)
        result = await miner.set_pools_config(groups)
        out.applied = bool(result)
    except Exception as e:
        out.error = f'set_pools_config failed: {e}'
        return out

    expected = intended_pool_specs(mac_norm)
    verify_attempts = []
    for idx, delay in enumerate((0, 2, 5), start=1):
        if delay:
            await asyncio.sleep(delay)
        verify = await read_pools_with_fallback(miner)
        verify_json = json.loads(json.dumps(verify, default=lambda o: getattr(o, '__dict__', str(o)))) if verify is not None else None
        verify_attempts.append({
            'attempt': idx,
            'delaySeconds': delay,
            'pools': verify_json,
            'matchedExpected': pools_match_expected(verify_json, expected),
        })
        if pools_match_expected(verify_json, expected):
            out.verified_pools = verify_json
            out.verify_attempts = verify_attempts
            out.verify_ok = True
            return out

    out.verified_pools = verify_attempts[-1]['pools'] if verify_attempts else None
    out.verify_attempts = verify_attempts
    out.verify_ok = False
    out.error = 'write attempted but final delayed verification did not match intended 3-pool config'
    return out


async def get_miner(factory, ip: str):
    miner_opt = await factory.get_miner(ip)
    if miner_opt is None:
        raise RuntimeError('unsupported or undiscovered miner')
    return miner_opt


async def direct_attach(ip: str, username: str | None = None, password: str | None = None):
    factory = MinerFactory().with_identification_timeout_secs(8).with_connectivity_timeout_secs(3).with_connectivity_retries(1)
    miner = await factory.get_miner(ip)
    if miner is None:
        return None, 'direct-no-match'
    if username is not None and password is not None:
        try:
            miner.set_auth(username, password)
            return miner, f'direct-auth:{username}'
        except Exception as e:
            return miner, f'direct-auth-set-failed:{e}'
    return miner, 'direct-default'


async def attach_miner(ip: str, username: str | None = None, password: str | None = None):
    attempts = []

    miner, mode = await direct_attach(ip, username, password)
    attempts.append(mode)
    if miner is not None:
        return miner, mode, attempts

    for user, pw, label in DEFAULT_CREDENTIALS:
        miner, mode = await direct_attach(ip, user, pw)
        attempts.append(mode)
        if miner is not None:
            return miner, mode, attempts

    for subnet in [str(ipaddress.ip_network(f'{ip}/24', strict=False)), '192.0.2.220/22']:
        try:
            factory = MinerFactory.from_subnet(subnet)
            miner = await factory.get_miner(ip)
            attempts.append(f'subnet:{subnet}')
            if miner is not None:
                if username is not None and password is not None:
                    try:
                        miner.set_auth(username, password)
                        return miner, f'subnet-auth:{subnet}:{username}', attempts
                    except Exception as e:
                        attempts.append(f'subnet-auth-set-failed:{subnet}:{e}')
                return miner, f'subnet:{subnet}', attempts
        except Exception as e:
            attempts.append(f'subnet-error:{subnet}:{e}')

    return None, 'attach-failed', attempts


async def inspect(ips: list[str], username: str | None = None, password: str | None = None):
    results = []
    for ip in ips:
        miner, mode, attempts = await attach_miner(ip, username, password)
        if miner is None:
            results.append(asdict(MinerSummary(
                ip=ip,
                attach_mode=mode,
                attach_attempts=attempts,
                auth_used=(f'{username}/{password}' if username and password else None),
                error='unsupported or undiscovered miner',
            )))
            continue
        summary = await summarize_miner(miner, apply=False)
        summary.attach_mode = mode
        summary.attach_attempts = attempts
        summary.auth_used = f'{username}/{password}' if username and password else None
        results.append(asdict(summary))
    print(json.dumps(results, indent=2))


async def scan(subnet: str):
    factory = MinerFactory.from_subnet(subnet)
    miners = await factory.scan()
    results = []
    for miner in miners:
        results.append(asdict(await summarize_miner(miner, apply=False)))
    print(json.dumps(results, indent=2))


async def apply(ips: list[str], username: str | None = None, password: str | None = None):
    results = []
    for ip in ips:
        miner, mode, attempts = await attach_miner(ip, username, password)
        if miner is None:
            results.append(asdict(MinerSummary(ip=ip, attach_mode=mode, attach_attempts=attempts, auth_used=(f'{username}/{password}' if username and password else None), error='unsupported or undiscovered miner')))
            continue
        summary = await summarize_miner(miner, apply=True)
        summary.attach_mode = mode
        summary.attach_attempts = attempts
        summary.auth_used = f'{username}/{password}' if username and password else None
        if summary.error is None and attempts:
            summary.error = None
        results.append(asdict(summary))
    print(json.dumps(results, indent=2))


def main():
    p = argparse.ArgumentParser()
    sub = p.add_subparsers(dest='cmd', required=True)
    s1 = sub.add_parser('scan')
    s1.add_argument('--subnet', required=True)
    s2 = sub.add_parser('apply')
    s2.add_argument('--ips', nargs='+', required=True)
    s2.add_argument('--username')
    s2.add_argument('--password')
    s3 = sub.add_parser('inspect')
    s3.add_argument('--ips', nargs='+', required=True)
    s3.add_argument('--username')
    s3.add_argument('--password')
    args = p.parse_args()

    if args.cmd == 'scan':
        ipaddress.ip_network(args.subnet, strict=False)
        asyncio.run(scan(args.subnet))
    elif args.cmd == 'apply':
        for ip in args.ips:
            ipaddress.ip_address(ip)
        asyncio.run(apply(args.ips, args.username, args.password))
    elif args.cmd == 'inspect':
        for ip in args.ips:
            ipaddress.ip_address(ip)
        asyncio.run(inspect(args.ips, args.username, args.password))


if __name__ == '__main__':
    main()
