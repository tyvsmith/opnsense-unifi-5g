# Architecture

UniFi 5G WAN turns an already-provisioned LAN GRE connection into an OPNsense
WAN. The modem provides cellular connectivity. The plugin creates and maintains
the OPNsense configuration for that link. OPNsense selects the outbound WAN
using the administrator's gateway and firewall policy.

```mermaid
flowchart TB
    LAN["LAN clients"] --> Policy["OPNsense firewall rules and gateway selection"]
    Policy --> Wired["Wired WAN"]
    Policy --> GRE["Assigned GRE WAN · optional Source NAT"]
    Wired --> ISP["Wired ISP"]
    GRE <-->|"IPv4 and IPv6 inside GRE over the LAN"| Modem["UniFi 5G Max"]
    Modem --> Carrier["Cellular network"]
```

The traffic paths show a wired WAN and one verified 5G Max. The 5G link can be
primary or backup.

## Setup and ownership

1. **UniFi Network** provisions the modem for LAN GRE. Give the modem a stable,
   directly reachable LAN IPv4 address.
2. **Save** stages plugin settings. **Apply** uses native OPNsense configuration
   to create the GRE device, assign it as a WAN, and configure its gateways and
   monitoring targets. The default inner IPv4 pair is `100.127.125.129/31` on
   OPNsense and `100.127.125.128` on the modem.
3. **OPNsense** routes client traffic using its gateway settings, gateway groups,
   and firewall rules. LAN addressing and router advertisements are managed
   there as well. For IPv4, the usual Automatic or Hybrid Source NAT handles
   a single GRE WAN. The plugin can supply Source NAT in Manual mode when enabled.

The plugin can pause its WAN or repair missing objects from the last applied
settings. If deleting a native object also removed firewall rules or gateway
group entries, restore those references separately.

## IPv6 lease changes

```mermaid
flowchart TB
    Modem["Modem"] -->|"delegated /64 over GRE"| DHCP["OPNsense DHCPv6 client"]
    DHCP -->|"address on GRE"| Observer["Plugin lease observer"]
    Observer -->|"checks probe source"| Monitor["Native gateway monitor"]
    Observer -->|"publishes current address"| Table["PF table for IPv6 Source NAT"]
```

With IPv6 enabled, OPNsense's DHCPv6 client requests a delegated `/64` over
GRE and assigns an address from that prefix to the GRE interface. The modem
must provide usable prefix delegation. IPv4-only setups skip this step.

When the prefix changes, the lease observer selects the usable address and
checks that `dpinger` sends probes from it. The public monitoring target stays
the same. The observer then publishes that address to a PF table. With
plugin-managed IPv6 Source NAT enabled in Hybrid or Manual mode, the firewall
uses that table as the translation target for forwarded traffic. The observer
withdraws the old target when the lease disappears.

A router-originated probe verifies the WAN path. A LAN-client test also
exercises forwarding, gateway policy, and Source NAT.

## Advanced setup

- **Monitor targets**. Automatic mode picks a public target for each gateway.
  If you override a target, give each gateway a dedicated address.
- **GRE IPv4 addresses**. Use **Manual Override** only if the modem requires a
  different pair. Enter both addresses in the same /31.
- **Two modems (experimental)**. Enable **Allow multiple UniFi 5G devices** in
  **General configuration** advanced mode. Give each modem a distinct LAN IPv4
  address and leave Source NAT enabled. When the tunnels share an IPv4 next hop,
  use a gateway group for LAN failover and outbound policy rules if the firewall
  itself must switch between the modems. Tested with simulated GRE peers.
- **Pause a device**. Clear **Enabled** and click **Apply**.

[Setup and compatibility](../README.md) · [Build and development](development.md)
