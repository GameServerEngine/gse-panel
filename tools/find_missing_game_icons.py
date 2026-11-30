#!/usr/bin/env python3
"""Compatibility entry point for the XML-based canonical game artwork audit.

Uses the same matching and decoding rules as the panel/catalog audit, rather
than treating documentation placeholders as game artwork. No downloads.
"""
from pathlib import Path
import subprocess
import sys

if __name__ == "__main__":
    audit = Path(__file__).resolve().with_name("audit_game_images.php")
    result = subprocess.run(["timeout", "120", "php", str(audit), "--strict", *sys.argv[1:]], check=False)
    sys.exit(result.returncode)
