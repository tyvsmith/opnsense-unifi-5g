import importlib.machinery
import importlib.util
import ipaddress
import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

path = Path(__file__).resolve().parents[1] / "rootfs/usr/local/libexec/u5g-wan/lease-event"
loader = importlib.machinery.SourceFileLoader("lease", str(path))
spec = importlib.util.spec_from_loader("lease", loader)
lease = importlib.util.module_from_spec(spec)
loader.exec_module(lease)


class LeaseEventTests(unittest.TestCase):
    settings = {"gateway": "WAN_GRE_IPV6", "device": "gre0", "alias": "U5G_WAN6_LEASE"}

    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.state = Path(folder.name) / "address"

    def apply(self, reason, address, command, device="gre0", settings=None):
        entry = lease.PrefixLease(ipaddress.IPv6Address(address), 150, 300) if address else None
        lease.apply(settings or self.settings, reason, device, entry, self.state, command, lambda _: None)

    def test_renewal_of_same_address_does_not_restart_dpinger(self):
        address = "2001:4860:1::1"
        command = Mock(return_value=address)
        with patch.object(lease, "monitor_source", return_value=ipaddress.IPv6Address(address)):
            self.apply("RENEW6", address, command)
        calls = [call.args for call in command.call_args_list]
        self.assertEqual([call[0] for call in calls], [lease.PF, lease.IFCONFIG])
        self.assertIn("pltime", calls[1])

    def test_loss_stops_only_the_cellular_monitor_and_refreshes_routing(self):
        command = Mock(return_value="OK")
        self.apply("EXPIRE6", None, command)
        calls = [call.args for call in command.call_args_list]
        self.assertEqual(calls, [
            (lease.PF, "-t", "U5G_WAN6_LEASE", "-T", "flush"),
            (lease.PLUGIN, "-s", "dpinger", "stop", "WAN_GRE_IPV6"),
            (lease.CONFIG, "u5gwan", "refresh", "WAN_GRE_IPV6"),
        ])

    def test_failed_monitor_restart_leaves_translation_withdrawn(self):
        table = ["2001:4860:1::1"]
        def run(*args):
            if args[-1] == "show":
                return " ".join(table)
            if args[-1] == "flush":
                table.clear()
            if "replace" in args:
                table[:] = [args[-1]]
            if "restart" in args:
                raise subprocess.CalledProcessError(1, args)
            return ""

        with patch.object(lease, "monitor_source", return_value=None):
            with self.assertRaises(subprocess.CalledProcessError):
                self.apply("BOUND6", "2001:4860:2::1", run)
        self.assertEqual(table, [])

    def test_failed_route_apply_is_retried_without_restarting_a_bound_monitor(self):
        address = "2001:4860:2::1"
        table = []
        restarts = []
        failures = 3
        def run(*args):
            nonlocal failures
            if args[-1] == "show":
                return " ".join(table)
            if args[-1] == "status":
                return '{"WAN_GRE_IPV6": {"loss": "0.0 %"}}'
            if "refresh" in args:
                if failures:
                    failures -= 1
                    raise subprocess.CalledProcessError(1, args)
                return "OK"
            if "restart" in args:
                restarts.append(args[-1])
            if "replace" in args:
                table[:] = [args[-1]]
            return ""

        with patch.object(lease, "monitor_source", return_value=ipaddress.IPv6Address(address)):
            with self.assertRaises(subprocess.CalledProcessError):
                self.apply("BOUND6", address, run)
            self.assertEqual(table, [])
            self.apply("RENEW6", address, run)
        self.assertEqual(table, [address])
        self.assertEqual(restarts, [])

    def test_configd_text_error_prevents_translation_publish(self):
        address = "2001:4860:2::1"
        command = Mock(side_effect=["", "", '{"WAN_GRE_IPV6": {"loss": "0.0 %"}}', "Error (1)", "Error (1)", "Error (1)"])
        with patch.object(lease, "monitor_source", return_value=ipaddress.IPv6Address(address)):
            with self.assertRaises(RuntimeError):
                self.apply("RENEW6", address, command)
        self.assertFalse(any("replace" in call.args for call in command.call_args_list))

    def test_failed_address_removal_keeps_cleanup_intent(self):
        self.state.write_text("2001:4860:1::2")
        def run(*args):
            if args[-1] == "delete":
                raise subprocess.CalledProcessError(1, args)
            if args[-1] == "-l":
                return "gre0"
            return "inet6 2001:4860:1::2 prefixlen 128"

        with self.assertRaises(subprocess.CalledProcessError):
            lease.configure_address("gre0", None, self.state, run)
        self.assertEqual(self.state.read_text(), "2001:4860:1::2")

    def test_removed_interface_clears_owned_address_state(self):
        self.state.write_text("2001:4860:1::2")
        command = Mock(side_effect=[subprocess.CalledProcessError(1, ["ifconfig"]), "lo0"])
        lease.configure_address("gre0", None, self.state, command)
        self.assertFalse(self.state.exists())

    def test_transient_policy_failure_retries_before_publishing(self):
        address = "2001:4860:2::1"
        failed = subprocess.CalledProcessError(1, ["configctl"])
        command = Mock(side_effect=["", "", '{"WAN_GRE_IPV6": {"loss": "0.0 %"}}', failed, "OK", ""])
        with patch.object(lease, "monitor_source", return_value=ipaddress.IPv6Address(address)):
            self.apply("RENEW6", address, command)
        calls = [call.args for call in command.call_args_list]
        self.assertEqual([call[-2] for call in calls[-3:]], ["refresh", "refresh", "replace"])

    def test_incomplete_prefix_offer_is_ignored(self):
        environment = {"new_dhcp6_ia_pd1_prefix1": "2001:4860:1::"}
        self.assertIsNone(lease.delegated_lease(environment, b"persistent-client-id"))

    def test_other_interface_is_ignored(self):
        command = Mock()
        self.apply("BOUND6", "2001:4860:1::1", command, device="vtnet1")
        command.assert_not_called()

    def test_queued_renewal_after_disable_is_ignored(self):
        command = Mock()
        self.apply("RENEW6", "2001:4860:1::1", command, settings={**self.settings, "enabled": False})
        command.assert_not_called()

    def test_invalid_address_withdraws_translation(self):
        command = Mock(return_value="OK")
        self.apply("BOUND6", "fe80::1", command)
        commands = [call.args[-1] for call in command.call_args_list]
        self.assertIn("flush", commands)
        self.assertFalse(self.state.exists())

    def test_new_lease_is_published_only_after_monitor_samples_and_policy_refresh(self):
        address = "2001:4860:2::1"
        command = Mock(side_effect=[
            "", "", "", '{"WAN_GRE_IPV6": {"status": "delay", "loss": "0.0 %"}}', "OK", "",
        ])
        with patch.object(lease, "monitor_source", side_effect=[None, ipaddress.IPv6Address(address)]):
            self.apply("REBIND6", address, command)
        calls = [call.args for call in command.call_args_list]
        self.assertEqual(calls[2], (lease.PLUGIN, "-s", "dpinger", "restart", "WAN_GRE_IPV6"))
        self.assertEqual(calls[4], (lease.CONFIG, "u5gwan", "refresh", "WAN_GRE_IPV6"))
        self.assertEqual(calls[5][-2:], ("replace", address))

    def test_monitor_rebind_retries_when_the_address_was_tentative(self):
        address = "2001:4860:2::1"
        command = Mock(side_effect=[
            "", "", "", "", '{"WAN_GRE_IPV6": {"loss": "0.0 %"}}', "OK", "",
        ])
        source = ipaddress.IPv6Address(address)
        with patch.object(lease, "monitor_source", side_effect=[None, None, None, source]):
            self.apply("BOUND6", address, command)
        calls = [call.args for call in command.call_args_list]
        self.assertEqual(sum("restart" in call for call in calls), 2)
        self.assertEqual(calls[-1][-2:], ("replace", address))

    def test_uses_a_distinct_address_from_the_delegated_prefix(self):
        environment = {
            "new_dhcp6_ia_na1_ia_addr1": "2001:4860:1::1",
            "new_dhcp6_ia_na1_ia_addr1_pltime": "300",
            "new_dhcp6_ia_pd1_prefix1": "2001:4860:1::",
            "new_dhcp6_ia_pd1_prefix1_length": "64",
            "new_dhcp6_ia_pd1_prefix1_pltime": "150",
            "new_dhcp6_ia_pd1_prefix1_vltime": "300",
        }
        picked = lease.delegated_lease(environment, b"persistent-client-id")
        self.assertTrue(str(picked.address).startswith("2001:4860:1:"))
        self.assertNotEqual(str(picked.address), environment["new_dhcp6_ia_na1_ia_addr1"])
        self.assertEqual((picked.preferred, picked.valid), (150, 300))
        self.assertEqual(picked, lease.delegated_lease(environment, b"persistent-client-id"))
        environment["new_dhcp6_ia_pd1_prefix1_pltime"] = "0"
        self.assertIsNone(lease.delegated_lease(environment, b"persistent-client-id"))

    def test_only_owns_the_derived_public_address(self):
        with tempfile.TemporaryDirectory() as folder:
            state = Path(folder) / "address"
            command = Mock()
            first = lease.PrefixLease(ipaddress.IPv6Address("2001:4860:1::2"), 150, 300)
            replacement = lease.PrefixLease(ipaddress.IPv6Address("2001:4860:2::2"), 150, 300)
            lease.configure_address("gre0", first, state, command)
            lease.configure_address("gre0", replacement, state, command)
            self.assertEqual(state.read_text(), "2001:4860:2::2")
            self.assertEqual(command.call_args_list[-2].args, (lease.IFCONFIG, "gre0", "inet6", "2001:4860:1::2", "delete"))
            lease.configure_address("gre0", None, state, command)
            self.assertFalse(state.exists())
            self.assertEqual(command.call_args.args, (lease.IFCONFIG, "gre0", "inet6", "2001:4860:2::2", "delete"))
