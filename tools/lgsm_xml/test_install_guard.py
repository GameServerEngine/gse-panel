"""Proves that regenerating or refreshing game XML cannot damage installation definitions."""
from pathlib import Path
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parent))  # python3 -I does not add the script folder
import generate  # noqa: E402
import install_guard as guard  # noqa: E402
import install_steps  # noqa: E402
import update_existing  # noqa: E402

SRC = "rsync://files.vpn.isaserver.net/repository/games/alpha/linux/"
RSYNC_XML = """<game_config><game_key>alpha</game_key><installer>rsync</installer><game_name>A</game_name>
<os><linux><exe>a</exe><rsync_source>{src}</rsync_source><rsync_protect>
server.cfg
saves/
</rsync_protect><post_install>cp -n x.cfg server.cfg</post_install></linux></os>
<configuration_files><file description="c">server.cfg</file></configuration_files>
<mods><mod><name>none</name></mod></mods></game_config>""".format(src=SRC)
STEAM_XML = """<game_config><game_key>beta</game_key><installer>steamcmd</installer><game_name>B</game_name>
<os><linux><exe>b</exe></linux><windows><exe>b.exe</exe></windows></os>
<mods><mod><name>m</name><installer_name>740</installer_name></mod></mods></game_config>"""


class RefreshGuardTest(unittest.TestCase):
    def refresh(self, old, replace_from, replace_to):
        self.assertIn(replace_from, old)
        return guard.problems_for_refresh(old, old.replace(replace_from, replace_to))

    def test_harmless_edit_is_allowed(self):
        self.assertEqual(self.refresh(RSYNC_XML, "<exe>a</exe>", "<exe>a2</exe>"), [])

    def test_rsync_source_cannot_be_removed(self):
        problems = self.refresh(RSYNC_XML, "<rsync_source>" + SRC + "</rsync_source>", "")
        self.assertTrue(any("rsync_source" in p for p in problems))

    def test_rsync_protect_cannot_be_removed_or_changed(self):
        self.assertTrue(any("rsync_protect" in p for p in self.refresh(RSYNC_XML, "saves/", "")))

    def test_valid_rsync_game_cannot_become_steamcmd(self):
        problems = self.refresh(RSYNC_XML, "<installer>rsync</installer>", "<installer>steamcmd</installer>")
        self.assertTrue(any("installer" in p for p in problems))

    def test_platform_installer_override_cannot_be_removed(self):
        old = STEAM_XML.replace("<linux><exe>b</exe>", "<linux><exe>b</exe><installer>rsync</installer>")
        problems = self.refresh(old, "<installer>rsync</installer>", "")
        self.assertTrue(any(p.startswith("linux: installer") for p in problems))

    def test_full_game_download_cannot_enter_an_rsync_post_install(self):
        problems = self.refresh(RSYNC_XML, "cp -n x.cfg server.cfg", "wget http://example.invalid/game.zip; unzip game.zip")
        self.assertTrue(any("post_install downloads" in p for p in problems))

    def test_invalid_steam_id_cannot_be_introduced(self):
        problems = self.refresh(STEAM_XML, "<installer_name>740</installer_name>", "<installer_name>none</installer_name>")
        self.assertTrue(any("invalid Steam application ID" in p for p in problems))
        self.assertTrue(self.refresh(STEAM_XML, "<installer_name>740</installer_name>", ""))

    def test_old_invalid_id_that_stays_is_not_a_new_problem(self):
        old = STEAM_XML.replace("740", "none")
        self.assertEqual(guard.problems_for_refresh(old, old.replace("<exe>b</exe>", "<exe>b2</exe>")), [])

    def test_manually_maintained_configuration_cannot_be_removed(self):
        problems = self.refresh(RSYNC_XML, '<configuration_files><file description="c">server.cfg</file></configuration_files>', "")
        self.assertTrue(any("configuration_files" in p for p in problems))

    def test_platform_cannot_disappear(self):
        problems = self.refresh(STEAM_XML, "<windows><exe>b.exe</exe></windows>", "")
        self.assertTrue(any("platform was removed" in p for p in problems))

    def test_update_existing_refuses_to_write_an_unsafe_edit(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "alpha.xml"
            path.write_text(RSYNC_XML)
            edit = update_existing.FileEdit(path)
            edit.replace("<installer>rsync</installer>", "<installer>steamcmd</installer>", "test")
            with self.assertRaises(SystemExit):
                edit.save()
            self.assertEqual(path.read_text(), RSYNC_XML)


class NewXmlGuardTest(unittest.TestCase):
    def test_valid_definitions_pass(self):
        self.assertEqual(guard.problems_for_new(RSYNC_XML), [])
        self.assertEqual(guard.problems_for_new(STEAM_XML), [])

    def test_steamcmd_needs_a_numeric_id(self):
        self.assertTrue(guard.problems_for_new(STEAM_XML.replace("740", "none")))
        self.assertTrue(guard.problems_for_new(STEAM_XML.replace("<installer_name>740</installer_name>", "")))

    def test_rsync_needs_a_valid_source_for_its_platform(self):
        self.assertTrue(guard.problems_for_new(RSYNC_XML.replace("alpha/linux/", "alpha/windows/")))
        self.assertTrue(guard.problems_for_new(RSYNC_XML.replace("<rsync_source>" + SRC + "</rsync_source>", "")))

    def test_rsync_game_carries_no_steam_fields_and_no_download(self):
        self.assertTrue(guard.problems_for_new(RSYNC_XML.replace("<mods><mod><name>none</name>", "<mods><mod><name>none</name><installer_name>740</installer_name>")))
        self.assertTrue(guard.problems_for_new(RSYNC_XML.replace("cp -n x.cfg server.cfg", "curl -O http://example.invalid/a.tar")))


class GeneratorTest(unittest.TestCase):
    def game(self, **extra):
        linux = {"exe": "a", "exe_location": "", "template": "-p %PORT%", "conversion": generate.FixedConversion("-p %PORT%", {}, [])}
        game = {"key": "alpha", "name": "Alpha", "steam": False, "installer": None, "mod": {"key": "default", "name": "Default"},
                "linux": linux, "windows": None, "notes": [], "source": "test"}
        game.update(extra)
        return game

    def test_platform_installer_override_is_written(self):
        game = self.game(steam=True, mod={"key": "default", "name": "Default", "installer_name": "740", "installer_login": "anonymous"})
        game["linux"].update({"installer": "rsync", "rsync_source": SRC, "rsync_protect": ["server.cfg", "saves/"]})
        game["windows"] = {"exe": "a.exe", "exe_location": "", "template": "-p %PORT%", "conversion": generate.FixedConversion("-p %PORT%", {}, [])}
        text = generate.game_xml(game)
        self.assertIn("<installer>steamcmd</installer>", text)
        self.assertIn("<installer>rsync</installer>", text)
        self.assertIn("<rsync_source>" + SRC + "</rsync_source>", text)
        self.assertIn("<rsync_protect>\nserver.cfg\nsaves/\n", text)
        self.assertEqual(guard.problems_for_new(text), [])

    def test_a_game_is_never_steamcmd_and_rsync_at_the_same_time(self):
        with self.assertRaises(ValueError):
            generate.game_xml(self.game(steam=True, installer="rsync"))

    def test_rsync_game_has_no_steam_installer_tag(self):
        text = generate.game_xml(self.game(installer="rsync"))
        self.assertIn("<installer>rsync</installer>", text)
        self.assertNotIn("steamcmd", text)
        self.assertNotIn("installer_name", text)


@unittest.skipUnless(Path("/tmp/LinuxGSM/lgsm/config-default/config-lgsm").is_dir(), "needs a LinuxGSM checkout in /tmp/LinuxGSM")
class RegenerationTest(unittest.TestCase):
    def regenerate(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        old = sys.argv
        sys.argv = ["generate.py", "/tmp/LinuxGSM", str(Path(tmp.name) / "none.json"), tmp.name]
        try:
            generate.main()
        finally:
            sys.argv = old
        return Path(tmp.name)

    def test_rsync_games_regenerate_as_rsync_without_a_download(self):
        folder = self.regenerate()
        for short, key in (("etl", "etlegacy"), ("qw", "quakeworld")):
            text = (folder / (key + ".xml")).read_text()
            package = install_steps.REPOSITORY_PACKAGES[short]
            self.assertIn("<installer>rsync</installer>", text)
            self.assertIn(package["linux_source"], text)
            self.assertNotIn("steamcmd", text)
            self.assertNotIn("curl", text)
            self.assertNotIn("github_asset", text)
            for path in package["protect"]:
                self.assertIn(path + "\n", text)

    def test_no_generated_game_has_an_invalid_steam_id(self):
        folder = self.regenerate()
        for file in folder.glob("*.xml"):
            self.assertEqual(guard.problems_for_new(file.read_text()), [], file.name)

    def test_an_existing_file_is_not_overwritten(self):
        folder = self.regenerate()
        marker = folder / "etlegacy.xml"
        marker.write_text("manual")
        old = sys.argv
        sys.argv = ["generate.py", "/tmp/LinuxGSM", str(folder / "none.json"), str(folder)]
        try:
            generate.main()
        finally:
            sys.argv = old
        self.assertEqual(marker.read_text(), "manual")


class CatalogRulesTest(unittest.TestCase):
    """The XML shipped in the panel obeys the same rules for every platform that is installed by rsync."""

    def test_every_rsync_platform_in_the_catalog_is_valid(self):
        root = Path(__file__).resolve().parents[2] / "modules/config_games/server_configs"
        for file in sorted(root.glob("*.xml")):
            for name, values in guard.effective_platforms(file.read_text()).items():
                if values["installer"] == "rsync" and values["rsync_source"]:
                    problems = [p for p in guard.problems_for_new(file.read_text()) if p.startswith(name + ":")]
                    self.assertEqual(problems, [], file.name)


class CommentTest(unittest.TestCase):
    def test_comment_mentioning_rsync_is_not_a_download(self):
        self.assertFalse(guard.downloads_a_game("# files come from rsync\n[ -f a ] || cp b a\n"))
        self.assertFalse(guard.downloads_a_game("REM rsync note\n:: curl note\ncopy a b\n"))

    def test_real_downloads_are_still_caught(self):
        self.assertTrue(guard.downloads_a_game("# note\nwget http://x/y.tgz\n"))
        self.assertTrue(guard.downloads_a_game("cp a b\ncurl -O x\n"))
        self.assertTrue(guard.downloads_a_game("rsync -a src dst\n"))


if __name__ == "__main__":
    unittest.main()
