#!/usr/bin/env python3
"""Bundle and minify the storefront CSS/JS.

Why: the storefront used to load ten stylesheets and three scripts on every
page. Each file is a separate HTTP request, and on the free hosting plan that is
real latency on a 253 ms database. Bundling turns 13 requests into 2–3 and
minification makes each one smaller, without touching the source files that the
tests and the CMS keep referring to.

Sources stay exactly where they are (assets/css/*.css, assets/js/*.js); only the
generated files land in assets/min/. The templates reference the bundles with a
?mtime cache-buster, so a rebuild invalidates Cloudflare's immutable rule.

Usage:  python3 scripts/bundle_assets.py [--check]
        --check exits 1 when the bundles are missing or stale (used by tests).
"""
from __future__ import annotations

import hashlib
import json
import re
import shutil
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
CSS_DIR = ROOT / "assets" / "css"
JS_DIR = ROOT / "assets" / "js"
OUT_DIR = ROOT / "assets" / "min"
NODE_BIN = ROOT.parent / "node_modules" / ".bin"

# Order matters: later files override earlier ones, exactly as the <link> order
# in includes/header.php did before bundling.
COMMON_CSS = [
    "tokens.css",
    "app.css",
    "responsive.css",
    "overlay-safety.css",
    "ui-v2.css",
    "theme-dark.css",
    "cards.css",
    "polish.css",
    "polish-v3.css",
    "polish-v4.css",
]
HOME_CSS = ["home-v2.css", "categories-v3.css"]
SITE_JS = ["app.js", "ui-v2.js", "shop.js"]


# --------------------------------------------------------------------------- css
def minify_css(text: str) -> str:
    """Conservative CSS minifier: drops comments, collapses whitespace and the
    spaces around punctuation, but never touches the inside of a string or a
    url() token."""
    out: list[str] = []
    i, n = 0, len(text)
    pending_space = False
    while i < n:
        c = text[i]
        if c == "/" and i + 1 < n and text[i + 1] == "*":
            end = text.find("*/", i + 2)
            i = n if end == -1 else end + 2
            pending_space = True
            continue
        if c in "\"'":
            quote = c
            j = i + 1
            while j < n:
                if text[j] == "\\":
                    j += 2
                    continue
                if text[j] == quote:
                    j += 1
                    break
                j += 1
            if pending_space and out and out[-1] not in "{;,>":
                out.append(" ")
            pending_space = False
            out.append(text[i:j])
            i = j
            continue
        if c.isspace():
            pending_space = True
            i += 1
            continue
        if pending_space:
            prev = out[-1] if out else ""
            if prev and prev not in "{;,:>}" and c not in "{;,:>})}":
                out.append(" ")
            pending_space = False
        out.append(c)
        i += 1
    return "".join(out).replace(";}", "}")


def minify_css_cleancss(text: str) -> str | None:
    cleancss = NODE_BIN / "cleancss"
    if not cleancss.exists():
        return None
    proc = subprocess.run(
        [str(cleancss), "-O1", "--inline", "none"],
        input=text,
        capture_output=True,
        text=True,
        check=False,
    )
    if proc.returncode != 0 or not proc.stdout.strip():
        print("  ! clean-css failed, using the fallback minifier", file=sys.stderr)
        return None
    return proc.stdout.strip()


def build_css(name: str, sources: list[str]) -> dict:
    raw = "".join((CSS_DIR / f).read_text(encoding="utf-8") for f in sources)
    body = minify_css_cleancss(raw)
    if body is None:
        body = "".join(minify_css((CSS_DIR / f).read_text(encoding="utf-8")) for f in sources)
    target = OUT_DIR / name
    target.write_text(body, encoding="utf-8")
    return {"file": name, "sources": sources, "bytes": len(body.encode())}


