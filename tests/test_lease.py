import importlib.machinery
import importlib.util
import unittest
from pathlib import Path
import tempfile
from unittest.mock import Mock, patch

path = Path(__file__).resolve().parents[1] / "src/libexec/u5g-wan/lease-event"
loader = importlib.machinery.SourceFileLoader("lease", str(path))
spec = importlib.util.spec_from_loader("lease", loader)
lease = importlib.util.module_from_spec(spec)
loader.exec_module(lease)


class MonitorRouteTests(unittest.TestCase):
    monitor = {"target": "198.18.1.2", "device": "gre1"}

    def test_accepts_only_the_interface_route(self):
        command = Mock(return_value="interface: gre1\n flags: <UP,HOST,STATIC>")
        lease.pin_monitor(self.monitor, command)
        self.assertEqual(command.call_count, 1)
        command.return_value = "interface: gre0\n flags: <UP,GATEWAY,HOST,STATIC>"
        with self.assertRaisesRegex(RuntimeError, "already has a host route"):
            lease.pin_monitor(self.monitor, command)

    def test_restores_a_missing_route(self):
        command = Mock(side_effect=["interface: vtnet0\n flags: <UP,GATEWAY,STATIC>", ""])
        lease.pin_monitor(self.monitor, command)
        command.assert_called_with("/sbin/route", "-n", "add", "-host", "-inet", "198.18.1.2", "-iface", "gre1")

    def test_ipv4_only_runtime_has_no_leases(self):
        with tempfile.TemporaryDirectory() as directory:
            settings = Path(directory) / "settings.json"
            settings.write_text('{"leases":[],"monitors":[]}')
            with patch.object(lease, "SETTINGS", settings):
                self.assertEqual(lease.load_settings()["leases"], {})


