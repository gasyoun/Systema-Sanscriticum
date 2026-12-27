"""CI limits for new blobs and executable PHP lines changed in the PR."""
import os
from pathlib import Path
import re
import subprocess
import sys

from defusedxml import ElementTree as ET


def git(*args):
    return subprocess.check_output(["git", *args]).decode("utf-8")


def changed_lines(diff):
    lines = set()
    for start, count in re.findall(r"^@@ -[\d,]+ \+(\d+)(?:,(\d+))? @@", diff, re.M):
        lines.update(range(int(start), int(start) + int(count or 1)))
    return lines


def check(base, *reports):
    entries = iter(git("diff", "-M", "--name-status", "-z", "--diff-filter=AMRT", base, "HEAD").split("\0")[:-1])
    files = {}
    for status in entries:
        source = next(entries)
        if status.startswith("R"):
            files[next(entries)] = source
        else:
            files[source] = None
    if not reports:
        oversized = []
        for path in files:
            obj = git("ls-tree", "-l", "-z", "HEAD", "--", ":(literal)" + path)
            size = obj.split("\t", 1)[0].split()[-1]
            if size != "-" and int(size) > 5 * 1024**2:
                oversized.append(path)
        for path in oversized:
            print(f"Over 5 MiB: {path!r}. Store large assets outside Git.")
        return bool(oversized)

    root = Path.cwd().resolve()
    coverage = {}
    # Each parallel CI part writes its own report, and every report lists all of
    # app/: a statement is covered when any part ran it, so counts are summed.
    for report in reports:
        for file in ET.parse(report, forbid_dtd=True).iter("file"):
            path = Path(file.attrib["name"]).resolve().relative_to(root).as_posix()
            counts = coverage.setdefault(path, {})
            for line in file.findall("line"):
                if line.get("type") == "stmt":
                    num = int(line.attrib["num"])
                    counts[num] = counts.get(num, 0) + int(line.attrib["count"])

    totals = {"app": [0, 0], "money/access": [0, 0]}
    failed = False
    for path in files:
        if not path.startswith("app/") or not path.endswith(".php"):
            continue
        # A pathspec containing only the destination hides the old blob,
        # turning a pure rename into a whole-file addition.
        if files[path]:
            revisions = (f"{base}:{files[path]}", f"HEAD:{path}", "--")
        else:
            revisions = (base, "HEAD", "--", ":(literal)" + path)
        lines = changed_lines(git("diff", "-U0", "--no-color", *revisions))
        if not lines:
            continue
        if path not in coverage:
            print(f"Missing from Clover: {path!r}")
            failed = True
            continue
        group = "money/access" if re.search("payment|checkout|tariff|access|finance|ledger|refund|salary|tochka", path, re.I) else "app"
        hits = [count for line, count in coverage[path].items() if line in lines]
        totals[group][0] += sum(count > 0 for count in hits)
        totals[group][1] += len(hits)
    for group, (covered, total) in totals.items():
        required = 90 if group == "money/access" else 70
        summary = f"Changed statements ({group}) — {covered}/{total} covered, minimum {required}%"
        print(summary)
        if os.getenv("GITHUB_STEP_SUMMARY"):
            with open(os.environ["GITHUB_STEP_SUMMARY"], "a", encoding="utf-8") as out:
                print("- " + summary, file=out)
        failed |= covered * 100 < required * total
    return failed


if __name__ == "__main__":
    sys.exit(check(*sys.argv[1:]))
