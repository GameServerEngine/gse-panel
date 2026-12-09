import gzip
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parent))  # python3 -I does not add the script folder
import audit_install as ai  # noqa: E402

ROOT = Path(__file__).resolve().parents[2]
FIXTURE = ROOT / "tests/fixtures/repository/games-listing-2026-12-03.txt.gz"

LISTING = """drwxr-xr-x          4,096 2026/12/03 00:21:25 .
drwxrwxr-x          4,096 2026/12/02 19:34:46 alpha
drwxrwxr-x          4,096 2026/12/02 19:34:46 alpha/linux
-rwxr-xr-x        100,000 2026/12/02 19:34:46 alpha/linux/bin/alpha_ded
drwxrwxr-x          4,096 2026/12/02 19:34:46 alpha/linux/bin
drwxrwxr-x          4,096 2026/12/02 19:34:46 beta
drwxrwxr-x          4,096 2026/12/02 19:34:46 beta/linux
-rw-r--r--          1,000 2026/12/02 19:34:46 beta/linux/readme.txt
drwxrwxr-x          4,096 2026/12/02 19:34:46 beta/windows
lrwxrwxrwx             20 2016/08/22 07:42:35 beta/windows/server.exe -> real server.exe
-rw-r--r--          1,000 2026/12/02 19:34:46 beta/windows/with space.txt
drwxrwxr-x          4,096 2026/12/02 19:34:46 unreal_tournament_99
drwxrwxr-x          4,096 2026/12/02 19:34:46 unreal_tournament_99/linux
-rwxr-xr-x        145,828 2026/12/02 19:34:46 unreal_tournament_99/linux/System/ucc-bin
"""


def write_xml(directory, name, body):
    (Path(directory) / (name + ".xml")).write_text('<?xml version="1.0"?><game_config><game_key>' + name + "</game_key>" + body + "</game_config>")


def audit_one(body, name="alpha"):
    with tempfile.TemporaryDirectory() as tmp:
        write_xml(tmp, name, body)
        files, rows = ai.audit_catalog(ai.Repository(LISTING), None, tmp)
    return {row["platform"]: row for row in rows}


class ListingTest(unittest.TestCase):
    def test_listing_parser_handles_links_spaces_and_gzip(self):
        repo = ai.Repository(LISTING)
        self.assertTrue(repo.has_package("alpha", "linux"))
        self.assertTrue(repo.has_file("beta", "windows", "server.exe"))
        self.assertTrue(repo.has_file("beta", "windows", "with space.txt"))
        self.assertFalse(repo.has_file("alpha", "linux", "bin"))
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "list.txt.gz"
            path.write_bytes(gzip.compress(LISTING.encode()))
            self.assertEqual(ai.Repository(ai.read_text(path)).keys, ["alpha", "beta", "unreal_tournament_99"])

    def test_fetch_listing_only_runs_a_read_only_listing(self):
        fake = subprocess.CompletedProcess([], 0, stdout=LISTING, stderr="")
        with tempfile.TemporaryDirectory() as tmp, mock.patch.object(ai.subprocess, "run", return_value=fake) as run:
            ai.fetch_listing(Path(tmp) / "out.txt")
            self.assertEqual(run.call_args[0][0], ["rsync", "--list-only", "-r", "rsync://files.vpn.isaserver.net/repository/games/"])
            self.assertEqual((Path(tmp) / "out.txt").read_text(), LISTING)


