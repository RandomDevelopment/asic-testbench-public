# MegaMiner bench testing

The timed bench supports plain Antminer S21 and S19j Pro miners that identify themselves as MegaMiner VNish through the miner API. Start shows the available installed firmware information on unsupported units. No firmware image is written.

## Set up the bench

1. In Settings, select the site and timezone, configure the reviewed miner network, and name the physical bench slots.
2. In Profiles, publish and select a version of the MegaMiner profile with three pool entries. End each worker template in `{{miner}}`. Bench substitutes the verified MAC in lowercase without separators. Use a `pool:name` secret reference for each pool password that differs from `x`.
3. Set up the CUPS queue `HP_DeskJet_2700` and configure its address in Printer settings as `ipp://CUPS_IP:631/printers/HP_DeskJet_2700`, replacing `CUPS_IP` with the literal IP address. Select the printer in Settings to override the default queue name. Where required, complete the [live IPP topology and credential setup](../development/printing.md#live-configuration-and-credentials).
4. Run the appliance or Compose services with Bench controls explicitly enabled. The packaged and development Compose definitions accept these values from the instance's private environment.

   | Variable | Value |
   | --- | --- |
   | `TESTBENCH_LIVE_ENABLED` | `true` for live reads |
   | `TESTBENCH_BENCH_ENABLED` | `true` to enable timed bench controls |
   | `VNISH_BENCH_NETWORK` | One dedicated private IPv4 CIDR. The agent independently checks this network on every request. |
   | `VNISH_BENCH_DENIED_NETWORKS` | Comma-separated CIDRs for the gateway, management, appliance and other excluded networks. |
   | `VNISH_BENCH_PASSWORD` | The unlock password for the dedicated bench miners. |
   | `VNISH_POOL_SECRETS` | A JSON object that maps configured `pool:name` references to their passwords. Omit when no references are used. |

   Keep VNish and pool credentials in the agent's environment. A change to the configuration takes effect when the affected services are recreated.

## Run and print

1. Plug the miner into its physical slot. Open Bench and enter the exact IPv4 address and slot. Confirm the target. Use **Read saved details** to recall the sticker and owner for a verified unit, or enter them from the chassis and work order. Change the duration if needed. The default is 30 minutes and the maximum is 24 hours. Leave **Keep mining after a completed test** unchecked for normal closeout.
2. Click **Start**. Bench verifies identity twice, at least 15 seconds apart, and allows up to three reads. The worker holds a fenced reservation for the MAC and slot. An identity conflict or conflicting reservation blocks the run. Bench reads back all three pools before mining, preserves other miscellaneous settings when setting `ignore_broken_sensors` on 1.3.3 and 1.3.6, and reauthenticates after applying any requested restart. Warm-up starts after resume. Bench checks that the running miner uses an active configured pool.
3. Bench requires five minutes of observed active hashing and two ready observations at least 60 seconds apart within 20 minutes of resume. It starts measurement from a fresh clock baseline and samples every 180 seconds, with a final reading at the requested end. PASS requires the full interval on the wall and miner clocks, three active boards, no critical fault, and at least 90% of the sticker rating at each measured reading. Chip indicators are informational. A generic resume timeout is blocked. A confirmed protection fault ends the test and requests an immediate stop.
4. Check the closeout message. Bench reads back the exact miner's stopped state and zero hashrate before reporting that mining stopped. An explicit leave-running request applies to a completed test without a protection fault. If Bench reports safety attention, check the unit physically and keep its slot assigned. After checking or stopping it physically, choose **Verify stopped state** to request another readback. Bench keeps active runs and unresolved stop checks in the list alongside the 20 most recent live runs.
5. Use **View report** or **Download text report** to get the retained sheet. **Print** requires a PASS or FAIL sheet, a serial, sticker rating and owner, and completed closeout. CUPS acceptance alone does not mark a job printed. Bench waits for a fresh IPP query that confirms completion of the original job.

Start another run for a retest. It has its own identity, warm-up, measurements, report and debug history.

## Evidence and validation

Bench indexes retained test sheets by MAC. The appliance debug export offers **Download run debug log** for the selected run. It streams the timestamped bench events and miner request/response metadata, independently of rolling service logs. The usual appliance archive remains available for system-wide diagnosis. The two exports omit unlock tokens, passwords, raw pool configuration and raw vendor log bodies. Review exports before sharing them.

The adapter fields are based on the checked-in OpenClaw procedure and the [ASIC.rs VNish API contract](https://github.com/256foundation/asic-rs/blob/557eb5efee00f829bd86aca7da657831b7878200/meta/vnish/v1.3.4/api-doc.json). They do not establish compatibility on a physical S21 or S19j Pro or on any particular MegaMiner build. Follow the [hardware-in-the-loop procedure](hardware-in-the-loop.md) for a physical miner and CUPS verification. The canonical local runner writes durations, results and cleanup records alongside its reports under `artifacts/testing/`, or under `CI_ARTIFACT_ROOT` when set.
