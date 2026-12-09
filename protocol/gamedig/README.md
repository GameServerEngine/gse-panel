# GameDig query tool

GameDig (https://github.com/gamedig/node-gamedig, MIT) runs next to LGSL and GameQ as a third way to query a game server.

- `gamedig.bundle.mjs` is GameDig bundled into one file. No `npm install` on the panel. Rebuild with `build.sh` (dev machine only).
- `query.mjs` is the command line wrapper: `node query.mjs --type counterstrike16 --host 1.2.3.4 --port 27015 --players`. It prints one JSON object.
- `gamedig_lib.php` is the PHP side: `gamedig_available()`, `gamedig_type_for_game()`, `gamedig_query()`. It never uses a shell and refuses anything that is not a plain type, host and port.
- `gamedig_types.php` maps each game XML `<game_key>` to a GameDig type. Mods use the base game's type. A game with no entry falls back on its LGSL / GameQ name (Steam and GoldSrc games use the generic `protocol-valve`).
- Needs `node` 18 or newer on the panel host. Without it GameDig reports "not available" and LGSL / GameQ carry on as before.

From the shell: `php scripts/gamedig_status.php --game cs2 --host 1.2.3.4 --port 27015` (the query port comes from the game XML), `--coverage`, `--list`.
In PHP: `query_server($server, array('provider' => 'gamedig'))` from `protocol/query.php`.
Test: `php includes/tests/gamedig_query_test.php` (uses a fake Steam server on localhost).
