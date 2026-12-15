"""Whether a published particle-academy/prism release satisfies composer.json.

Used by the `core-floor` job in .github/workflows/tests.yml:

    python3 tools/core_floor.py '<constraint>' <packagist p2 json>

exits 0 when a published stable release satisfies the constraint, and 1 when
none does or when the constraint is not one this check can read. A constraint
of two alternatives (`^0.155.1 || ^0.156`) passes only when EVERY alternative has a
published release: each one is a range this package claims to support, and a
claimed range with nothing to install is one CI never tested. A check
that cannot read the constraint FAILS: a skipped check must never read as a
passed one.

    python3 tools/core_floor.py --leg <prefer-lowest|prefer-stable> '<constraint>'

prints the core minor (`0.N`) that matrix leg must install: the lowest
admitted minor for prefer-lowest, the highest for prefer-stable. It exits 1,
printing nothing, when the constraint cannot be read.

    python3 tools/core_floor.py --self-test

runs the cases at the bottom of this file.
"""

import json
import re
import sys


CARET = r"\^0\.(0|[1-9][0-9]*)(?:\.(0|[1-9][0-9]*))?"


def alternatives_of(constraint):
    """The parsed `^0.N` / `^0.N.M` alternatives of `constraint`, as
    (minor, floor-or-None) pairs, or None when ANY alternative cannot be read.
    Every alternative is read before any is used, so an unreadable one is
    reported as unreadable wherever it stands."""
    alternatives = re.split(r" *\|\| *", constraint)
    # CI installs only the lowest (prefer-lowest) and the highest
    # (prefer-stable) admitted core, so a third, middle alternative would be
    # claimed but never tested. Refused until a matrix leg installs it.
    if len(alternatives) > 2:
        return None
    parsed = []
    for alternative in alternatives:
        # ASCII digits only, no leading zeros; anything else is unread.
        match = re.fullmatch(CARET, alternative, re.ASCII)
        if match is None:
            return None
        parsed.append((int(match.group(1)), int(match.group(2)) if match.group(2) is not None else None))
    return parsed


def satisfying(constraint, versions):
    """The published versions that satisfy `constraint`, or None when the
    constraint cannot be read. Alternatives are joined by ` || `; when any
    alternative has no published release the answer is empty, so the run fails
    rather than passing on the alternatives that do."""
    parsed = alternatives_of(constraint)
    if parsed is None:
        return None
    found = []
    for minor, floor in parsed:
        matched = satisfying_one(minor, floor, versions)
        if not matched:
            return []
        found.extend(v for v in matched if v not in found)
    return found


def satisfying_one(minor, floor, versions):
    """The published versions that satisfy one parsed `^0.N` (floor None) or
    `^0.N.M`."""
    # ^0.N: any 0.N.P. ^0.N.M: 0.N.P with P >= M (a caret on 0.N allows
    # patch releases only), and ^0.0.M is exactly 0.0.M, as in Composer.
    # Stable releases only, ASCII digits only.
    exact = minor == 0 and floor is not None
    floor = floor or 0
    found = []
    for version in versions:
        release = re.fullmatch(r"v?0\.([0-9]+)\.([0-9]+)", version, re.ASCII)
        if release is None or int(release.group(1)) != minor:
            continue
        patch = int(release.group(2))
        if (patch == floor) if exact else (patch >= floor):
            found.append(version)
    return found


def leg_minor(constraint, leg):
    """The `0.N` a matrix leg must install, or None when the constraint cannot
    be read or the leg is unknown. Ordered by number, not by position."""
    if leg not in ("prefer-lowest", "prefer-stable"):
        return None
    parsed = alternatives_of(constraint)
    if parsed is None:
        return None
    minors = [minor for minor, _ in parsed]
    return f"0.{min(minors) if leg == 'prefer-lowest' else max(minors)}"


def main(argv):
    if argv[1:] == ["--self-test"]:
        return self_test()
    if len(argv) == 4 and argv[1] == "--leg":
        minor = leg_minor(argv[3], argv[2])
        if minor is None:
            print(f"::error::Cannot tell which core the {argv[2]!r} leg must install from {argv[3]!r}.", file=sys.stderr)
            return 1
        print(minor)
        return 0
    constraint, path = argv[1], argv[2]
    with open(path, encoding="utf-8") as handle:
        versions = [v["version"] for v in json.load(handle)["packages"]["particle-academy/prism"]]
    found = satisfying(constraint, versions)
    if found is None:
        print(f"::error::Cannot check the core constraint {constraint!r}: this job only reads ^0.N and ^0.N.M, alone or two joined by \" || \".")
        return 1
    if not found:
        print(f"::error::particle-academy/prism {constraint} is not on Packagist yet, so the tests did NOT run (skipped, not passed). Re-run this workflow once it is published.")
        return 1
    print(f"particle-academy/prism {constraint}: {', '.join(found)}")
    return 0


