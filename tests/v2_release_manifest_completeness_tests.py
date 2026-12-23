#!/usr/bin/env python3
"""Check that every tracked candidate delta is explicitly listed for publication."""
from __future__ import annotations

import argparse
import subprocess
import sys
from pathlib import Path


def run(*args: str) -> str:
    result = subprocess.run(args, check=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    return result.stdout


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--base", default="origin/work", help="base ref used for the publication review")
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[1]
    manifest = root / "docs/release/2026-12-29/FILES_READY_FOR_GITHUB.md"
    if not manifest.is_file():
        print("FAIL: publication manifest is missing", file=sys.stderr)
        return 1

    text = manifest.read_text(encoding="utf-8")
    marker = "## Published candidate paths"
    if marker not in text:
        print("FAIL: manifest has no published-path section", file=sys.stderr)
        return 1
    section = text.split(marker, 1)[1].split("\n## ", 1)[0]
    listed = set()
    for line in section.splitlines():
        line = line.strip()
        if line.startswith("- `") and line.endswith("`"):
            listed.add(line[3:-1])

    actual_text = run("git", "diff", "--name-only", f"{args.base}...HEAD")
    actual = {line for line in actual_text.splitlines() if line}
    missing = sorted(actual - listed)
    stale = sorted(listed - actual)
    if missing or stale:
        if missing:
            print("UNCLASSIFIED_PATHS:")
            for path in missing:
                print(f"  {path}")
        if stale:
            print("MANIFEST_PATHS_NOT_IN_CANDIDATE:")
            for path in stale:
                print(f"  {path}")
        return 1

    print(f"PUBLICATION_PATHS={len(actual)}")
    print("UNCLASSIFIED_PATHS=0")
    print("RELEASE_MANIFEST_COMPLETENESS=PASS")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
