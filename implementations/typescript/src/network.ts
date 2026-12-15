/** Literal IP and CIDR validation; never interpret legacy numeric IPv4 shortcuts. */
import { isIP } from "node:net";
import ipaddr from "ipaddr.js";
import { ProtocolError } from "./protocol.js";

export function validateCidr(value: string): void {
  const [ip, prefix, extra] = value.split("/");
  const family = isIP(ip);
  if (
    !family ||
    extra !== undefined ||
    (prefix !== undefined &&
      (!/^\d+$/.test(prefix) || Number(prefix) > (family === 4 ? 32 : 128)))
  )
    throw new ProtocolError();
}
export function inNetwork(address: string, range: string): boolean {
  try {
    if (!isIP(address)) return false;
    validateCidr(range);
    const ip = ipaddr.process(address);
    const [network, bits] = ipaddr.parseCIDR(
      range.includes("/")
        ? range
        : range + (isIP(range) === 4 ? "/32" : "/128"),
    );
    if (ip.kind() !== network.kind()) return false;
    return ip.match(network, bits);
  } catch {
    return false;
  }
}
const special = [
  "0.0.0.0/8",
  "100.64.0.0/10",
  "127.0.0.0/8",
  "169.254.0.0/16",
  "192.0.0.0/24",
  "192.0.2.0/24",
  "192.88.99.0/24",
  "198.18.0.0/15",
  "198.51.100.0/24",
  "203.0.113.0/24",
  "224.0.0.0/4",
  "240.0.0.0/4",
  "::/96",
  "::ffff:0:0/96",
  "64:ff9b::/96",
  "64:ff9b:1::/48",
  "100::/64",
  "2001::/23",
  "2001:db8::/32",
  "2002::/16",
  "fc00::/7",
  "fe80::/10",
  "ff00::/8",
];
export function publicAddress(address: string): boolean {
  if (!isIP(address)) return false;
  const ip = ipaddr.parse(address);
  if (ip.kind() === "ipv6" && (ip as ipaddr.IPv6).isIPv4MappedAddress())
    return false;
  return (
    ip.range() === "unicast" &&
    !special.some((range) => inNetwork(address, range)) &&
    (ip.kind() === "ipv4" || inNetwork(address, "2000::/3"))
  );
}
