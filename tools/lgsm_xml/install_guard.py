"""Keeps installation definitions safe when a game XML is generated or refreshed.

generate.py, update_existing.py and add_linux_blocks.py call these checks before they write.
Two questions are asked, always for the EFFECTIVE platform values (a platform block replaces the
root value, like the panel does):

  problems_for_new(xml_text)           is a freshly generated XML allowed to be written?
  problems_for_refresh(old, new)       may this edit replace the old text?

A refresh must not remove or change an installer, rsync_source or rsync_protect, must not turn an
rsync game into SteamCMD, must not put a full game download into the post_install of an rsync
platform, must not add a SteamCMD definition without a numeric application ID, and must not
remove or change the hand-maintained GSE configuration (configuration_files, custom_fields,
replace_texts).
"""
import re
import sys
from pathlib import Path
import xml.etree.ElementTree as ET

sys.path.insert(0, str(Path(__file__).resolve().parent))  # python3 -I does not add the script folder
from audit_install import (DOWNLOAD_WORDS, HTTP_WORDS, PLATFORMS, effective_mods, is_steam_app_id,  # noqa: E402
                           pick, platform_blocks, validate_rsync_source)

MAINTAINED = ("configuration_files", "custom_fields", "replace_texts")


def canonical(node):
    """The element as text with all white space collapsed, to compare hand-written blocks."""
    if node is None:
        return ""
    return " ".join(ET.tostring(node, encoding="unicode").split())


def normal_installer(value):
    return "steamcmd" if value == "steam" else (value or "")


def effective_platforms(xml_text):
    """{platform: values} for every platform the XML supports."""
    root = ET.fromstring(xml_text)
    has_os, blocks = platform_blocks(root)
    result = {}
    for name in PLATFORMS:
        platform = blocks.get(name)
        if has_os and platform is None:
            continue
        mods = effective_mods(root, platform)
        values = {"installer": normal_installer(pick(root, platform, "installer")),
                  "rsync_source": pick(root, platform, "rsync_source") or "",
                  "rsync_protect": pick(root, platform, "rsync_protect") or "",
                  "post_install": pick(root, platform, "post_install") or "",
                  "ids": [m["installer_name"] or "" for m in mods], "steam_fields": any(m["installer_name"] or m["installer_login"] for m in mods)}
        for tag in MAINTAINED:
            node = platform.find(tag) if platform is not None and platform.find(tag) is not None else root.find(tag)
            values[tag] = canonical(node)
        result[name] = values
    return result


def _without_comments(script):
    """Drop shell (#) and batch (REM, ::) comment lines: a note that mentions rsync is not a download."""
    return "\n".join(line for line in script.splitlines()
                     if not re.match(r"\s*(#|::|rem\b)", line, re.I))


def downloads_a_game(script):
    script = _without_comments(script)
    return bool(DOWNLOAD_WORDS.search(script) or HTTP_WORDS.search(script))


def steam_problems(name, values, old_ids=None):
    """Steam IDs that are missing or not numeric. IDs the old text already had are not "reintroduced"."""
    if not values["ids"]:
        had_none = old_ids is not None and not old_ids
        return [] if had_none else [name + ": steamcmd without any mod entry, so no Steam application ID"]
    return [name + ": steamcmd with invalid Steam application ID '" + i + "'"
            for i in values["ids"] if not is_steam_app_id(i) and i not in (old_ids or [])]


def problems_for_new(xml_text):
    problems = []
    platforms = effective_platforms(xml_text)
    uses_steam = any(v["installer"] == "steamcmd" for v in platforms.values())
    for name, values in platforms.items():
        if values["installer"] == "steamcmd":
            problems += steam_problems(name, values)
        if values["installer"] == "rsync":
            problem = validate_rsync_source(values["rsync_source"], name)
            problems += [name + ": " + problem] if problem else []
            if values["steam_fields"] and not uses_steam:
                problems.append(name + ": rsync game carries Steam installer fields")
            if downloads_a_game(values["post_install"]):
                problems.append(name + ": post_install downloads game files for an rsync platform")
    return problems


def problems_for_refresh(old_text, new_text):
    old, new = effective_platforms(old_text), effective_platforms(new_text)
    problems = []
    for name, before in old.items():
        after = new.get(name)
        if after is None:
            problems.append(name + ": the platform was removed")
            continue
        for tag in ("installer", "rsync_source", "rsync_protect") + MAINTAINED:
            if before[tag] and before[tag] != after[tag]:
                problems.append(name + ": " + tag + " was removed or changed")
        if after["installer"] == "steamcmd":
            problems += steam_problems(name, after, before["ids"])
        if after["installer"] == "rsync" and after["post_install"] != before["post_install"] and downloads_a_game(after["post_install"]):
            problems.append(name + ": post_install downloads game files for an rsync platform")
    return problems


def refuse_unsafe_refresh(file_name, old_text, new_text):
    problems = problems_for_refresh(old_text, new_text)
    if problems:
        raise SystemExit(file_name + " not written, the refresh would damage the installation definition:\n  " + "\n  ".join(problems))


def refuse_unsafe_new(file_name, xml_text):
    problems = problems_for_new(xml_text)
    if problems:
        raise SystemExit(file_name + " not written:\n  " + "\n  ".join(problems))
