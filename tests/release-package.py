"""Verify the exact Git export and build fixture-only Composer dist metadata.

No version tag is created. The simulated RC version exists only in the
temporary repository used by the distribution rehearsal.
"""
import hashlib
import json
from pathlib import Path, PurePosixPath
import subprocess
import sys
import zipfile

ROOT = Path(__file__).resolve().parents[1]
PACKAGE = "alkinbg/novora-user-center-bundle"
PREFIX = "novora-user-center-bundle/"
VERSION = "1.0.0-RC1"


def git(*args):
    return subprocess.check_output(["git", "-C", str(ROOT), *args])


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


archive = Path(sys.argv[1]).resolve()
metadata = Path(sys.argv[2]).resolve()
commit = git("rev-parse", "HEAD").decode().strip()
tracked = git("ls-tree", "-r", "--name-only", "-z", commit).decode().split("\0")
runtime_prefixes = ("src/", "templates/", "translations/", "config/", "public/")
required = {
    name for name in tracked if name.startswith(runtime_prefixes)
}
required.update({"composer.json", "LICENSE", "README.md", "SECURITY.md",
                 "CHANGELOG.md", "THIRD_PARTY_NOTICES.md"})
excluded = ("tests/", "examples/", ".github/")
with zipfile.ZipFile(archive) as zipped:
    names = set()
    for entry in zipped.infolist():
        require(entry.filename.startswith(PREFIX), f"Invalid prefix: {entry.filename}")
        name = entry.filename[len(PREFIX):]
        if entry.is_dir():
            continue
        require(name and not PurePosixPath(name).is_absolute()
                and ".." not in PurePosixPath(name).parts, f"Unsafe path: {name}")
        require(name not in names, f"Duplicate archive entry: {name}")
        names.add(name)
        require(not name.startswith(excluded), f"Development-only file: {name}")
        require(not any(part in {".git", "vendor", ".env", ".env.local", "auth.json",
                                 "node_modules", "var", "build"} for part in PurePosixPath(name).parts),
                f"Unexpected development/private file: {name}")
        require(name in tracked, f"Untracked archive entry: {name}")
    require(required <= names, f"Missing runtime files: {sorted(required - names)}")
    for name in sorted(required):
        require(zipped.read(PREFIX + name) == git("show", f"{commit}:{name}"),
                f"Archive differs from committed file: {name}")
    package = json.loads(zipped.read(PREFIX + "composer.json"))

require(package["name"] == PACKAGE, "Unexpected package name")
require(package["type"] == "symfony-bundle" and package["license"] == "MIT",
        "Unexpected package type or license")
require("version" not in package, "Published version must be derived from a tag")
package["version"] = VERSION
package["dist"] = {
    "type": "zip",
    "url": archive.as_uri(),
    "reference": commit,
    "shasum": hashlib.sha1(archive.read_bytes()).hexdigest(),
}
metadata.write_text(json.dumps({"type": "package", "package": package}, indent=4) + "\n")
print(f"NOVORA_DIST archive_files={len(names)} verified_runtime_files={len(required)} "
      f"bytes={archive.stat().st_size} sha256={hashlib.sha256(archive.read_bytes()).hexdigest()}")
