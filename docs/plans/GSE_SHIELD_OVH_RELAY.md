# GSE Shield — OVH protected public network and routed relay

Status: Deferred / planning only (2026-12-07).
Owner: Frank. No implementation, purchases, infrastructure changes, live tests, or deployments are authorized by this entry. Obtain explicit approval before proceeding.

## Objective

Use OVHcloud's upstream DDoS mitigation to protect game servers hosted on existing low-cost infrastructure, including Wholesale Internet Proxmox in Kansas City and other hosting locations. Retain the existing compute capacity and use OVH as the public network ingress/egress provider. Legitimate players connect to OVH-owned public addresses and assigned game ports; game instances continue running on Linux or Windows VMs elsewhere.

## Architecture

Internet -> OVH upstream VAC / eligible Edge Network Firewall -> OVH VPS or dedicated Linux router with Additional IPs -> WireGuard routed tunnel -> Proxmox host or dedicated routing VM -> private game VM or routed public /32 on game VM. Return traffic for protected public addresses must traverse the same tunnel and OVH router. Preserve the original client IP for game administration, bans, queries and logs. Avoid source NAT of players. Prefer true L3 routing of additional IPs where provider support and source-address validation permit; otherwise evaluate symmetric DNAT with policy routing and no client-address masquerade. Do not bridge unrelated provider networks or assume an OVH IP can simply be attached to the Wholesale Internet physical NIC.

Use permanent ingress through OVH rather than DNS switching after attack detection. An existing origin IP remains attackable even after DNS changes; a saturated origin connection can also prevent tunnel traffic. BGP/BYOIP or provider-assisted rerouting is a separate future option requiring suitable address space and explicit provider cooperation.

## Design requirements

- Keep management, agent RPC, backups and emergency access isolated from public gameplay; restrict tunnel endpoints and management access. Use new/non-public origin addresses where feasible. Audit all paths for origin IP leaks including master-server advertisements, query responses, outbound game traffic, logs, DNS, IPv6 and legacy public addresses. Origin firewall must deny direct public game ingress and only allow authorized traffic from the tunnel. Firewalling a known origin cannot save its saturated upstream link.
- Support multiple relays by region and multiple agents/VMs per relay. Allow several game instances on one public IP via port allocation; dedicate additional IPs to agents or customers only when justified. Model public IP/port/protocol separately from internal destination and all reserved game/query/RCON/sidecar ports. Do not expose RCON or management ports unnecessarily. Prevent collisions, including overlapping ranges.
- Use Linux routing, WireGuard and nftables initially; XDP/eBPF only if benchmarks justify it. Evaluate native routing versus DNAT, provider vMAC/next-hop requirements, source validation, reverse path filtering, return policy routing, MTU/PMTUD, fragmentation, IPv6 and Windows/Linux support. Avoid changes to existing Proxmox management or bridges without out-of-band access and rollback.
- OVH automatic upstream mitigation is the primary volumetric defense. Edge Network Firewall rules and eligible GAME protocol filtering are optional provider capabilities; generic VPS protection is not the same as GAME dedicated protection. Rules may have limits and activation semantics, and stats may be IP-level rather than per-game. Confirm current product, region, Additional IP support, permitted tunneling/forwarding and IP pricing with OVH before ordering. Do not promise complete attack prevention.
- Relay capacity must cover aggregate legitimate traffic, tunnel overhead, CPU, packet rate, bandwidth and availability. A relay is a failure domain; plan regional routing, capacity thresholds, monitoring, recovery and optional failover. Avoid directing users to the unprotected origin automatically.

## GSE Panel integration (future)

Add an admin-managed Relays / Shield section with provider account, region, router, tunnel endpoint, protected IP pool, supported capabilities, health and capacity, mapped agents and public-to-internal allocations. Provide per-agent/location network modes: direct, protected relay, and native protected provider. Reuse current provisioning and port allocation logic; synchronize rules idempotently on create/update/delete, preserve existing allocations, validate port ownership and audit all changes. Publish the protected public address in storefront, connection info and server-browser registration. Keep credentials in the existing secret-management mechanism, with least privilege and no secrets in logs, source or documentation.

