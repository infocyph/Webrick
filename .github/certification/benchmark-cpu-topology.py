#!/usr/bin/env python3
"""Choose disjoint *physical* CPU cores for load clients and benchmark servers."""

import os
import sys
from pathlib import Path


def split_cores(topology, single_client=False):
    """Separate physical roles where possible; isolate single-client scheduling on SMT."""
    groups = {}
    for cpu, core in topology.items():
        groups.setdefault(core, []).append(cpu)
    cores = sorted(groups)
    if len(cores) < 2:
        raise ValueError("CPU isolation requires at least two distinct physical cores")
    clients = sorted(groups[cores[-1]])
    if len(cores) >= 3:
        observers = sorted(groups[cores[-2]])
        servers = sorted(cpu for core in cores[:-2] for cpu in groups[core])
        quality = "three_dedicated_physical_core_roles"
    else:
        observers = clients[:]
        servers = sorted(groups[cores[0]])
        quality = "two_physical_cores_observer_shares_client"
        if single_client and len(clients) > 1:
            # c1/c5 use one wrk event loop. Avoid migrating it across siblings
            # or scheduling observer work on its logical CPU.
            observers = clients[1:]
            clients = clients[:1]
            quality = "two_physical_cores_separate_logical_client_observer"
    if not servers or not clients or not observers:
        raise ValueError("Missing benchmark CPU role")
    if set(servers) & set(clients) or set(servers) & set(observers):
        raise ValueError("Benchmark servers overlap another role's physical core")
    if len(cores) >= 3 and set(observers) & set(clients):
        raise ValueError("Independent observer and load roles overlap")
    return servers, clients, observers, quality


def live_topology():
    allowed = sorted(os.sched_getaffinity(0))
    if len(allowed) < 4:
        raise ValueError("Benchmark needs at least four schedulable logical CPUs")
    topology = {}
    for cpu in allowed:
        path = Path("/sys/devices/system/cpu") / f"cpu{cpu}" / "topology"
        package = int((path / "physical_package_id").read_text(encoding="ascii").strip())
        core = int((path / "core_id").read_text(encoding="ascii").strip())
        topology[cpu] = (package, core)
    return topology


def self_test():
    siblings = {0: (0, 0), 1: (0, 1), 2: (0, 0), 3: (0, 1)}
    assert split_cores(siblings) == (
        [0, 2], [1, 3], [1, 3], "two_physical_cores_observer_shares_client"
    )
    assert split_cores(siblings, single_client=True) == (
        [0, 2], [1], [3], "two_physical_cores_separate_logical_client_observer"
    )
    assert split_cores({0: (0, 0), 1: (0, 1)}, single_client=True) == (
        [0], [1], [1], "two_physical_cores_observer_shares_client"
    )
    two_sockets = {0: (0, 0), 1: (1, 0), 2: (0, 1), 3: (1, 1)}
    server, client, observer, quality = split_cores(two_sockets)
    assert server == [0, 2]
    assert client == [3]
    assert observer == [1]
    assert quality == "three_dedicated_physical_core_roles"
    assert set(server).isdisjoint(client + observer)
    assert set(client).isdisjoint(observer)
    try:
        split_cores({0: (0, 0), 1: (0, 0)})
    except ValueError:
        pass
    else:
        raise AssertionError("Single-core topology was accepted")
    print("Physical-core sibling grouping and fail-closed isolation verified.")


def main():
    if sys.argv[1:] == ["--self-test"]:
        self_test()
        return

    if len(sys.argv) != 3 or sys.argv[1] != "--output":
        raise SystemExit("Usage: benchmark-cpu-topology.py --output <affinity evidence file>")
    topology = live_topology()
    single_client = os.environ.get("CERT_CONCURRENCY") in ("1", "5")
    servers, clients, observers, quality = split_cores(topology, single_client=single_client)
    settings = {
        "CERT_SERVER_CPUS": ",".join(map(str, servers)),
        "CERT_LOAD_CPUS": ",".join(map(str, clients)),
        "CERT_OBSERVER_CPUS": ",".join(map(str, observers)),
        "CERT_CPU_ISOLATION_QUALITY": quality,
    }
    github_env = os.environ.get("GITHUB_ENV")
    if not github_env:
        raise SystemExit("GITHUB_ENV is required by hosted certification")
    with open(github_env, "a", encoding="utf-8") as env:
        for key, value in settings.items():
            env.write(f"{key}={value}\n")

    output = Path(sys.argv[2])
    with output.open("w", encoding="utf-8") as evidence:
        evidence.write(f"allowed_cpu_set={','.join(map(str, sorted(topology)))}\n")
        evidence.write(f"physical_core_groups={len(set(topology.values()))}\n")
        evidence.write("note=two-core hosts share observer and client physical core; calibration must prove repeatability\n")
        for cpu, core in sorted(topology.items()):
            evidence.write(f"cpu{cpu}_socket_core={core[0]},{core[1]}\n")
        for key, value in settings.items():
            evidence.write(f"{key}={value}\n")
    print(
        "Isolated physical-core benchmark: "
        f"server={settings['CERT_SERVER_CPUS']}, load={settings['CERT_LOAD_CPUS']}"
    )


if __name__ == "__main__":
    main()
