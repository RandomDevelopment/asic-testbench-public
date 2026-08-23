#!/usr/bin/env python3
"""Generate a printable MegaMiner ASIC test report from JSON snapshots."""

import argparse
import base64
import html
import json
from pathlib import Path


def fmt_num(value, digits=2, suffix=""):
    if value is None:
        return "n/a"
    return f"{float(value):.{digits}f}{suffix}"


def svg_data_uri(path):
    data = Path(path).read_bytes()
    return "data:image/svg+xml;base64," + base64.b64encode(data).decode()


def pool_text(miner):
    for group in miner.get("pools") or []:
        for pool in group.get("pools") or []:
            if pool.get("active"):
                url = pool.get("url")
                if isinstance(url, dict):
                    host = url.get("host", "")
                    port = url.get("port", "")
                    url_s = f"{host}:{port}" if port else host
                else:
                    url_s = str(url)
                return f"{url_s} / {pool.get('user', '')}"
    return "n/a"


def board_rows(miner):
    rows = []
    for b in miner.get("hashboards") or []:
        rows.append(
            "<tr>"
            f"<td>{html.escape(str(b.get('position')))}</td>"
            f"<td>{'yes' if b.get('active') else 'no'}</td>"
            f"<td>{html.escape(str(b.get('working_chips')))} / {html.escape(str(b.get('expected_chips')))}</td>"
            f"<td>{fmt_num((b.get('hashrate') or {}).get('value'))} TH/s</td>"
            f"<td>{fmt_num(b.get('board_temperature'), 1)} C</td>"
            f"<td>{fmt_num(b.get('outlet_temperature'), 1)} C</td>"
            f"<td>{fmt_num(b.get('frequency'), 0)} MHz</td>"
            "</tr>"
        )
    return "\n".join(rows)


