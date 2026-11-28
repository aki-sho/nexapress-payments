import json
from pathlib import Path
from tempfile import TemporaryDirectory
from zipfile import ZIP_DEFLATED, ZipFile


ROOT = Path(__file__).resolve().parents[1]


def build():
    manifest = json.loads((ROOT / "manifest.json").read_text(encoding="utf-8"))
    files = [ROOT / name for name in ("manifest.json", "bootstrap.php", "README.md", "assets/payments.css", manifest["thumbnail"])]
    for directory in ("src", "views"):
        files.extend(sorted((ROOT / directory).glob("*.php")))
    output = ROOT / "dist" / f"{manifest['id']}-{manifest['version']}.zip"
    output.parent.mkdir(exist_ok=True)
    with TemporaryDirectory(dir=output.parent) as staging:
        temporary = Path(staging) / output.name
        with ZipFile(temporary, "w", ZIP_DEFLATED) as archive:
            for file in files:
                archive.write(file, f"{manifest['id']}/{file.relative_to(ROOT).as_posix()}")
        temporary.replace(output)
    return output


if __name__ == "__main__":
    print(build())
