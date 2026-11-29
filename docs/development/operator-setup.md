# Appliance setup and the operator bench

Open the appliance address from its console on a trusted LAN. A fresh appliance opens first-run setup. A protected appliance asks an administrator to sign in first. The console shows its IPv4 addresses, host name, and service and setup status when it refreshes. The wizard shows the address used by the browser, web and database availability, and whether it found a supported DHCP subnet. Packaged appliances mount the systemd-networkd lease directory read-only in the web container. If the lease is missing or unreadable, enter the range manually. Opening setup sends no requests to miners or printers.

1. Choose open access or password protection. Open access gives anyone on the reachable network access to settings and results. A protected setup saves the administrator password through the existing account service and asks you to sign in again to resume.
2. Enter a site name and IANA timezone. Add the names of the physical bench slots.
3. Optionally save and review an IPv4 address, CIDR subnet or inclusive range. You can select the subnet from a supported DHCP lease when one is available. The selected subnet is saved as a fixed range. Later lease changes do not expand it.
4. Choose an optional default test profile version and the firmware target. You can select a saved profile or install the built-in defaults. Timed testing uses a selected MegaMiner profile with three configured pools.
5. Optionally choose a configured direct IPP printer or add one using its literal address, explicit port, and path. Use the installation-managed IPPS credential if the printer requires authentication. The packaged appliance saves printer settings for later use. Live IPP is unavailable until a separately reviewed deployment supplies printer egress and the settings and network exclusions in the [printing guide](printing.md).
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

This change adds database migrations. The existing development updater rejects a candidate with different migration hashes. Adopt it through a fresh installation or a separately reviewed, data-preserving upgrade. Use the matching observation-agent image for command-level logs. Live appliance boot, upgrade, physical miner and physical printer acceptance require separate authorization.

This repository change requires a migrated database and the matching observation-agent image for command-level logs. Live appliance boot, upgrade, physical miner and physical printer acceptance require separate authorization.
