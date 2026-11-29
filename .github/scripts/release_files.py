#!/usr/bin/env python3
"""Check the file a release commit writes: config/changelog.yaml.

A release commit - the note written on staging just before the pull request to main - changes that
file and nothing else. CI therefore does not run the whole suite again for it - the code is the code
of the parent commit, which has passed - and checks this file instead, more strictly than the
application reads it: App\\Service\\Shared\\Changelog\\Changelog drops a line it cannot read rather
than break the page, which is right for the page and wrong for a gate. The rules are
ChangelogTest's: every release read, its version année.mois.jour[.rang] and that version its date.

Also run on every full CI run, where it costs nothing.

Run: python3 .github/scripts/release_files.py
Exit 1 with one line per problem.
"""

import datetime
import re
import sys

CHANGELOG = "config/changelog.yaml"

# App\Service\Shared\Changelog\ReleaseEntryType
TYPES = {"nouveaute", "modification", "fix", "interne", "autre"}
VERSION = re.compile(r"^(\d{4})\.(\d{2})\.(\d{2})(\.\d+)?$")
DATE = re.compile(r"^\d{4}-\d{2}-\d{2}$")


def as_date(value):
    """YAML reads an unquoted 2026-11-29 as a date and a quoted one as a string: both are fine."""
    if isinstance(value, datetime.date):
        return value
    if not isinstance(value, str) or not DATE.match(value):
        return None
    try:
        return datetime.date.fromisoformat(value)
    except ValueError:
        return None


def is_text(value):
    return isinstance(value, str) and value.strip() != ""


def changelog_problems(data):
    if not isinstance(data, dict) or not isinstance(data.get("releases"), list) or not data["releases"]:
        return [f"{CHANGELOG}: no `releases` list"]

    problems = []
    seen = set()
    for index, release in enumerate(data["releases"]):
        where = f"{CHANGELOG}: release #{index + 1}"
        if not isinstance(release, dict):
            problems.append(f"{where} is not a mapping")
            continue

        version = release.get("version")
        match = VERSION.match(version) if isinstance(version, str) else None
        if match is None:
            problems.append(f"{where}: version {version!r} is not année.mois.jour[.rang], quoted")
        elif version in seen:
            problems.append(f"{where}: version {version} appears twice")
        else:
            seen.add(version)
            where = f"{CHANGELOG}: {version}"

        date = as_date(release.get("date"))
        if date is None:
            problems.append(f"{where}: date {release.get('date')!r} is not a date")
        elif match is not None and date.strftime("%Y.%m.%d") != version[:10]:
            problems.append(f"{where}: the version is not its date ({date.isoformat()})")
        if not is_text(release.get("summary")):
            problems.append(f"{where}: no summary")

        entries = release.get("entries")
        if not isinstance(entries, list) or not entries:
            problems.append(f"{where}: no entries")
            continue
        for number, entry in enumerate(entries, start=1):
            if not isinstance(entry, dict):
                problems.append(f"{where}: entry {number} is not a mapping")
                continue
            if entry.get("type") not in TYPES:
                problems.append(f"{where}: entry {number} has type {entry.get('type')!r}, expected one of {sorted(TYPES)}")
            if not is_text(entry.get("title")):
                problems.append(f"{where}: entry {number} has no title")
            if "detail" in entry and not is_text(entry.get("detail")):
                problems.append(f"{where}: entry {number} has an empty detail")

    return problems


def main():
    import yaml

    try:
        with open(CHANGELOG, encoding="utf-8") as handle:
            problems = changelog_problems(yaml.safe_load(handle))
    except (OSError, yaml.YAMLError) as error:
        problems = [f"{CHANGELOG}: {error}"]

    for problem in problems:
        print(problem)
    if problems:
        sys.exit(1)
    print(f"{CHANGELOG} is well-formed.")


if __name__ == "__main__":
    main()
