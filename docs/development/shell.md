# Operator shell

The bench route is the primary application landing area. Livewire 4.4.8 supplies its component and bundled Alpine runtime. Application pages require authentication. Inventory, workflows and profiles have their own components; the firmware catalog requires administrator access. Reports, printers, appliance status and administration remain placeholder pages. Firmware execution is limited to synthetic replay, and printer controls are not implemented.

The layout wraps navigation on narrow screens, marks the current page, provides a skip link, labels inputs, and renders validation errors and flash messages with accessible roles. Status labels name unknown, blocked, failed, active, and completed states. Status text does not depend on color.

Run `./scripts/testing/run.sh test --filter BenchShellTest` for rendering checks and `./scripts/testing/run.sh browser` for desktop and narrow-screen browser navigation. The browser uses Playwright 1.64.0 and its digest-pinned Node/browser image, with an npm lockfile. It accesses only the internal project web container. No host port is published. Browser failures retain traces and JUnit results in the run's artifact directory.
