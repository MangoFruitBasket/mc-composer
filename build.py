#!/usr/bin/env python3
"""Builds dist/mc-composer-<version>.zip and dist/update.json from the mc-composer folder.

Version and repository come from the plugin header, the release notes from CHANGELOG.md.
Stops when the versions do not agree or the release notes are missing.
"""
import html
import json
import pathlib
import re
import sys
import zipfile

TESTED_WP = "6.9"
ROOT = pathlib.Path(__file__).resolve().parent
PLUGIN = ROOT / "mc-composer"
DIST = ROOT / "dist"


def header(source, name):
    m = re.search(rf"^ \* {re.escape(name)}:\s*(.+?)\s*$", source, re.M)
    if not m:
        sys.exit(f"Missing plugin header: {name}")
    return m.group(1)


def main():
    source = (PLUGIN / "mc-composer.php").read_text(encoding="utf-8")
    version = header(source, "Version")
    repo = header(source, "Update URI").rstrip("/")
    if f"'MCC_VERSION', '{version}'" not in source:
        sys.exit("MCC_VERSION and the Version header differ")
    if not re.fullmatch(r"https://github\.com/[\w-]+/[\w.-]+", repo) or "/OWNER/" in repo:
        sys.exit("Set the Update URI header to the real GitHub repository first")

    if (PLUGIN / "seed").exists():
        sys.exit("The seed folder holds a site's own templates and must stay out of the repository")

    changelog = (ROOT / "CHANGELOG.md").read_text(encoding="utf-8")
    m = re.search(rf"^## {re.escape(version)}\s*\n(.*?)(?=^## |\Z)", changelog, re.M | re.S)
    notes = m.group(1).strip() if m else ""
    if not notes:
        sys.exit(f"No release notes for {version} in CHANGELOG.md")
    items = "".join(f"<li>{html.escape(line[2:])}</li>" for line in notes.splitlines() if line.startswith("- "))

    DIST.mkdir(exist_ok=True)
    name = f"mc-composer-{version}.zip"
    with zipfile.ZipFile(DIST / name, "w", zipfile.ZIP_DEFLATED) as z:
        for path in sorted(PLUGIN.rglob("*")):
            if path.is_file():
                z.write(path, path.relative_to(ROOT))
    (DIST / "update.json").write_text(json.dumps({
        "version": version,
        "package": f"{repo}/releases/download/v{version}/{name}",
        "requires": header(source, "Requires at least"),
        "requires_php": header(source, "Requires PHP"),
        "tested": TESTED_WP,
        "changelog": f"<h4>{version}</h4><ul>{items}</ul>",
    }, indent=2) + "\n", encoding="utf-8")
    (DIST / "notes.md").write_text(notes + "\n", encoding="utf-8")
    print(version)


if __name__ == "__main__":
    main()