class NativeLeaseTests(unittest.TestCase):
    settings = {"device": "gre0", "alias": "LEASE", "gateway": "GRE6"}
    iaid = 1430214449
    address = "2001:4860:1::553f:5731"

    def test_selects_only_the_delegated_address(self):
        output = f"""
    inet6 fd70:: prefixlen 127
    inet6 2001:4860:1::2 prefixlen 128 pltime 290 vltime 300
    inet6 2001:4860:1::3 prefixlen 64 pltime 290 vltime 300
    inet6 2001:4860:2::553f:5731 prefixlen 64 tentative pltime 290 vltime 300
    inet6 2001:4860:3::553f:5731 prefixlen 64 deprecated pltime 0 vltime 60
    inet6 2001:4860:4::553f:5731 prefixlen 64 pltime 0 vltime 0
    inet6 {self.address} prefixlen 64 pltime 290 vltime 300
"""
        self.assertEqual(lease.active_address(output, self.iaid), self.address)
        self.assertIsNone(lease.active_address(output.replace(self.address, "fd70::553f:5731"), self.iaid))
        self.assertIsNone(lease.active_address(output, self.iaid + 1))

    def test_uses_the_fresher_delegation_when_prefixes_overlap(self):
        old = "inet6 2001:4860:2::553f:5731 prefixlen 64 pltime 80 vltime 80"
        new = f"inet6 {self.address} prefixlen 64 pltime 300 vltime 300"
        self.assertEqual(lease.active_address(f"{old}\n{new}", self.iaid), self.address)
        self.assertEqual(lease.active_address(f"{new}\n{old}", self.iaid), self.address)

    def test_parent_reconfigure_repairs_ipv6_without_reloading_dhcp(self):
        disabled = f"inet6 {self.address} prefixlen 64 tentative pltime 290 vltime 300\nnd6 options=2b<IFDISABLED,AUTO_LINKLOCAL>"
        usable = f"inet6 {self.address} prefixlen 64 pltime 290 vltime 300\nnd6 options=23<ACCEPT_RTADV,AUTO_LINKLOCAL>"
        command = Mock(side_effect=[disabled, "", usable])

        self.assertIsNone(lease.poll_address("gre0", self.iaid, command))
        self.assertEqual(lease.poll_address("gre0", self.iaid, command), self.address)
        self.assertEqual([call.args for call in command.call_args_list], [
            ("/sbin/ifconfig", "-L", "gre0"),
            ("/sbin/ifconfig", "gre0", "inet6", "-ifdisabled", "auto_linklocal"),
            ("/sbin/ifconfig", "-L", "gre0"),
        ])

    def test_restore_router_after_native_interface_reset(self):
        command = Mock(side_effect=["", "", "fe80::5efe:c0a8:a1e"])
        self.assertTrue(lease.restore_router("gre0", "fe80::5efe:c0a8:a1e", command))
        self.assertFalse(lease.restore_router("gre0", "fe80::5efe:c0a8:a1e", command))
        self.assertEqual([call.args for call in command.call_args_list], [
            (lease.IFCTL, "-6ri", "gre0"),
            (lease.IFCTL, "-6rdi", "gre0", "-a", "fe80::5efe:c0a8:a1e"),
            (lease.IFCTL, "-6ri", "gre0"),
        ])

    def test_unchanged_address_does_not_reload_anything(self):
        command = Mock(return_value=self.address)
        with patch.object(lease, "monitor_source", return_value=self.address):
            lease.sync(self.settings, self.address, command)
        command.assert_called_once_with(lease.PF, "-t", "LEASE", "-T", "show")

    def test_address_loss_withdraws_alias_and_stops_only_gre_monitor(self):
        command = Mock(side_effect=[self.address, "", "", "OK"])
        with patch.object(lease, "monitor_source", return_value=self.address):
            lease.sync(self.settings, None, command)
        self.assertEqual([call.args for call in command.call_args_list], [
            (lease.PF, "-t", "LEASE", "-T", "show"),
            (lease.PF, "-t", "LEASE", "-T", "flush"),
            (lease.PLUGIN, "-s", "dpinger", "stop", "GRE6"),
            (lease.CONFIG, "u5gwan", "refresh", "GRE6"),
        ])

    def test_lease_expiry_flushes_nat_and_lets_the_native_monitor_signal_loss(self):
        command = Mock(side_effect=[self.address, self.address, "", ""])
        retry = lease.MonitorRetry()
        with patch.object(lease, "monitor_source", return_value=self.address):
            for _ in range(3):
                lease.sync(self.settings, None, command, retry)
        self.assertEqual([call.args[-1] for call in command.call_args_list],
                         ["show", "show", "flush", "show"])

    def test_replacement_withdraws_old_alias_and_checks_the_new_monitor(self):
        command = Mock(side_effect=[self.address, "", ""])
        with patch.object(lease, "monitor_source", return_value=self.address):
            lease.sync(self.settings, "2001:4860:1::2", command)
        self.assertEqual([call.args[-1] for call in command.call_args_list], ["show", "flush", "GRE6"])
        self.assertEqual(command.call_args.args, (lease.PLUGIN, "-s", "dpinger", "restart", "GRE6"))

    def test_brief_monitor_restart_preserves_the_alias(self):
        command = Mock(return_value=self.address)
        retry = lease.MonitorRetry()
        with patch.object(lease, "monitor_source", side_effect=[None, self.address]):
            lease.sync(self.settings, self.address, command, retry)
            lease.sync(self.settings, self.address, command, retry)
        self.assertEqual([call.args[-1] for call in command.call_args_list], ["show", "show"])

    def test_monitor_restart_waits_for_two_polls_and_backs_off(self):
        command = Mock(return_value="")
        clock = Mock(side_effect=[10, 12, 40])
        retry = lease.MonitorRetry(clock)
        with patch.object(lease, "monitor_source", return_value=None):
            for _ in range(4):
                lease.sync(self.settings, self.address, command, retry)
        operations = [call.args[-1] for call in command.call_args_list]
        self.assertEqual(operations, ["show", "show", "GRE6", "show", "show", "GRE6"])

    def test_publication_waits_for_monitor_and_policy(self):
        command = Mock(side_effect=["", '{"GRE6":{"loss":"0.0 %"}}', "OK", ""])
        with patch.object(lease, "monitor_source", return_value=self.address):
            lease.sync(self.settings, self.address, command)
        self.assertEqual(command.call_args_list[-2].args, (lease.CONFIG, "u5gwan", "refresh", "GRE6"))
        self.assertEqual(command.call_args.args, (lease.PF, "-t", "LEASE", "-T", "replace", self.address))
