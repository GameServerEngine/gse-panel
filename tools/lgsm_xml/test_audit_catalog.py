import json
from pathlib import Path
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parent))  # python3 -I does not add the script folder
from audit_catalog import audit, ServerLinks  # noqa: E402


class CatalogAuditTest(unittest.TestCase):
    def test_website_parser_uses_stable_identifiers(self):
        parser = ServerLinks()
        parser.feed('<a href="/servers/luantiserver/"><span>Luanti</span> <code>luantiserver</code></a>'
                    '<a href="/servers/cs2server/">Counter-Strike 2 <code>cs2server</code></a>')
        self.assertEqual(parser.games, {"luanti": "Luanti", "cs2": "Counter-Strike 2"})

    def test_unknown_new_game_is_not_hidden_by_saved_mapping(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "modules/config_games/server_configs").mkdir(parents=True)
            report = audit({"games": {"newgame": "New game", "luanti": "Luanti"}}, root)
            self.assertEqual(report["summary"]["missing_or_no_linux"], ["luanti", "newgame"])
            self.assertIsNone(report["summary"]["missing_imported"])

    def test_database_stage_and_artwork_stage_are_separate(self):
        root = Path(__file__).resolve().parents[2]
        snapshot = {"database_verified": True, "database": {"luanti.xml": [{"home_cfg_id": 123}]},
                    "admin_catalog": [{"home_cfg_id": 123}], "offers": [], "storefront": [], "availability": [],
                    "artwork": {"configurations": [{"xml_file": "luanti.xml", "valid": False, "matched_image": ""}]}}
        report = audit({"games": {"luanti": "Luanti"}}, root, snapshot)
        row = report["games"][0]
        self.assertTrue(row["imported"])
        self.assertTrue(row["admin_catalog"])
        self.assertFalse(row["commercial_offer"])
        self.assertFalse(row["storefront"])
        self.assertFalse(row["valid_image"])
        self.assertEqual(report["summary"]["missing_imported"], [])
        self.assertEqual(report["summary"]["missing_commercial_offer"], ["luanti"])
        self.assertIsNone(row["xml_schema_valid"])

    def test_dated_reference_accounts_for_all_currently_observed_games(self):
        root = Path(__file__).resolve().parents[2]
        reference = json.loads((root / "docs/audits/linuxgsm-2026-11-30-reference.json").read_text())
        report = audit(reference, root)
        self.assertEqual(report["summary"]["linuxgsm_games"], 148)
        self.assertEqual(report["summary"]["matching_linuxgsm_games"], 148)
        self.assertEqual(report["summary"]["mapped_xml_rows"], 152)


if __name__ == "__main__":
    unittest.main()
