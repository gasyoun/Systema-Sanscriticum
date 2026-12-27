#!/usr/bin/env python3
"""H9303 — render the 60-row SQL budget table from the measurement JSON lines.

Input:  JSON lines written by tests/Feature/Admin/AdminQueryBudgetTest.php
        with H9303_REPORT=<path> (type=measure: route x {1, 10, 100}).
Output: a Markdown fragment (route x size rows, then the per-route growth summary).

SQL count and model volume are reported as separate columns on purpose: this is
a query/model-volume measurement, not a speed benchmark or HTTP traffic.

Usage: python3 scripts/query_budget_report.py <measure.jsonl> [--sha SHA]
"""
from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("jsonl")
    parser.add_argument("--sha", default="", help="base commit the rows were measured on")
    args = parser.parse_args()

    routes = [json.loads(line) for line in Path(args.jsonl).read_text(encoding="utf-8").splitlines() if line.strip()]
    routes = [r for r in routes if r.get("type") == "measure"]

    out: list[str] = []
    out.append("| # | Route | Seeded | HTTP | Rows shown | SQL | SELECT | Templates | Max repeat | Models | Distinct | Model bytes | Bytes / row |")
    out.append("|---|---|---|---|---|---|---|---|---|---|---|---|---|")
    n = 0
    for route in routes:
        for row in route["rows"]:
            n += 1
            per_row = round(row["model_bytes"] / row["rows"], 1) if row["rows"] else 0
            out.append(
                f"| {n} | `{route['route']}` | {row['size']} | {row['status']} | {row['rows']} | {row['queries']} | "
                f"{row['selects']} | {row['templates']} | {row['max_repeat']} | {row['models']} | "
                f"{row['model_distinct']} | {row['model_bytes']} | {per_row} |"
            )

    out.append("")
    out.append("Per-route growth (SQL and model volume are separate axes):")
    out.append("")
    out.append("| Route | Page limit | Rows 1/10/100 | SQL 1/10/100 | SQL per shown row | Models 1/10/100 | Model bytes 1/10/100 | Verdict |")
    out.append("|---|---|---|---|---|---|---|---|")
    for route in routes:
        by = {r["size"]: r for r in route["rows"]}
        one, ten, hundred = by[1], by[10], by[100]
        span = hundred["rows"] - one["rows"]
        slope = (hundred["queries"] - one["queries"]) / span if span > 0 else float("nan")
        verdict = "flat" if hundred["queries"] - ten["queries"] <= 0 and ten["queries"] - one["queries"] <= 0 else "GROWS"
        out.append(
            f"| `{route['route']}` | {route.get('page_limit') if route.get('page_limit') is not None else 'no selector'} | "
            f"{one['rows']}/{ten['rows']}/{hundred['rows']} | {one['queries']}/{ten['queries']}/{hundred['queries']} | "
            f"{slope:.2f} | {one['models']}/{ten['models']}/{hundred['models']} | "
            f"{one['model_bytes']}/{ten['model_bytes']}/{hundred['model_bytes']} | {verdict} |"
        )

    if args.sha:
        out.append("")
        out.append(f"Base SHA: `{args.sha}` · rows: {n}")
    print("\n".join(out))
    return 0


if __name__ == "__main__":
    sys.exit(main())
