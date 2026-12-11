"""Verify the checked-in private Flex endpoint against the contrib-ready source.

Run after committing any source recipe changes. No network or third-party
code generator is required for this single deliberately small recipe.
"""
from pathlib import Path
import json
import subprocess

ROOT = Path(__file__).resolve().parents[1]
NAME = "alkinbg/novora-user-center-bundle"
VERSION = "1.0"
SOURCE = f"recipes/{NAME}/{VERSION}"
ENDPOINT = ROOT / "recipes/flex"
source = ROOT / SOURCE
manifest = json.loads((source / "manifest.json").read_text())
assert manifest == {
    "bundles": {"Novora\\UserCenterBundle\\NovoraUserCenterBundle": ["all"]},
    "copy-from-recipe": {"config/": "%CONFIG_DIR%/"},
}, "Unexpected recipe configurator; review the installation safety contract."

files = {
    file.relative_to(source).as_posix(): {
        "contents": file.read_text(encoding="utf-8").split("\n"),
        "executable": False,
    }
    for file in sorted((source / "config").rglob("*"))
    if file.is_file()
}
assert set(files) == {
    "config/packages/novora_user_center.yaml",
    "config/routes/novora_user_center.yaml",
}
manifest["post-install-output"] = (source / "post-install.txt").read_text().rstrip().splitlines()
ref = subprocess.check_output(
    ["git", "-C", str(ROOT), "rev-parse", f"HEAD:{SOURCE}"], text=True
).strip()
expected = {"manifests": {NAME: {"manifest": manifest, "files": files, "ref": ref}}}
compiled = ENDPOINT / f"{NAME.replace('/', '.')}.{VERSION}.json"
index = json.loads((ENDPOINT / "index.json").read_text())
assert index["recipes"] == {NAME: [VERSION]}
assert index["is_contrib"] is True
assert index["_links"]["recipe_template_relative"] == "{package_dotted}.{version}.json"

if __name__ == "__main__":
    import sys

    if sys.argv[1:] == ["--write"]:
        compiled.write_text(json.dumps(expected, indent=4, ensure_ascii=False) + "\n")
    else:
        assert not sys.argv[1:], "Only --write is supported."
        assert json.loads(compiled.read_text()) == expected, (
            "Compiled recipe is stale. Commit recipe source, then run "
            "python3 tests/flex-recipe.py --write and commit the endpoint."
        )
    print("NOVORA_FLEX source_manifest=pass endpoint_consistency=pass")