def render(miner, logo_uri, out_html):
    observed = (miner.get("hashrate") or {}).get("value") or 0
    expected = (miner.get("expected_hashrate") or {}).get("value") or 0
    pct = (observed / expected * 100) if expected else 0
    threshold = expected * 0.9 if expected else 0
    final_status = "STOPPED / COOLING" if observed == 0 else "RUNNING"
    prior = miner.get("_prior_hashrate")
    prior_pct = (prior / expected * 100) if expected and prior is not None else None
    chips = f"{miner.get('total_chips', 'n/a')} / {miner.get('expected_chips', 'n/a')}"
    fans = ", ".join(f"{int(round(f.get('rpm', 0)))} RPM" for f in (miner.get("fans") or [])) or "n/a"
    psu_fans = ", ".join(f"{int(round(f.get('rpm', 0)))} RPM" for f in (miner.get("psu_fans") or [])) or "n/a"
    messages = miner.get("messages") or []
    message_text = "none" if not messages else "; ".join(str(m.get("message", m)) for m in messages)
    stop_note = miner.get("_stop_note", "")

    content = f"""<!doctype html>
<html>
<head>
<meta charset="utf-8">
<title>MegaMiner ASIC Test Report - {html.escape(miner.get('ip', ''))}</title>
<style>
@page {{ size: letter; margin: 0.42in; }}
body {{ font-family: Arial, Helvetica, sans-serif; color: #151515; margin: 0; }}
.header {{ display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 3px solid #111; padding-bottom: 14px; }}
.logo {{ width: 210px; max-height: 70px; object-fit: contain; }}
h1 {{ font-size: 24px; margin: 0 0 4px; letter-spacing: 0; }}
.sub {{ color: #555; font-size: 12px; }}
.status {{ margin-top: 16px; padding: 14px; background: #f1f5f3; border: 1px solid #b8c8bf; }}
.status strong {{ font-size: 20px; }}
.grid {{ display: grid; grid-template-columns: 1fr 1fr; gap: 10px 18px; margin-top: 16px; }}
.item {{ border-bottom: 1px solid #ddd; padding-bottom: 7px; }}
.label {{ color: #666; font-size: 10px; text-transform: uppercase; font-weight: 700; }}
.value {{ font-size: 14px; margin-top: 2px; overflow-wrap: anywhere; }}
table {{ width: 100%; border-collapse: collapse; margin-top: 16px; font-size: 12px; }}
th, td {{ border: 1px solid #d8d8d8; padding: 7px; text-align: left; }}
th {{ background: #efefef; }}
.note {{ margin-top: 14px; font-size: 11px; color: #555; }}
</style>
</head>
<body>
<div class="header">
  <div>
    <h1>ASIC Test Report</h1>
    <div class="sub">Generated 2026-05-30 18:56 CDT</div>
  </div>
  <img class="logo" src="{logo_uri}">
</div>

<div class="status">
  <strong>{final_status}</strong><br>
  Final observed hashrate: {fmt_num(observed)} TH/s. Final wattage: {fmt_num(miner.get('wattage'), 0)} W. {html.escape(stop_note)}
</div>

<div class="grid">
  <div class="item"><div class="label">IP</div><div class="value">{html.escape(miner.get('ip', 'n/a'))}</div></div>
  <div class="item"><div class="label">MAC</div><div class="value">{html.escape(miner.get('mac', 'n/a'))}</div></div>
  <div class="item"><div class="label">Model</div><div class="value">{html.escape((miner.get('device_info') or {}).get('model', 'n/a'))}</div></div>
  <div class="item"><div class="label">Make / Firmware</div><div class="value">{html.escape((miner.get('device_info') or {}).get('make', 'n/a'))} / {html.escape(miner.get('firmware_version', 'n/a'))}</div></div>
  <div class="item"><div class="label">Control Board</div><div class="value">{html.escape(miner.get('control_board_version', 'n/a'))}</div></div>
  <div class="item"><div class="label">Hostname</div><div class="value">{html.escape(miner.get('hostname', 'n/a'))}</div></div>
  <div class="item"><div class="label">Expected Hashrate</div><div class="value">{fmt_num(expected)} TH/s</div></div>
  <div class="item"><div class="label">Pass Threshold</div><div class="value">{fmt_num(threshold)} TH/s, 90% of expected</div></div>
  <div class="item"><div class="label">Pre-stop Hashrate</div><div class="value">{fmt_num(prior)} TH/s{'' if prior_pct is None else f' ({fmt_num(prior_pct, 1)}%)'}</div></div>
  <div class="item"><div class="label">Final Hashrate</div><div class="value">{fmt_num(observed)} TH/s ({fmt_num(pct, 1)}%)</div></div>
  <div class="item"><div class="label">Chips</div><div class="value">{html.escape(chips)}</div></div>
  <div class="item"><div class="label">Fans</div><div class="value">{html.escape(fans)}; PSU {html.escape(psu_fans)}</div></div>
  <div class="item"><div class="label">Active Pool</div><div class="value">{html.escape(pool_text(miner))}</div></div>
  <div class="item"><div class="label">Messages</div><div class="value">{html.escape(message_text)}</div></div>
</div>

<table>
  <thead><tr><th>Board</th><th>Active</th><th>Chips</th><th>Hashrate</th><th>Board Temp</th><th>Outlet Temp</th><th>Freq</th></tr></thead>
  <tbody>{board_rows(miner)}</tbody>
</table>

<div class="note">Report reflects the final shutdown/cooling snapshot. Miners were stopped with WhatsMiner API power_off after MCP pause returned success:false.</div>
</body>
</html>"""
    Path(out_html).write_text(content)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("json_file")
    parser.add_argument("--logo", default=str(Path(__file__).resolve().parents[1] / "assets" / "megaminer-logo.svg"))
    parser.add_argument("--out-dir", default=str(Path(__file__).resolve().parents[1] / "reports"))
    args = parser.parse_args()

    data = json.loads(Path(args.json_file).read_text())
    out_dir = Path(args.out_dir)
    out_dir.mkdir(parents=True, exist_ok=True)
    logo = svg_data_uri(args.logo)
    outputs = []
    for miner in data:
        ip_slug = miner.get("ip", "miner").replace(".", "-")
        out = out_dir / f"megaminer-asic-test-report-{ip_slug}.html"
        render(miner, logo, out)
        outputs.append(str(out))
    print("\n".join(outputs))


if __name__ == "__main__":
    main()