# ---------------------------------------------------------------------------- js
def minify_js_fallback(text: str) -> str:
    """No node toolchain available: strip comments and indentation only. Newlines
    are kept so automatic semicolon insertion keeps behaving exactly the same."""
    text = re.sub(r"/\*.*?\*/", "", text, flags=re.S)
    lines = []
    for line in text.splitlines():
        stripped = line.strip()
        if not stripped or stripped.startswith("//"):
            continue
        lines.append(stripped)
    return "\n".join(lines)


def minify_js(paths: list[Path]) -> str:
    concatenated = "\n;\n".join(p.read_text(encoding="utf-8") for p in paths)
    terser = NODE_BIN / "terser"
    if terser.exists():
        proc = subprocess.run(
            [str(terser), "--compress", "--mangle", "--format", "webkit"],
            input=concatenated,
            capture_output=True,
            text=True,
            check=False,
        )
        if proc.returncode == 0 and proc.stdout.strip():
            return proc.stdout.strip() + "\n"
        print("  ! terser failed, using the fallback minifier", file=sys.stderr)
    return minify_js_fallback(concatenated)


def build_js(name: str, sources: list[str]) -> dict:
    paths = [JS_DIR / f for f in sources]
    body = minify_js(paths)
    target = OUT_DIR / name
    target.write_text(body, encoding="utf-8")
    return {"file": name, "sources": sources, "bytes": len(body.encode())}


# -------------------------------------------------------------------------- main
def sources_digest(groups: list[list[str]], folders: tuple[str, ...]) -> str:
    h = hashlib.sha256()
    for folder, group in zip(folders, groups):
        base = CSS_DIR if folder == "css" else JS_DIR
        for name in group:
            path = base / name
            h.update(name.encode())
            h.update(path.read_bytes() if path.exists() else b"")
    return h.hexdigest()[:16]


def main() -> int:
    check_only = "--check" in sys.argv
    for name in COMMON_CSS + HOME_CSS:
        if not (CSS_DIR / name).exists():
            print(f"missing stylesheet: assets/css/{name}", file=sys.stderr)
            return 2
    for name in SITE_JS:
        if not (JS_DIR / name).exists():
            print(f"missing script: assets/js/{name}", file=sys.stderr)
            return 2

    digest = sources_digest([COMMON_CSS, HOME_CSS, SITE_JS], ("css", "css", "js"))
    manifest_path = OUT_DIR / "manifest.json"
    if check_only:
        if not manifest_path.exists():
            print("assets/min/manifest.json missing — run scripts/bundle_assets.py", file=sys.stderr)
            return 1
        current = json.loads(manifest_path.read_text(encoding="utf-8"))
        if current.get("digest") != digest:
            print("bundles are stale — run scripts/bundle_assets.py", file=sys.stderr)
            return 1
        for entry in current.get("bundles", []):
            if not (OUT_DIR / entry["file"]).exists():
                print(f"missing bundle {entry['file']}", file=sys.stderr)
                return 1
        print(f"bundles up to date ({digest})")
        return 0

    OUT_DIR.mkdir(parents=True, exist_ok=True)
    bundles = [
        build_css("site.min.css", COMMON_CSS),
        build_css("home.min.css", HOME_CSS),
        build_js("site.min.js", SITE_JS),
    ]
    manifest = {
        "digest": digest,
        "generated_by": "scripts/bundle_assets.py",
        "bundles": bundles,
        "raw_css_bytes": sum((CSS_DIR / f).stat().st_size for f in COMMON_CSS + HOME_CSS),
        "raw_js_bytes": sum((JS_DIR / f).stat().st_size for f in SITE_JS),
    }
    manifest_path.write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")

    for entry in manifest["bundles"]:
        print(f"  {entry['file']:<14} {entry['bytes']:>7,} B  <- {', '.join(entry['sources'])}")
    print(f"  css {manifest['raw_css_bytes']:,} B -> {sum(b['bytes'] for b in bundles if b['file'].endswith('.css')):,} B")
    print(f"  js  {manifest['raw_js_bytes']:,} B -> {bundles[-1]['bytes']:,} B")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
