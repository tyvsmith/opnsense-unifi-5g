import errno
import socket
import sys
import unittest


@unittest.skipUnless(sys.platform.startswith("freebsd"), "FreeBSD UDP delivery semantics")
class ScopedSocketTests(unittest.TestCase):
    def test_scoped_listener_gets_its_packets_and_rejects_duplicates_in_either_order(self):
        for scoped_first in (False, True):
            with self.subTest(scoped_first=scoped_first):
                with (
                    socket.socket(socket.AF_INET6, socket.SOCK_DGRAM) as wildcard,
                    socket.socket(socket.AF_INET6, socket.SOCK_DGRAM) as scoped,
                    socket.socket(socket.AF_INET6, socket.SOCK_DGRAM) as unpatched,
                    socket.socket(socket.AF_INET6, socket.SOCK_DGRAM) as duplicate,
                    socket.socket(socket.AF_INET6, socket.SOCK_DGRAM) as server,
                ):
                    wildcard.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEPORT, 1)
                    scoped.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
                    for client in (wildcard, scoped):
                        client.settimeout(2)
                    first, address = (scoped, "::1") if scoped_first else (wildcard, "::")
                    first.bind((address, 0))
                    port = first.getsockname()[1]
                    with self.assertRaises(OSError) as error:
                        unpatched.bind(("::1", port))
                    self.assertEqual(error.exception.errno, errno.EADDRINUSE)
                    second, address = (wildcard, "::") if scoped_first else (scoped, "::1")
                    second.bind((address, port))
                    duplicate.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEPORT, 1)
                    with self.assertRaises(OSError) as error:
                        duplicate.bind(("::1", port))
                    self.assertEqual(error.exception.errno, errno.EADDRINUSE)
                    server.sendto(b"scoped reply", ("::1", port))
                    self.assertEqual(scoped.recv(64), b"scoped reply")
                    scoped.close()
                    server.sendto(b"wildcard reply", ("::1", port))
                    self.assertEqual(wildcard.recv(64), b"wildcard reply")


if __name__ == "__main__":
    unittest.main()
