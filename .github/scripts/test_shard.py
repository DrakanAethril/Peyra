#!/usr/bin/env python3
"""Cut the test suite into shares, one per machine, without ever losing a test.

    test_shard.py write --shard 2 --of 4      writes phpunit.shard.xml: phpunit.dist.xml, its test directory
                                              replaced by the files of the second share
    test_shard.py times report.xml            prints the seconds each file took, from a JUnit report

Every share is worked out from the whole list of files, the same way on every machine: each file goes to the
share that has the least to do so far, slowest file first, so a file is always in exactly one share. The
durations are .github/test-durations.json's, a hint and nothing more: a file it does not know counts as an
ordinary one, a file that is gone is ignored. To refresh it, copy what the runs print under « Slowest files ».

`write` also says, in GITHUB_OUTPUT, whether the share holds TakeAwayPageTest, whose archives a real browser opens
afterwards; it refuses to go on when no share would.
"""

import argparse
import json
import os
import pathlib
import sys
import xml.etree.ElementTree as ET

DIST = "phpunit.dist.xml"
SHARE = "phpunit.shard.xml"
DURATIONS = ".github/test-durations.json"
BROWSER = "tests/Controller/Dossier/TakeAway/TakeAwayPageTest.php"
ORDINARY = 2.0


def test_files():
    """Sorted: an order read from the file system would differ from one runner to the next."""
    return sorted(path.as_posix() for path in pathlib.Path("tests").rglob("*Test.php"))


def shares(files, durations, count):
    cut = [[] for _ in range(count)]
    load = [0.0] * count
    for path in sorted(files, key=lambda path: (-durations.get(path, ORDINARY), path)):
        least = load.index(min(load))
        cut[least].append(path)
        load[least] += durations.get(path, ORDINARY)
    return cut, load


def write(shard, count):
    files = test_files()
    if BROWSER not in files:
        sys.exit(f"{BROWSER} is gone: say here which test leaves the archives the browser opens.")
    with open(DURATIONS, encoding="utf-8") as handle:
        durations = json.load(handle)
    cut, load = shares(files, durations, count)
    if sorted(path for share in cut for path in share) != files:
        sys.exit("The shares are not the suite.")
    mine = cut[shard - 1]

    with open(DIST, encoding="utf-8") as handle:
        dist = handle.read()
    whole = "<directory>tests</directory>"
    if dist.count(whole) != 1:
        sys.exit(f"{DIST} no longer names the directory `tests` once: this script cuts nothing else.")
    listed = "\n            ".join(f"<file>{path}</file>" for path in mine)
    with open(SHARE, "w", encoding="utf-8") as handle:
        handle.write(dist.replace(whole, listed))

    print(f"Share {shard} of {count}: {len(mine)} of {len(files)} files, about {load[shard - 1]:.0f} s of tests.")
    if "GITHUB_OUTPUT" in os.environ:
        with open(os.environ["GITHUB_OUTPUT"], "a", encoding="utf-8") as handle:
            handle.write(f"browser={'true' if BROWSER in mine else 'false'}\n")


def times(report):
    seconds = {}
    for case in ET.parse(report).getroot().iter("testcase"):
        path = case.get("file", "").removeprefix("/app/")
        seconds[path] = seconds.get(path, 0.0) + float(case.get("time", 0))
    slow = {path: round(taken) for path, taken in sorted(seconds.items(), key=lambda row: -row[1]) if taken >= 5}
    print(f"{len(seconds)} files, {sum(seconds.values()):.0f} s; those of 5 s and more:")
    print(json.dumps(slow, indent=2))


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    commands = parser.add_subparsers(dest="command", required=True)
    cut = commands.add_parser("write")
    cut.add_argument("--shard", type=int, required=True)
    cut.add_argument("--of", type=int, required=True)
    read = commands.add_parser("times")
    read.add_argument("report")
    asked = parser.parse_args()
    if asked.command == "times":
        times(asked.report)
    elif 1 <= asked.shard <= asked.of:
        write(asked.shard, asked.of)
    else:
        sys.exit("The share is not one of them.")


if __name__ == "__main__":
    main()
