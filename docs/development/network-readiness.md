# Supplied network-readiness snapshots

Related issue: [#53](https://github.com/RandomDevelopment/asic-testbench/issues/53).

[NetworkReadiness](../../app/Domain/NetworkReadiness.php) is a pure IPv4 classifier. It does not collect host information, inspect interfaces, resolve DNS, open sockets, change networking or authorize discovery. Its input comes from a caller-supplied synthetic snapshot. There is no readiness snapshot collector or classifier browser integration yet. The bench's separate [DHCP discovery default](discovery.md) reads local lease files only to suggest an editable range; it does not classify readiness or authorize network contact.

The schema version is integer `1`. Unknown fields and scalar coercion fail with `invalid_network_snapshot`. Lists contain at most 64 entries. An interface name is an opaque local label; it must be unique. Do not put credentials, hostnames or device identifiers in a snapshot.

```json
{
  "schema_version": 1,
  "platform": "virtualbox",
  "attachment": "bridged",
  "dns_ready": true,
  "interfaces": [
    {"name": "eth0", "address": "192.0.2.2", "prefix": 24, "link_up": true}
  ],
  "routes": [
    {"network": "0.0.0.0/0", "gateway": "192.0.2.1", "interface": "eth0"}
  ],
  "container_networks": ["198.51.100.0/24"],
  "miner_ranges": ["192.0.2.16/28"]
}
```

`platform` is `virtualbox`, `compose` or `unknown`. `attachment` is `bridged`, `local_lan`, `nat`, `disconnected` or `unknown`. Interfaces describe the supplied uplink view, not a container interface inferred to be the physical LAN. Each route names a supplied interface and an IPv4 gateway inside that interface's subnet. Networks must be aligned IPv4 CIDRs. IPv6 collection and classification are not supported by this schema.

The returned view model contains `schema_version`, `classification`, `guidance` and `contact_authorized`. It omits addresses and interface names. Contact authorization is always false.

- `disconnected` means there is no active supplied interface or attachment.
- `overlap` means a configured miner range intersects a supplied container network.
- `nat_only` means the supplied attachment is NAT.
- `likely_lan` means one active interface contains every configured miner range, with a local attachment and supplied DNS readiness.
- `routed` means at least one miner range requires a supplied route and every range has a direct or routed path.
- `ambiguous` covers missing ranges, multiple active interfaces, missing DNS readiness, unknown platform/attachment and incomplete routing.

A route is evidence of configuration, not reachability. An operator must verify the actual deployment before separately authorizing contact. [Destination admission](destination-admission.md), authorization, identity and lease checks remain separate requirements.

Run the focused tests with `./scripts/testing/run.sh unit --filter NetworkReadinessTest`. The synthetic cases cover direct LAN, NAT, disconnection, overlap, routing, missing evidence and invalid input. They do not validate a VM or appliance.