class SourceRuleTest(unittest.TestCase):
    CASES = [("rsync://files.vpn.isaserver.net/repository/games/alpha/linux/", "linux"),
             ("rsync://files.vpn.isaserver.net/repository/games/alpha/linux/", "windows"),
             ("rsync://files.vpn.isaserver.net/repository/games/alpha/linux", "linux"),
             ("rsync://user@files.vpn.isaserver.net/repository/games/alpha/linux/", "linux"),
             ("rsync://files.vpn.isaserver.net/repository/games/../linux/", "linux"),
             ("rsync://files.vpn.isaserver.net/repository/games/a%20b/linux/", "linux"),
             ("rsync://files.vpn.isaserver.net/repository/games/unreal_tournament_99/windows/", "windows"),
             ("", "linux")]

    def test_python_mirror_matches_the_panel_validator(self):
        php = "require 'includes/game_installation.php'; foreach (json_decode(file_get_contents('php://stdin'), true) as $c) { echo validate_rsync_source($c[0], $c[1]) === '' ? '1' : '0'; }"
        try:
            result = subprocess.run(["php", "-r", php], input=json.dumps(self.CASES), capture_output=True, text=True, cwd=ROOT, check=False)
        except FileNotFoundError:
            self.skipTest("php is not installed")
        expected = "".join("1" if ai.validate_rsync_source(s, o) == "" else "0" for s, o in self.CASES)
        self.assertEqual(result.stdout, expected)


class ClassificationTest(unittest.TestCase):
    def test_valid_steamcmd(self):
        rows = audit_one("<installer>steamcmd</installer><os><linux><exe>x</exe></linux></os><mods><mod><name>a</name><installer_name>740</installer_name></mod></mods>")
        self.assertEqual(rows["linux"]["class"], ai.VALID_STEAM)
        self.assertEqual(rows["windows"]["class"], ai.NO_PLATFORM)
        self.assertFalse(rows["windows"]["supported"])

    def test_steam_without_numeric_id_is_invalid(self):
        for ident in ("<installer_name>none</installer_name>", "", "<installer_name>0</installer_name>", "<installer_name>0740</installer_name>"):
            rows = audit_one("<installer>steamcmd</installer><mods><mod><name>a</name>" + ident + "</mod></mods>")
            self.assertEqual(rows["linux"]["class"], ai.INVALID, ident)

    def test_rsync_needs_package_and_executable_in_the_listing(self):
        source = "<rsync_source>rsync://files.vpn.isaserver.net/repository/games/alpha/linux/</rsync_source>"
        good = audit_one("<installer>rsync</installer>" + source + "<os><linux><exe>bin/alpha_ded</exe></linux></os>")
        self.assertEqual(good["linux"]["class"], ai.VALID_RSYNC)
        wrong_exe = audit_one("<installer>rsync</installer>" + source + "<os><linux><exe>alpha_ded</exe></linux></os>")
        self.assertEqual(wrong_exe["linux"]["class"], ai.INVALID)
        self.assertEqual(wrong_exe["linux"]["repository"]["executable_elsewhere"], ["bin/alpha_ded"])
        missing = audit_one("<installer>rsync</installer><rsync_source>rsync://files.vpn.isaserver.net/repository/games/nothing/linux/</rsync_source><os><linux><exe>x</exe></linux></os>")
        self.assertEqual(missing["linux"]["class"], ai.NO_PACKAGE)

    def test_rsync_without_a_valid_source_is_invalid_and_proposes_the_verified_package(self):
        rows = audit_one("<installer>rsync</installer><os><linux><exe>bin/alpha_ded</exe></linux></os>")
        self.assertEqual(rows["linux"]["class"], ai.INVALID)
        self.assertEqual(rows["linux"]["proposed_method"], "rsync")
        self.assertEqual(rows["linux"]["proposed_source"], "rsync://files.vpn.isaserver.net/repository/games/alpha/linux/")
        self.assertEqual(ai.validate_rsync_source(rows["linux"]["proposed_source"], "linux"), "")

    def test_platform_installer_overrides_the_root(self):
        body = ("<installer>steamcmd</installer><os><linux><installer>rsync</installer>"
                "<rsync_source>rsync://files.vpn.isaserver.net/repository/games/alpha/linux/</rsync_source><exe>bin/alpha_ded</exe></linux>"
                "<windows><exe>w.exe</exe></windows></os><mods><mod><name>a</name><installer_name>740</installer_name></mod></mods>")
        rows = audit_one(body)
        self.assertEqual(rows["linux"]["class"], ai.VALID_RSYNC)
        self.assertEqual(rows["windows"]["class"], ai.VALID_STEAM)

    def test_repository_key_alias_for_unreal_tournament(self):
        rows = audit_one("<os><linux><exe>ucc-bin</exe><exe_location>System</exe_location></linux></os>", "unreal_tournament")
        self.assertEqual(rows["linux"]["repository"]["key"], "unreal_tournament_99")
        self.assertTrue(rows["linux"]["repository"]["executable_verified"])

    def test_manual_legacy_and_custom(self):
        self.assertEqual(audit_one("<os><linux><exe>x</exe></linux></os>")["linux"]["class"], ai.MANUAL)
        self.assertEqual(audit_one("<os><linux><exe>x</exe><post_install>echo setting up</post_install></linux></os>")["linux"]["class"], ai.MANUAL)
        legacy = audit_one("<os><linux><exe>x</exe><post_install>wget http://example.invalid/a.zip\nunzip a.zip</post_install></linux></os>")
        self.assertEqual(legacy["linux"]["class"], ai.LEGACY)
        self.assertEqual(audit_one("<installer>smokinguns</installer><os><linux><exe>x</exe></linux></os>")["linux"]["class"], ai.LEGACY)

    def test_xml_without_os_section_counts_for_both_platforms(self):
        rows = audit_one("<installer>steamcmd</installer><mods><mod><name>a</name><installer_name>740</installer_name></mod></mods>")
        self.assertTrue(rows["linux"]["supported"] and rows["windows"]["supported"])

    def test_customer_data_candidates_come_from_config_files(self):
        rows = audit_one("<os><linux><exe>x</exe><console_log>logs/a.log</console_log><configuration_files><file description='c'>cfg/server.cfg</file></configuration_files></linux></os>")
        self.assertEqual(rows["linux"]["protect_candidates"], ["cfg/server.cfg", "logs/a.log"])


class CatalogTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        text = ai.read_text(FIXTURE)
        cls.report = ai.build_report(text, FIXTURE.name, "2026-12-03", None)

    def test_catalog_counts_match_the_specification(self):
        summary = self.report["summary"]
        self.assertEqual(summary["xml_files"], 229)
        self.assertEqual(summary["effective_configurations"], 339)
        self.assertEqual(summary["missing_platform_support"], 119)
        self.assertEqual(sum(summary["classification"].values()), 458)

    def test_every_xml_and_platform_has_exactly_one_class(self):
        pairs = [(r["xml"], r["platform"]) for r in self.report["rows"]]
        self.assertEqual(len(pairs), len(set(pairs)))
        self.assertTrue(all(r["class"] in ai.CLASSES for r in self.report["rows"]))

    def test_proposed_sources_always_pass_the_source_rule(self):
        for row in self.report["rows"]:
            if row.get("proposed_source"):
                self.assertEqual(ai.validate_rsync_source(row["proposed_source"], row["platform"]), "", row["xml"])

    def test_nine_known_invalid_xmls_are_marked(self):
        marked = {r["xml"][:-4] for r in self.report["rows"] if r.get("known_invalid_steam_xml")}
        self.assertEqual(marked, set(ai.KNOWN_INVALID_STEAM_XML))

    def test_migrated_platforms_audit_as_valid_rsync(self):
        migrated = {("urban_terror_4.xml", "linux"), ("urban_terror_4.xml", "windows"), ("factorio.xml", "linux"),
                    ("etlegacy.xml", "linux"), ("quakeworld.xml", "linux")}
        migrated |= self.MORE_MIGRATED
        by_key = {(r["xml"], r["platform"]): r for r in self.report["rows"]}
        for key in migrated:
            self.assertEqual(by_key[key]["class"], ai.VALID_RSYNC, key)
            self.assertTrue(by_key[key]["repository"]["executable_verified"], key)

    MORE_MIGRATED = {("unreal_tournament.xml", "linux"), ("teamspeak3.xml", "linux"), ("teamspeak3.xml", "windows")}

    def test_markdown_lists_the_summary(self):
        text = ai.markdown(self.report)
        self.assertIn("Effective platform configurations: 339", text)
        self.assertIn("urban_terror_4.xml", text)


if __name__ == "__main__":
    unittest.main()
