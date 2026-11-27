# Appliance setup and the operator bench

Open the appliance address from its console on a trusted LAN. A fresh appliance opens first-run setup. A protected appliance asks an administrator to sign in first. The console shows its IPv4 addresses, host name, and service and setup status when it refreshes. The wizard shows the address used by the browser, web and database availability, and whether it found a supported DHCP subnet. Packaged appliances mount the systemd-networkd lease directory read-only in the web container. If the lease is missing or unreadable, enter the range manually. Opening setup sends no requests to miners or printers.

1. Choose open access or password protection. Open access gives anyone on the reachable network access to settings and results. A protected setup saves the administrator password through the existing account service and asks you to sign in again to resume.
2. Enter a site name and IANA timezone. Add the names of the physical bench slots.
3. Optionally save and review an IPv4 address, CIDR subnet or inclusive range. You can select the subnet from a supported DHCP lease when one is available. The selected subnet is saved as a fixed range. Later lease changes do not expand it.
4. Choose an optional default test profile version and the firmware target. You can select a saved profile or install the built-in defaults. This preference is for profile-based testing. The current bench runs read-only observations.
5. Optionally choose a configured direct IPP printer or add one using its literal address, explicit port, and path. Use the installation-managed IPPS credential if the printer requires authentication. The packaged appliance saves printer settings for later use. Live IPP is unavailable until a separately reviewed deployment supplies printer egress and the settings and network exclusions in the [printing guide](printing.md).
6. Review the development update policy. Automatic installation is off by default and enabling it requires explicit authorization.
7. Review the saved choices and choose **Launch bench**. Setup does not run discovery, print anything, or enable miner writes.

Each saved step survives a new browser session or an appliance restart. **Restart setup** clears an incomplete draft while retaining any enabled password protection. Once setup completes, reopening its URL or submitting an old setup form cannot change the completed configuration. Use **Settings** to edit site, network, slots, profile, firmware target and printer. If settings change while a form is open, reload it before editing again. Use Settings links to manage [access](authentication.md), the firmware catalog and [updates](automatic-updates.md). Pool templates and authorization of firmware tools or packages are outside this wizard.

An administrator opening Bench after a successful update sees **Review appliance update** when the installed revision is pending review. Acknowledgment hides the wizard for that exact revision. The updater timer clears the host flag on its next run, including when automatic installation is off.

## Bench

- **Launch** opens Bench after setup and any administrator update review.
- **Start** schedules a read-only observation after you enter one exact miner IPv4 address and authorize the read. An address must be within the saved range when one is configured. The scheduler records readings while the appliance is running and the page shows elapsed time, readings and errors. Observations report diagnostic faults and incomplete reads. Profile-backed range discovery and pass/fail testing need the separate live bench runner. Configure, resume and stop the physical miner through its own interface.
- **Print** submits the retained observation report as a PDF through the configured IPP printer. A repeat click reopens the original job. Bench shows **Printed** only after the existing exact-job status check reports completion. Use **Settings > Printers** for recovery or an explicitly authorized reprint.

Replay discovery, inventory and workflow pages are available only to the developer test suite. The operator Bench and its observation history use live records.

## Logs and verification

An observation run ID ties together timestamped Start and Stop actions, the agent request and response, command-level miner reads, saved readings and errors, report access and print job transitions. The app records safe telemetry and response metadata. It omits raw response bodies, credentials and request URLs from logs. **Settings > Appliance status > Download debug logs** uses the existing local export. Look for the run ID in `laravel.log` and `compose/observation-agent.log`. The export is bounded and redacted. Review it before sharing.

Run `./scripts/testing/run.sh browser` for browser coverage. The onboarding project exercises opening setup, validation, a new browser session, draft reset, optional steps and completed setup lockout. The database suites `OperatorSetupTest`, `DevelopmentMvpTest` and `PrintingTest` cover reviewed settings, exact update acknowledgment, read-only evidence and the print completion boundary. The repository runners export per-case and suite durations in their JUnit reports under `artifacts/testing/`.

This change adds database migrations. The existing development updater rejects a candidate with different migration hashes. Adopt it through a fresh installation or a separately reviewed, data-preserving upgrade. Use the matching observation-agent image for command-level logs. Live appliance boot, upgrade, physical miner and physical printer acceptance require separate authorization.
