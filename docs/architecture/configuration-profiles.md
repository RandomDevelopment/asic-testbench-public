# Configuration Profiles

ASIC Testbench is one multi-purpose application. Profiles select defaults and policy without creating separate product forks.

## Initial Profiles

### MegaMiner

The primary profile for MegaMiner's incoming, repair, resale, and customer workflows. It may define:

- MegaMiner branding.
- Approved MegaMiner VNish firmware catalog.
- Firmware transition preferences.
- Pool templates and worker naming.
- Firmware-specific settings.
- Default test profiles and pass criteria.
- Customer-facing and internal report formats.
- Print and final-pause defaults.

### Random Development

An alternate organization profile using the same inventory, firmware, workflow, evidence, reporting, and appliance systems.

### Generic or Custom

An operator-defined profile that can select supported firmware, pools, settings, worker naming, test criteria, reporting, and terminal behavior.

## Firmware Selection

Profiles can expose MegaMiner VNish, other VNish distributions, Braiins OS, LuxOS, stock firmware, and compatible user-supplied firmware.

Selecting a firmware does not bypass driver compatibility or exact-target safeguards. Unsupported transitions block only the requested operation.

## Customer Installation Links

A MegaMiner customer link may preselect:

- The MegaMiner profile.
- A release channel.
- A supported firmware catalog.
- Non-secret defaults.
- A group or batch onboarding workflow.

A link must not contain pool passwords, reusable firmware-download credentials, customer records, or other secrets.

## Secrets and Customer Data

Profiles committed to the project contain only non-secret defaults. Pool credentials, private download tokens, API keys, and customer records are supplied during setup or through an approved secret store.
