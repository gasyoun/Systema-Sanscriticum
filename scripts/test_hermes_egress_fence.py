#!/usr/bin/env python3
"""Hermetic tests: agent-egress fence + hermes.service proxy alignment guards.

    python3 -m unittest scripts/test_hermes_egress_fence.py -v

No network, no root, no systemd. Everything is asserted against repo files:
manifest rows, templates, scripts/server_guards.conf values, the apply
script's wiring, and the frozen live-ruleset snapshot the declarative fence
was mechanically generated from. The live byte-parity proof (nft -s list
before/after a fence-unit restart) is a separate server-side receipt; this
suite pins that the DECLARATIVE artifacts cannot silently drift from the
frozen snapshot or lose the fail-closed shape.
"""

import os
import re
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
GUARDS = os.path.join(HERE, "server_guards")
CONF = os.path.join(HERE, "server_guards.conf")
MANIFEST = os.path.join(GUARDS, "manifest.psv")
APPLY = os.path.join(HERE, "server_guards_apply.sh")
SNAPSHOT = os.path.join(GUARDS, "nftables", "snapshots", "nft-ruleset-20261226T1953Z.nft")
FENCE = os.path.join(GUARDS, "nftables", "agent_egress.nft")
FENCE_DEST = "/etc/nftables.d/agent_egress.nft"
UNIT = os.path.join(GUARDS, "systemd", "hermes-agent-egress-fence.service")
DROPIN = os.path.join(GUARDS, "systemd", "hermes.service.d", "proxy.conf")
DROPIN_DEST = "/etc/systemd/system/hermes.service.d/proxy.conf"
UNIT_DEST = "/etc/systemd/system/hermes-agent-egress-fence.service"

# 16-12-2026 egress fix: NO_PROXY loopback-only, согласованный с
# /home/hermes/.hermes/.env (там тот же список после утреннего фикса).
LOOPBACK_NO_PROXY = "localhost,127.0.0.1,::1"
ALLOW4 = {
    "47.245.163.4",
    "91.105.192.0/23",
    "91.108.0.0/16",
    "95.161.64.0/20",
    # 21-12-2026 (MG chat): github.com git SSH/HTTPS + системный PVE-резолвер —
    # read-only маршрут hermes к приватной gasyoun/Uprava через deploy-ключ.
    "140.82.112.0/20",
    "149.154.160.0/20",
    "193.232.158.1",
    "193.232.229.92",
}


def read(path):
    with open(path, encoding="utf-8") as fh:
        return fh.read()


def conf_values():
    values = {}
    for line in read(CONF).splitlines():
        line = line.rstrip("\r")
        if not line or line.startswith("#") or line[:1].isspace():
            continue
        if "=" not in line:
            continue
        key, _, val = line.partition("=")
        if len(val) >= 2 and val[0] == '"' and val[-1] == '"':
            val = val[1:-1]
        values[key] = val
    return values


def manifest_rows():
    rows = []
    for line in read(MANIFEST).splitlines():
        line = line.rstrip("\r")
        if not line or line.startswith("#"):
            continue
        rows.append(tuple(line.split("|")))
    return rows


def render(text, values):
    for key, val in values.items():
        text = text.replace("@@%s@@" % key, val)
    return text


def norm(text):
    """Whitespace-insensitive token stream: rules must match as token sequences."""
    out = []
    for line in text.splitlines():
        line = line.strip()
        if line:
            out.append(re.sub(r"\s+", " ", line))
    return out


def snapshot_agent_egress_stateless():
    """agent_egress table from the frozen live snapshot, counter state stripped."""
    src = read(SNAPSHOT)
    start = src.index("table inet agent_egress {")
    depth = 0
    i = start
    while True:
        if src[i] == "{":
            depth += 1
        elif src[i] == "}":
            depth -= 1
            if depth == 0:
                break
        i += 1
    block = src[start : i + 1]
    block = re.sub(r"counter packets \d+ bytes \d+", "counter", block)
    return block


def fence_rule_body():
    """Managed fence file minus shebang, comments and plumbing lines."""
    lines = []
    for line in read(FENCE).splitlines():
        stripped = line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        if stripped in ("#!/usr/sbin/nft -f", "table inet agent_egress", "delete table inet agent_egress"):
            continue
        lines.append(line)
    return "\n".join(lines)


class ConfTest(unittest.TestCase):
    def test_proxy_values_present_and_loopback_only(self):
        values = conf_values()
        self.assertRegex(values["HERMES_PROXY_URL"], r"^http://127\.0\.0\.1:\d+$")
        no_proxy = values["HERMES_NO_PROXY"]
        self.assertEqual(no_proxy, LOOPBACK_NO_PROXY)
        # Регрессия 16-12-2026: имя внешнего хоста в NO_PROXY = обход прокси,
        # а DNS-egress агентным uid закрыт фенсом — lanes падают. Никогда не
        # возвращать сюда домены: NO_PROXY только loopback.
        for token in no_proxy.split(","):
            self.assertIn(token, {"localhost", "127.0.0.1", "::1"})

    def test_required_keys_declared_in_apply(self):
        apply_src = read(APPLY)
        self.assertRegex(apply_src, r"HERMES_PROXY_URL\s+HERMES_NO_PROXY")

    def test_fence_unit_in_required_active_units(self):
        values = conf_values()
        units = values["REQUIRED_ACTIVE_UNITS"].split(",")
        self.assertIn("hermes-agent-egress-fence.service", units)