# (constraint, published versions, expected: True = a release satisfies it,
# False = none does, None = the constraint cannot be read)
CASES = [
    ("^0.155", ["v0.155.0"], True),
    ("^0.155", ["v0.154.3"], False),
    ("^0.155", ["v0.156.0"], False),
    ("^0.155.1", ["v0.155.0"], False),
    ("^0.155.1", ["v0.155.0", "v0.155.1"], True),
    ("^0.155.1", ["v0.155.2"], True),
    ("^0.155.1", ["v0.156.0"], False),
    ("^0.155.1", ["v0.155.1-beta1"], False),
    ("^0.155.1", ["dev-main"], False),
    ("^0.155.10", ["v0.155.9"], False),
    ("^0.155.10", ["v0.155.10"], True),
    ("^1.2", ["v1.2.0"], None),
    ("~0.155", ["v0.155.0"], None),
    (">=0.155", ["v0.155.0"], None),
    ("^0.155.1.2", ["v0.155.1"], None),
    # Alternatives: every one must have a published release.
    ("^0.155.1 || ^0.156", ["v0.155.1"], False),
    ("^0.155.1 || ^0.156", ["v0.156.0"], False),
    ("^0.155.1 || ^0.156", ["v0.155.0", "v0.156.0"], False),
    ("^0.155.1 || ^0.156", ["v0.155.1", "v0.156.0"], True),
    ("^0.155.1||^0.156", ["v0.155.1", "v0.156.0"], True),
    ("^0.155.1 || ~0.156", ["v0.155.1", "v0.156.0"], None),
    ("^0.155.1 | ^0.156", ["v0.155.1", "v0.156.0"], None),
    ("^0.155.1 || ", ["v0.155.1"], None),
    (" || ^0.156", ["v0.156.0"], None),
    ("^0.155.1 ||| ^0.156", ["v0.155.1", "v0.156.0"], None),
    # An unreadable alternative is unreadable wherever it stands, even when
    # an earlier alternative has nothing published.
    ("^0.155.1 || ~0.156", ["v0.155.0"], None),
    ("^0.155.1 || ^0.0156", [], None),
    ("^0.155 || ^0.156.01", ["v0.155.0", "v0.156.1"], None),
    ("^0.155 || ^0.156 ", ["v0.155.0", "v0.156.0"], None),
    ("^0.155.1\t||\t^0.156", ["v0.155.1", "v0.156.0"], None),
    # At most two alternatives: CI installs only the lowest and the highest.
    ("^0.154 || ^0.155 || ^0.156", ["v0.154.0", "v0.155.0", "v0.156.0"], None),
    ("", ["v0.155.0"], None),
    # ^0.0.M is exactly 0.0.M, as in Composer.
    ("^0.0.3", ["v0.0.3"], True),
    ("^0.0.3", ["v0.0.4"], False),
    ("^0.0.3", ["v0.0.2"], False),
    # Only ASCII digits are digits.
    ("^0.١٥٥", ["v0.155.0"], None),
    ("^0.155.١", ["v0.155.1"], None),
    ("^0.155", ["v0.١٥٥.0"], False),
    ("^0.155", ["v0.155.١"], False),
]


# (constraint, leg, expected minor, or None = refused)
LEG_CASES = [
    ("^0.155.1 || ^0.156", "prefer-lowest", "0.155"),
    ("^0.155.1 || ^0.156", "prefer-stable", "0.156"),
    ("^0.156 || ^0.155.1", "prefer-lowest", "0.155"),
    ("^0.156 || ^0.155.1", "prefer-stable", "0.156"),
    ("^0.155", "prefer-lowest", "0.155"),
    ("^0.155", "prefer-stable", "0.155"),
    ("^0.155 || ^0.156", "prefer-dist", None),
    ("~0.155 || ^0.156", "prefer-stable", None),
    ("^0.154 || ^0.155 || ^0.156", "prefer-stable", None),
    ("^0.155 || ~0.156", "prefer-stable", None),
    ("^0.155 || ^0.0156", "prefer-stable", None),
    ("^0.155 || ^0.156.01", "prefer-stable", None),
    ("^0.155 || ^0.156 ", "prefer-stable", None),
    ("^0.155 || ^0.0156", "prefer-lowest", None),
    ("", "prefer-lowest", None),
    ("null", "prefer-stable", None),
]


def self_test():
    failed = 0
    for constraint, leg, expected in LEG_CASES:
        got = leg_minor(constraint, leg)
        if got != expected:
            failed += 1
            print(f"FAIL --leg {leg} {constraint!r}: expected {expected!r}, got {got!r}")
    for constraint, versions, expected in CASES:
        found = satisfying(constraint, versions)
        got = None if found is None else bool(found)
        if got is not expected:
            failed += 1
            print(f"FAIL {constraint!r} over {versions}: expected {expected}, got {got}")
    total = len(CASES) + len(LEG_CASES)
    print(f"{total - failed} of {total} core-floor cases pass")
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
