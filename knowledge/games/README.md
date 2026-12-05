# Bundled game knowledge

A snapshot of `GameServerEngine/game-configs`: `index.json` plus `<game_key>/facts.json` (schema 1).
It ships in every panel release and is the fallback when the live copy does not exist.

- The panel reads the live copy in `uploads/game_knowledge/` first, then this folder (`includes/game_knowledge.php`).
- The panel never writes here. The live copy is refreshed by the post-update step and by
  Admin > Assistant > "Update game knowledge".
- For a release build, refresh this folder with `php tools/knowledge_snapshot.php /path/to/game-configs`.
- `example_game` is a placeholder used by the tests; the snapshot script removes games that are no longer in the checkout.
