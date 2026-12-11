"""Offline checks for versioned handbook and integration references.

External websites, historical commit links and Markdown anchors are not
validated: availability and GitHub rendering are outside this source check.
"""
from pathlib import Path
import re
import subprocess
from urllib.parse import unquote, urlsplit

ROOT = Path(__file__).resolve().parents[1]
TRACKED = set(subprocess.check_output(
    ["git", "-C", str(ROOT), "ls-files", "-z"], text=True
).split("\0"))
MARKDOWN = sorted(
    path for path in TRACKED if path.endswith(".md") and (
        "/" not in path or path.startswith(("docs/", "examples/"))
    )
)
REPO_PREFIX = "https://github.com/alkinbg/NovoraUserCenterBundle/"
INLINE_LINK = re.compile(r"\]\(([^)\s]+)(?:\s+\"[^\"]*\")?\)")
errors = []
checked = 0


def inspect_link(source, line, link):
    global checked
    if link.startswith("#"):
        return
    if link.startswith(REPO_PREFIX + "blob/main/"):
        target = unquote(urlsplit(link).path.split("/blob/main/", 1)[1])
    elif link.startswith(REPO_PREFIX + "tree/main/"):
        target = unquote(urlsplit(link).path.split("/tree/main/", 1)[1])
    elif urlsplit(link).scheme or link.startswith("//"):
        return
    else:
        path = unquote(urlsplit(link).path)
        if not path:
            return
        try:
            target = (ROOT / source).parent.joinpath(path).resolve().relative_to(ROOT).as_posix()
        except ValueError:
            errors.append(f"{source}:{line}: link leaves repository")
            return
    checked += 1
    if target not in TRACKED and not any(p.startswith(target.rstrip("/") + "/") for p in TRACKED):
        errors.append(f"{source}:{line}: missing tracked target {target}")


for source in MARKDOWN:
    fence = None
    for number, line in enumerate((ROOT / source).read_text(encoding="utf-8").splitlines(), 1):
        marker = re.match(r"^\s*(" + chr(96) + r"{3,}|~{3,})", line)
        if marker:
            if fence is None:
                fence = marker[1][0]
            elif fence == marker[1][0]:
                fence = None
            continue
        if fence is not None:
            continue
        for match in INLINE_LINK.finditer(line):
            inspect_link(source, number, match[1])

# A new module should not silently disappear from the versioned handbook.
sidebar = (ROOT / "docs/wiki/_Sidebar.md").read_text(encoding="utf-8")
home = (ROOT / "docs/wiki/Home.md").read_text(encoding="utf-8")
for source in MARKDOWN:
    if source.startswith("docs/wiki/") and not Path(source).name.startswith("_") and Path(source).name != "Home.md":
        name = Path(source).stem
        if name + ".md" not in home:
            errors.append(f"Handbook home is missing {name}")
        # The sidebar may use Wiki page names or source-relative Markdown links.
        if not re.search(r"\]\((?:[^)\s]*/)?"+re.escape(name)+r"(?:\.md)?\)", sidebar):
            errors.append(f"Handbook sidebar is missing {name}")

print(f"NOVORA_DOCS files={len(MARKDOWN)} checked_links={checked} errors={len(errors)}")
for error in errors:
    print(error)
if errors:
    raise SystemExit(1)
