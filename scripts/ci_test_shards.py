"""Split the PHPUnit suite between parallel CI jobs, and prove nothing was lost.

    python scripts/ci_test_shards.py split INDEX TOTAL OUT.xml
        Writes a copy of phpunit.xml whose only suite is part INDEX of TOTAL.
    python scripts/ci_test_shards.py verify JUNIT.xml [JUNIT.xml ...]
        Exit 1 unless every test file was reported by exactly one part.
    python scripts/ci_test_shards.py timings JUNIT.xml [JUNIT.xml ...]
        Refreshes tests/ci-shard-timings.json from the reports of a full run.

The timings only balance the parts. A new, renamed or deleted test file needs no
edit there: the files come from the directories in phpunit.xml, and an unknown
one gets the default weight.

Prior-art: PARTIAL — gh search issues --repo paratestphp/paratest shard, 27-12-2026:
paratest has --shard only in its PHPUnit 13 line (seen in 7.22.4, bug
https://github.com/paratestphp/paratest/issues/1120); the 7.8.5 locked here with
PHPUnit 11 does not. Gap: the split itself. Once on PHPUnit 13, drop `split` for
`--shard` and keep `verify`.
"""
from collections import Counter
import json
from pathlib import Path
import sys

from defusedxml import ElementTree as ET

CONFIG = "phpunit.xml"
TIMINGS = "tests/ci-shard-timings.json"
# Files faster than this are not listed one by one, the default covers them.
LISTED_FROM_SECONDS = 3.0


def test_files(root):
    """Every file PHPUnit would load for the suites declared in phpunit.xml."""
    files = set()
    for directory in ET.parse(root / CONFIG).getroot().iterfind("./testsuites/testsuite/directory"):
        found = {p.relative_to(root).as_posix() for p in (root / directory.text.strip()).rglob("*Test.php")}
        if not found:
            raise SystemExit(f"No tests under {directory.text!r}: refusing to split an incomplete suite.")
        files |= found
    if not files:
        raise SystemExit(f"{CONFIG} declares no test directories.")
    return sorted(files)


def split(files, total, timings):
    """Longest file first, each to the currently lightest part. Deterministic."""
    default, known = timings["default"], timings["files"]
    parts = [[0.0, index, []] for index in range(total)]
    for path in sorted(files, key=lambda f: (-known.get(f, default), f)):
        lightest = min(parts, key=lambda part: part[:2])
        lightest[0] += known.get(path, default)
        lightest[2].append(path)
    return [sorted(part[2]) for part in parts]


def write_config(root, files, out):
    tree = ET.parse(root / CONFIG)
    suites = tree.getroot().find("testsuites")
    suite = suites.find("testsuite")
    for other in list(suites):
        suites.remove(other)
    for child in list(suite):
        suite.remove(child)
    suite.set("name", "Shard")
    for path in files:
        entry = suite.makeelement("file", {})
        entry.text = path
        suite.append(entry)
    suites.append(suite)
    tree.write(root / out, encoding="utf-8", xml_declaration=True)


def reported(root, junit):
    """{test file: seconds} for one JUnit report."""
    seconds = Counter()
    for case in ET.parse(junit).iter("testcase"):
        path = case.attrib["file"].replace("\\", "/")
        # A report from another checkout still names the file below tests/.
        path = path.removeprefix(root.as_posix() + "/")
        path = path if path.startswith("tests/") else "tests/" + path.split("/tests/", 1)[-1]
        seconds[path] += float(case.get("time", 0))
    return seconds


def verify(files, reports):
    seen = Counter(path for report in reports for path in report)
    problems = [f"never ran: {path}" for path in files if not seen[path]]
    problems += [f"ran in {count} parts: {path}" for path, count in sorted(seen.items()) if count > 1]
    problems += [f"not in the suite: {path}" for path in sorted(set(seen) - set(files))]
    return problems


def main(command, *args):
    root = Path.cwd().resolve()
    files = test_files(root)
    if command == "split":
        index, total, out = int(args[0]), int(args[1]), args[2]
        timings = json.loads((root / TIMINGS).read_text(encoding="utf-8"))
        parts = split(files, total, timings)
        if sorted(path for part in parts for path in part) != files or not 1 <= index <= total:
            raise SystemExit("The parts do not add up to the whole suite.")
        write_config(root, parts[index - 1], out)
        print(f"Part {index}/{total}: {len(parts[index - 1])} of {len(files)} test files")
        return 0
    if not args:
        raise SystemExit("No JUnit reports given.")
    reports = [reported(root, junit) for junit in args]
    if command == "verify":
        problems = verify(files, reports)
        print("\n".join(problems) or f"All {len(files)} test files ran, each in exactly one of {len(reports)} parts.")
        return 1 if problems else 0
    if command == "timings":
        total = Counter()
        for report in reports:
            total.update(report)
        listed = {path: round(total[path], 1) for path in files if total[path] >= LISTED_FROM_SECONDS}
        rest = [total[path] for path in files if path not in listed]
        default = round(sum(rest) / len(rest), 2) if rest else 1.0
        (root / TIMINGS).write_text(
            json.dumps({"default": default, "files": listed}, indent=1, ensure_ascii=False) + "\n",
            encoding="utf-8", newline="\n")
        print(f"{len(listed)} files listed, default {default}s, total {sum(total.values()):.0f}s")
        return 0
    raise SystemExit(__doc__)


if __name__ == "__main__":
    sys.exit(main(*sys.argv[1:]))
