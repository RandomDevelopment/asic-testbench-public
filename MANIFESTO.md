# ASIC Testbench Manifesto

ASIC Testbench exists to make physical ASIC testing repeatable, inspectable, and difficult to perform incorrectly.

## Principles

1. Inspect first. Mutate second.
2. Miner identity comes from verified hardware and firmware evidence, not an IP address.
3. Sticker rating, owner, and hardware identity are separate facts.
4. Never infer sticker rating from observed hashrate.
5. Never infer ownership from pools, firmware, or network location.
6. Only one workflow may control a miner or physical test slot at a time.
7. Firmware transitions must use explicit source and destination drivers.
8. Every destructive or disruptive stage requires post-operation verification.
9. Test progress must survive application, container, and host restarts.
10. Reports must be deterministic and backed by preserved evidence.
11. Previous reports remain immutable when a miner is retested.
12. Printing is not complete until the printer reports completion.
13. A terminal workflow pauses the miner and verifies its stopped state.
14. Vendor tools are adapters, not the source of truth.
15. The easy appliance and advanced container distributions run the same application release.