Provider adapter: read-only OVH VAC event/traffic and mitigation status first; then optional explicitly authorized firewall rule management and eligible GAME rules. Verify exact regional API schema, permission scopes, IP-level visibility, rule limits, expiry, throttling and rollback. Link attack telemetry to the public IP; only attribute it to an individual game if reliable destination-level evidence exists. Display upstream mitigation, tunnel health, traffic and attack history; distinguish verified protection from unavailable data. Separate provider telemetry from host firewall counters. Future adapters can support other providers, local nftables/XDP or authorized upstream FlowSpec if available.

## Phased future work (all deferred)

1. Inventory existing panel/agent port allocation, routing, firewall, IP assignment and Proxmox networking; confirm provider terms and relay region options. Compare direct OVH hosting vs remote compute and cost.
2. After approval, pilot one inexpensive protected OVH VPS and one Additional IP routed to one isolated Kansas City VM via WireGuard. Use standard Linux routing first; no custom packet proxy. Test with Urban Terror or another lightweight UDP game.
3. Validate inbound/outbound connectivity, real player IP, query and master listing, game sessions and admin paths; verify no direct origin gameplay exposure and no management lockout. Measure RTT/jitter/loss, MTU, CPU, packets/sec, throughput and baseline versus direct traffic. Confirm provider protection and API visibility via approved benign tests or provider-supported validation only; no unauthorized flood testing.
4. Evaluate multiple VMs/instances and mixed Windows/Linux, TCP/UDP and auxiliary ports. Test restart/reconnect, tunnel failure, allocation collisions, rule reconciliation, safe rollback and provider API outage. Set limits from measurements.
5. Add read-only provider telemetry and relay management to GSE Panel; then opt-in provisioning automation, firewall synchronization and dashboard. Use dry-run/monitor mode, atomic changes, bounded policy state and emergency bypass only for authorized administration.
6. Expand regional relays after cost/performance review; plan failover, redundancy, backup of routing configuration and migration of existing servers to protected addresses. Do not claim protection on unsupported locations.

## Planning cost assumptions (not a quote)

Earlier discussion used illustrative OVH US VPS pricing of $8.50/month for a 1 Gbps VPS and $2.40/month per additional IPv4, or $10.90/month for the one-IP pilot. Actual plan, bandwidth, address limits, pricing, availability and regional product/API eligibility must be rechecked. No purchase is authorized. Compare shared IP port allocation with dedicated IP per VM/customer; include bandwidth, tax, redundancy and operations costs.

## Acceptance gates before production

Provider confirms routed Additional IP forwarding/tunnel behavior and protection eligibility; symmetric routing preserves client IP; origin exposure audit passes; no disruption of Proxmox or agent management; game discovery and gameplay work; measured latency and capacity meet chosen targets; firewall policies cannot accidentally block required traffic or expose management; failure/rollback paths tested; per-IP telemetry is correctly labeled; cost reviewed and Frank explicitly approves deployment.

## References to verify during planning

- https://us.ovhcloud.com/vps/
- https://us.ovhcloud.com/network/additional-ip/
- https://docs.ovhcloud.com/en/guides/bare-metal-cloud/dedicated-servers/firewall-network
- https://developers.ca.ovhcloud.com/reference/network/ip-addresses/edge-network-firewall/
- https://developers.ca.ovhcloud.com/reference/network/ip-addresses/vac-ddos-protection/
- https://developers.ca.ovhcloud.com/reference/network/ip-addresses/game-ddos-protection/
- https://developers.eu.ovhcloud.com/reference/security/anti-ddos/observability/
- https://www.wireguard.com/

No application, agent, database, infrastructure or purchasing changes are part of this TODO.
