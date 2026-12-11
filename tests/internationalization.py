"""Check translation parity and English-first versioned public material.

This is a targeted structural/character check, not an automatic language
classifier. Non-English sample account data and translation resources are
legitimate. Actual locale resolution is tested by PHPUnit.
"""
from collections import Counter
from pathlib import Path
import re
import subprocess
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
NS = {"x": "urn:oasis:names:tc:xliff:document:1.2"}
PLACEHOLDER = re.compile(r"%[A-Za-z0-9_]+%")
CYRILLIC = re.compile(r"[\u0400-\u052f]")
KEY = re.compile(
    r"""['"]((?:directory|action|activity|password|avatar|lifecycle|recovery|sessions|risk|security_center)\.[a-z0-9_]+(?:\.[a-z0-9_]+)*)['"]"""
)
errors = []


def catalogue(path):
    result = {}
    ids = set()
    for unit in ET.parse(path).findall(".//x:trans-unit", NS):
        key = unit.findtext("x:source", namespaces=NS)
        target = unit.findtext("x:target", namespaces=NS)
        identifier = unit.attrib.get("id")
        if not key or not identifier or identifier in ids or key in result:
            errors.append(f"{path.name}: duplicate or invalid unit: {key}")
        ids.add(identifier)
        if not target or not target.strip() or target == key:
            errors.append(f"{path.name}: missing translated text for {key}")
        result[key] = target or ""
    if not result:
        errors.append(f"{path.name}: empty catalogue")
    return result


english = catalogue(ROOT / "translations/NovoraUserCenter.en.xlf")
catalogues = sorted((ROOT / "translations").glob("NovoraUserCenter.*.xlf"))
for path in catalogues:
    messages = catalogue(path)
    for key in sorted(english.keys() - messages.keys()):
        errors.append(f"{path.name}: missing key {key}")
    for key in sorted(messages.keys() - english.keys()):
        errors.append(f"{path.name}: unexpected key {key}")
    for key in english.keys() & messages.keys():
        if Counter(PLACEHOLDER.findall(english[key])) != Counter(PLACEHOLDER.findall(messages[key])):
            errors.append(f"{path.name}: placeholder mismatch for {key}")
for key, value in english.items():
    if CYRILLIC.search(value):
        errors.append(f"English catalogue: Cyrillic text in {key}")

tracked = subprocess.check_output(
    ["git", "-C", str(ROOT), "ls-files", "-z"], text=True
).split("\0")
public = [
    path for path in tracked
    if path and (
        (path.startswith(("src/", "templates/", "config/", "recipes/", ".github/"))
         and Path(path).suffix in {".php", ".twig", ".yaml", ".yml", ".md", ".json", ".txt"})
        or path.startswith("docs/") and path.endswith(".md")
        or path.endswith(".md") and "/" not in path
        or path == "examples/preview.html"
        or path.startswith("examples/demo/") and Path(path).suffix in {".php", ".twig", ".md", ".html"}
        or path in {"composer.json", "examples/employee.yaml", "examples/novora_user_center.yaml"}
    )
]
for path in public:
    for number, line in enumerate((ROOT / path).read_text(encoding="utf-8").splitlines(), 1):
        if CYRILLIC.search(line):
            # Documentation can explicitly quote a synthetic Unicode search
            # example; do not treat multilingual data as a product label.
            if path.endswith(".md") and (
                "fixture" in line.lower() or "Cyrillic" in line or "Unicode" in line
            ):
                continue
            errors.append(f"{path}:{number}: Cyrillic text in English-first public material")
        if path.startswith("templates/"):
            for key in KEY.findall(line):
                if key not in english:
                    errors.append(f"{path}:{number}: unknown translation key {key}")
        elif path.startswith("src/"):
            for key in KEY.findall(line):
                if ("->trans(" in line or "'label' =>" in line or "'invalid_message' =>" in line) and key not in english:
                    errors.append(f"{path}:{number}: unknown translation key {key}")

print(f"NOVORA_I18N messages={len(english)} catalogues={len(catalogues)} public_files={len(public)} errors={len(errors)}")
for error in errors:
    print(error)
if errors:
    raise SystemExit(1)
