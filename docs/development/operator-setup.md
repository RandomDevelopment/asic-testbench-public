# Appliance setup and the operator bench

Open the appliance address from its console on a trusted LAN. A fresh appliance opens first-run setup. A protected appliance asks an administrator to sign in first. The console shows its IPv4 addresses, host name, and service and setup status when it refreshes. The wizard shows the address used by the browser, web and database availability, and whether it found a supported DHCP subnet. Packaged appliances mount the systemd-networkd lease directory read-only in the web container. If the lease is missing or unreadable, enter the range manually. Opening setup sends no requests to miners or printers.

1. Choose open access or password protection. Open access gives anyone on the reachable network access to settings and results. A protected setup saves the administrator password through the existing account service and asks you to sign in again to resume.
2. Enter a site name and IANA timezone. Add the names of the physical bench slots.
3. Optionally save and review an IPv4 address, CIDR subnet or inclusive range (`0.0.0.0/0` is rejected). You can select the subnet from a supported DHCP lease when one is available. The selected subnet is saved as a fixed range. Later lease changes do not expand it. On the packaged appliance, saving a reviewed miner scope syncs the exact minimal CIDR blocks covering that range into the observation agent's `bench_network` configuration automatically, and clearing the scope removes `bench_network`. In **Bench settings > Miner network**, use **Live bench credentials and admission** to configure the write-only VNish unlock password, pool secret references, comma-separated `bench_network` CIDRs, and `denied_networks` without recreating containers. Network and credential edits are blocked (`409`) while any bench run is active or awaiting stop verification.
4. Choose an optional default test profile version and the firmware target. You can select a saved profile or install the built-in defaults. Timed testing uses a selected MegaMiner profile with three configured pools.
5. Optionally choose a configured direct IPP printer or add one using its literal address, explicit port, and path. Use the installation-managed IPPS credential if the printer requires authentication. On `0.1.0-dev.6+` OVA appliances with host CUPS and bridge firewall admission installed, fresh installations start with `PRINT_LIVE_ENABLED=false` and `PRINT_TOPOLOGY_REVIEWED=false` in `instance.env` until site exclusions (`PRINT_DENIED_NETWORKS` and optional `PRINT_DENIED_HOSTS`) are reviewed and enabled. Editing `instance.env` triggers `testbench-cups-sync.path` immediately for host CUPS queue checks/revocation, and requires restarting `testbench.service` (`systemctl restart testbench.service` when no bench run is active or awaiting stop verification) so `web`, `worker`, and `scheduler` recreate with the updated `PRINT_*` environment. Once enabled, **Printers > Local CUPS printer bridge** configures an immutable host CUPS queue for an IPP-Everywhere LAN printer (`ipp://172.30.88.1:631/printers/<queue>`). Standalone Compose deployments and older guests upgraded without host CUPS require reviewed external printer egress and network exclusions as described in the [printing guide](printing.md).
6. Review the development update policy. Automatic installation is off by default and enabling it requires explicit authorization.
7. Review the saved choices and choose **Launch bench**. Setup does not run discovery, print anything, or enable miner writes.

Each saved step survives a new browser session or an appliance restart. **Restart setup** clears an incomplete draft while retaining any enabled password protection. Once setup completes, reopening its URL or submitting an old setup form cannot change the completed configuration. Use **Settings** to edit site, network, slots, profile, firmware target and printer. If settings change while a form is open, reload it before editing again. Use Settings links to manage [access](authentication.md), the firmware catalog, [updates](automatic-updates.md), and [local diagnostics](mvp.md#local-diagnostics). Pool templates and authorization of firmware tools or packages are outside this wizard.

An administrator opening Bench after a successful update sees **Review appliance update** when the installed revision is pending review. Acknowledgment hides the wizard for that exact revision. The updater timer clears the host flag on its next run, including when automatic installation is off.

## Bench

- **Launch** opens Bench after setup and any administrator update review.
- **Start** identifies the miner in the selected physical slot, verifies configuration, and runs a timed MegaMiner VNish test after warm-up. The default closeout stops mining and verifies readback.
- **Print** submits the frozen test sheet through the CUPS IPP queue. A repeat click shows the original job. Bench shows **Printed** only when a fresh status check confirms completion.

See the [MegaMiner bench guide](../operations/megaminer-bench.md) for configuration, supported miners, the grading policy and recovery.

Replay discovery, inventory and workflow pages are available only to the developer test suite. The operator Bench and its observation history use live records.

## Logs and verification

A run ID ties together Start, Stop, verified miner commands, saved readings, reports and printer jobs. **Download run debug log** on Bench reads the retained events for that run. The appliance status page still offers the general host archive. Both exports omit credentials and raw sensitive payloads.

The development updater permits reviewed additive forward migrations recorded in `config/automatic-update-migrations.json` (with verified pre-update database dump and rollback). Five migrations absent from the delivered `dev.5` image are classified `manual_only`, so adopting `0.1.0-dev.6` from a pre-migration `dev.5` image requires a fresh build or a separately reviewed, data-preserving upgrade. Use the matching observation-agent image for command-level logs. Live appliance boot, upgrade, physical miner and physical printer acceptance require separate authorization.
