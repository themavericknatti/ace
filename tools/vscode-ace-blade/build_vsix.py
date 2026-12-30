#!/usr/bin/env python3
"""Build the Ace Blade VS Code extension into a VSIX archive."""

from __future__ import annotations

import json
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent
PROJECT_ROOT = ROOT.parent.parent
PACKAGE = json.loads((ROOT / "package.json").read_text(encoding="utf-8"))
OUTPUT = ROOT / f"{PACKAGE['name']}-{PACKAGE['version']}.vsix"

CONTENT_TYPES = """<?xml version="1.0" encoding="utf-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension=".json" ContentType="application/json"/>
  <Default Extension=".md" ContentType="text/markdown"/>
  <Default Extension=".vsixmanifest" ContentType="text/xml"/>
  <Default Extension=".xml" ContentType="text/xml"/>
  <Default Extension=".txt" ContentType="text/plain"/>
</Types>
"""

MANIFEST = f"""<?xml version="1.0" encoding="utf-8"?>
<PackageManifest Version="2.0.0" xmlns="http://schemas.microsoft.com/developer/vsx-schema/2011" xmlns:d="http://schemas.microsoft.com/developer/vsx-schema-design/2011">
  <Metadata>
    <Identity Language="en-US" Id="{PACKAGE['name']}" Version="{PACKAGE['version']}" Publisher="{PACKAGE['publisher']}" />
    <DisplayName>{PACKAGE['displayName']}</DisplayName>
    <Description xml:space="preserve">{PACKAGE['description']}</Description>
    <Tags>{','.join(PACKAGE.get('keywords', []))}</Tags>
    <Categories>{','.join(PACKAGE.get('categories', []))}</Categories>
    <GalleryFlags>Public</GalleryFlags>
    <Properties>
      <Property Id="Microsoft.VisualStudio.Code.Engine" Value="{PACKAGE['engines']['vscode']}" />
      <Property Id="Microsoft.VisualStudio.Code.ExtensionDependencies" Value="" />
      <Property Id="Microsoft.VisualStudio.Code.ExtensionPack" Value="" />
      <Property Id="Microsoft.VisualStudio.Code.ExtensionKind" Value="ui,workspace" />
      <Property Id="Microsoft.VisualStudio.Code.PreRelease" Value="false" />
    </Properties>
  </Metadata>
  <Installation>
    <InstallationTarget Id="Microsoft.VisualStudio.Code" />
  </Installation>
  <Dependencies />
  <Assets>
    <Asset Type="Microsoft.VisualStudio.Code.Manifest" Path="extension/package.json" Addressable="true" />
    <Asset Type="Microsoft.VisualStudio.Services.Content.Details" Path="extension/README.md" Addressable="true" />
    <Asset Type="Microsoft.VisualStudio.Services.Content.Changelog" Path="extension/CHANGELOG.md" Addressable="true" />
    <Asset Type="Microsoft.VisualStudio.Services.Content.License" Path="extension/LICENSE.md" Addressable="true" />
  </Assets>
</PackageManifest>
"""

INCLUDE = [
    "package.json",
    "extension.js",
    "language-configuration.json",
    "README.md",
    "CHANGELOG.md",
    "LICENSE.md",
    "snippets/ace.json",
    "syntaxes/ace-blade.tmLanguage.json",
    "syntaxes/ace-injection.tmLanguage.json",
]

DOCUMENTATION = {
    "docs/GUIDE.md": PROJECT_ROOT / "GUIDE.md",
    "docs/README.md": PROJECT_ROOT / "README.md",
}


def build() -> Path:
    with zipfile.ZipFile(OUTPUT, "w", zipfile.ZIP_DEFLATED) as archive:
        archive.writestr("[Content_Types].xml", CONTENT_TYPES)
        archive.writestr("extension.vsixmanifest", MANIFEST)
        for relative in INCLUDE:
            source = ROOT / relative
            if not source.is_file():
                raise FileNotFoundError(f"Missing extension file: {relative}")
            archive.write(source, f"extension/{relative}")
        for relative, source in DOCUMENTATION.items():
            if not source.is_file():
                raise FileNotFoundError(f"Missing framework documentation: {source}")
            archive.write(source, f"extension/{relative}")
    return OUTPUT


if __name__ == "__main__":
    output = build()
    print(f"Built {output} ({output.stat().st_size:,} bytes)")
