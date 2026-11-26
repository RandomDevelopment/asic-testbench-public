# Operator shell

The authenticated bench route is the primary application landing area. Livewire 4.4.8 and Blade render the bench, inventory intake and history, workflow timelines, configuration profiles, administrator site/slot setup, firmware catalog, and report history/corrections. Setup and the firmware catalog require administrator access. Printers provide immutable destination setup, capability checks, test-page requests and exact saved-PDF submission history through [direct IPP or replay](printing.md). The administrator appliance page shows maintenance, signed candidates, local backups and replay update attempts. Firmware execution uses synthetic replay. Authentication and local account recovery are described in [authentication](authentication.md).

The Reports page lists issued workflows in pages of 50, newest current report first. Use **Next** and **Previous** to reach older workflows, then **View versions** to open their original, current and superseded versions. Operators can download immutable customer/internal text and PDF artifacts, export version history, and issue attributed physical-fact corrections. A new version shows pending exports until the independent report job finishes. Choose **View versions** again to refresh those links. Corrections never rerun evaluation, change inventory, or request printing. See the [reporting contract](../architecture/reporting.md#attributed-corrections-and-history).

The bench renders configured physical slots with their assigned reviewed miners, recorded locations and workflow links. It shows the empty setup state only when no slots exist. An empty slot has no assigned miner. Test outcome and safety state remain separate. A current workflow must match the assigned miner, chassis, reviewed controller association and assignment event. Earlier occupant or association results appear as attributed history, and the current miner's stopped state remains unknown without matching evidence. Slot data refreshes from persisted rows. [Bench setup and assignment](bench-setup.md) describes administrator setup and attributed operator placement and removal. [Workflow intake](retest-intake.md) describes profile selection and independent attempts.

The layout wraps navigation and long identifiers on narrow screens, marks the current page, labels inputs, and renders validation errors and flash messages with accessible roles. The skip link stays hidden until it receives keyboard focus. Status text names the actual state without depending on color. Operator controls only record replay discovery, identity/fact review, bench associations and authorized workflow actions. Printer controls require explicit submission and keep acceptance separate from completion. Miner controls remain replay-only.

If the server rejects a Livewire update because the page's session expired, the page pauses updates and shows **Reload page**. Copy any unsaved inputs before selecting it. On a password-protected appliance, sign in again if prompted. The scheduler continues collecting samples for active observations while the page waits for a reload.

Every page, including login, shows a build footer with the first 12 characters of
the application's source commit. Hover over the identifier to see the full commit.
The revision comes from `APP_REVISION` baked into the application image. Builds
without revision metadata show `Build development`. See
[container builds](containers.md) for supplying the revision when building locally.

The discovery range defaults to the appliance's DHCP subnet when its supported lease is available. Operators can edit it before starting discovery. Status polling preserves edits; reloading the page recalculates the default. Without a usable lease, enter an IPv4 address, a CIDR subnet from /0 through /32, or an inclusive dash range. The /24 through /32 limit applies only to automatic DHCP inference. The replay sample remains available at `192.0.2.0/30`. See [discovery](discovery.md) for lease support and container configuration.

Run `./scripts/testing/run.sh test --filter 'BenchShellTest|BenchRenderingTest|BenchAssignmentTest|ReportTest'` for rendering and interaction contracts and `./scripts/testing/run.sh browser` for desktop navigation and the populated 375-pixel operator journey. Browser coverage includes administrator setup, empty/populated slots, identity review, assignment, workflow retest creation and abort, refresh, independent safety display and blocked removal of an incomplete workflow. It also covers pagination beyond 50 issued workflows, report corrections, pending exports, unchanged original downloads and customer-history redaction. The replay fixture's completed historical attempt and issued reports are explicitly synthetic.

The browser uses Playwright 1.64.0 and its digest-pinned Node/browser image, with an npm lockfile. It accesses only the internal project web container. No host port is published. Browser failures retain traces and JUnit results in the run's artifact directory. Supplemental PHP checks are separate from canonical browser evidence.

The administrator-only [appliance page](appliance-operations.md) shows maintenance
blockers, signed local candidates, local backups and replay update attempts.
The appliance navigation link is hidden from non-administrators.