class ManifestTest(unittest.TestCase):
    def test_three_critical_rows(self):
        by_dest = {row[1]: row for row in manifest_rows()}
        for tpl, dest, mode, sev in [
            ("nftables/agent_egress.nft", FENCE_DEST, "644", "critical"),
            ("systemd/hermes-agent-egress-fence.service", UNIT_DEST, "644", "critical"),
            ("systemd/hermes.service.d/proxy.conf", DROPIN_DEST, "644", "critical"),
        ]:
            row = by_dest.get(dest)
            self.assertIsNotNone(row, "нет строки манифеста для %s" % dest)
            self.assertEqual(row[0], tpl)
            self.assertEqual(row[2], mode)
            self.assertEqual(row[3], sev)


class DropinTest(unittest.TestCase):
    def test_rendered_dropin_pins_conf_values(self):
        values = conf_values()
        body = render(read(DROPIN), values)
        self.assertIn("Environment=HTTP_PROXY=%s" % values["HERMES_PROXY_URL"], body)
        self.assertIn("Environment=HTTPS_PROXY=%s" % values["HERMES_PROXY_URL"], body)
        self.assertIn("Environment=NO_PROXY=%s" % values["HERMES_NO_PROXY"], body)
        self.assertNotRegex(body, r"@@[A-Z0-9_]+@@")


class FenceByteFidelityTest(unittest.TestCase):
    def test_fence_matches_frozen_snapshot_statelessly(self):
        self.assertEqual(
            norm(snapshot_agent_egress_stateless()),
            norm(fence_rule_body()),
            "канонический фенс разошёлся с замороженным живым снимком",
        )

    def test_snapshot_exists_and_holds_the_fence(self):
        src = read(SNAPSHOT)
        self.assertIn("table inet agent_egress", src)
        self.assertIn("meta skuid { 1002, 1007, 1009 } jump agent_out", src)


class FenceSemanticsTest(unittest.TestCase):
    def test_fail_closed_shape_is_intact(self):
        body = read(FENCE)
        self.assertIn("meta skuid { 1002, 1007, 1009 } jump agent_out", body)
        # Последнее действующее правило agent_out — drop (порядок не менять).
        chain_start = body.index("chain agent_out {")
        chain_body = body[chain_start:]
        effective = [
            norm(line)[0]
            for line in chain_body.splitlines()[1:]
            if line.strip() and line.strip() not in ("}", "chain agent_out {")
        ]
        self.assertEqual(effective[-1], "counter drop")
        self.assertIn('oifname "lo" accept', body)
        self.assertIn('oifname "tailscale0" accept', body)
        self.assertIn("ip daddr 192.168.200.0/24 accept", body)
        self.assertIn("ip daddr @allow4 accept", body)
        self.assertIn('log prefix "nft-agent-egress-deny: "', body)
        self.assertIn("limit rate 10/second burst 5 packets", body)

    def test_allow4_matches_snapshot(self):
        block = snapshot_agent_egress_stateless()
        elements = re.search(r"elements = \{(.*?)\}", block, re.DOTALL).group(1)
        found = set(re.findall(r"(\d+\.\d+\.\d+\.\d+(?:/\d+)?)", elements))
        self.assertEqual(found, ALLOW4)

    def test_idempotent_plumbing_present(self):
        raw = read(FENCE)
        self.assertTrue(raw.startswith("#!/usr/sbin/nft -f"))
        first_body = raw.index("table inet agent_egress {")
        prelude = raw[:first_body]
        self.assertIn("table inet agent_egress\n", prelude)
        self.assertIn("delete table inet agent_egress\n", prelude)
        self.assertLess(prelude.index("table inet agent_egress\n"), prelude.index("delete table inet agent_egress\n"))


class FenceUnitTest(unittest.TestCase):
    def test_unit_orders_fence_before_agents(self):
        src = read(UNIT)
        self.assertIn("Type=oneshot", src)
        self.assertIn("ExecStart=/usr/sbin/nft -f %s" % FENCE_DEST, src)
        self.assertIn("RemainAfterExit=yes", src)
        self.assertIn("Before=hermes.service openclaw.service", src)
        self.assertIn("After=systemd-modules-load.service nftables.service", src)
        self.assertIn("WantedBy=multi-user.target", src)
        self.assertNotIn("ExecStop", src)

    def test_unit_never_touches_the_gateway(self):
        src = read(UNIT)
        self.assertNotRegex(src, r"hermes\.service[^\n]*restart|restart[^\n]*hermes\.service")


class ApplyWiringTest(unittest.TestCase):
    def test_apply_installs_nftables_package_check(self):
        src = read(APPLY)
        self.assertIn("command -v nft", src)
        self.assertIn("MISSING_PKGS+=(nftables)", src)

    def test_apply_enables_and_restarts_fence_unit_only(self):
        src = read(APPLY)
        self.assertIn("systemctl enable --now hermes-agent-egress-fence.service", src)
        self.assertIn("systemctl restart hermes-agent-egress-fence.service", src)

    def test_apply_never_restarts_the_gateway(self):
        src = read(APPLY)
        # Только СОБСТВЕННЫЕ вызовы systemctl: совет человеку внутри warn-"..."
        # (one-liner для human-timed рестарта) — не нарушение, он не исполняется.
        self.assertIsNone(
            re.search(r"^systemctl\s+(?:restart|try-restart)\s+hermes\.service\b", src, re.MULTILINE),
            "server_guards_apply.sh не имеет права рестартовать hermes.service",
        )

    def test_apply_warns_about_deferred_proxy_env(self):
        src = read(APPLY)
        self.assertIn("touched 'hermes.service.d/proxy.conf'", src)


if __name__ == "__main__":
    unittest.main()
