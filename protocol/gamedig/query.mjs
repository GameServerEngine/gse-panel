// GameDig command line wrapper for the panel. One JSON object on stdout, always, exit code 0 when the query ran
// (online or not) and 2 for a usage error.
//   node query.mjs --type cs2 --host 1.2.3.4 --port 27015 [--timeout 3000] [--attempts 1] [--given-port-only] [--players]
//   node query.mjs --list                 every GameDig type id with its name and protocol
//   node query.mjs --has <type>           {"supported":true|false}
import { GameDig, games, protocols } from './gamedig.bundle.mjs';

const args = process.argv.slice(2);
const opt = (name, def = null) => { const i = args.indexOf('--' + name); return i >= 0 && i + 1 < args.length ? args[i + 1] : def; };
const flag = (name) => args.includes('--' + name);
const out = (o, code = 0) => { process.stdout.write(JSON.stringify(o) + '\n'); process.exit(code); };

const known = (type) => typeof type === 'string' && (Object.prototype.hasOwnProperty.call(games, type)
	|| (type.startsWith('protocol-') && Object.prototype.hasOwnProperty.call(protocols, type.slice(9)))
	|| Object.values(games).some((g) => g.extra && g.extra.old_id === type));

if (flag('list')) {
	out(Object.entries(games).map(([id, g]) => ({ id, name: g.name, protocol: g.options.protocol, port: g.options.port })));
}
if (opt('has') !== null) {
	out({ supported: known(opt('has')) });
}

const type = opt('type'), host = opt('host'), port = parseInt(opt('port', '0'), 10);
if (!type || !host || !(port > 0 && port < 65536)) {
	out({ success: false, online: false, error: 'usage: --type <id> --host <ip|name> --port <port>' }, 2);
}
if (!known(type)) {
	out({ success: false, online: false, type, error: 'unknown GameDig type: ' + type });
}

const started = Date.now();
try {
	const r = await GameDig.query({
		type, host, port,
		givenPortOnly: flag('given-port-only'),
		maxAttempts: parseInt(opt('attempts', '1'), 10),
		socketTimeout: parseInt(opt('timeout', '3000'), 10),
		attemptTimeout: parseInt(opt('timeout', '3000'), 10) * 2,
		requestRules: false,
	});
	const players = (r.players || []).map((p) => ({ name: String(p.name ?? ''), score: p.raw && p.raw.score !== undefined ? p.raw.score : (p.score ?? 0), time: p.raw && p.raw.time !== undefined ? p.raw.time : '', ping: p.ping ?? 0 }));
	out({
		success: true, online: true, type, name: r.name ?? '', map: r.map ?? '', password: !!r.password,
		players: Array.isArray(r.players) ? r.players.length : 0, maxplayers: r.maxplayers ?? 0,
		bots: Array.isArray(r.bots) ? r.bots.length : 0, ping: r.ping ?? (Date.now() - started),
		connect: r.connect ?? '', player_list: flag('players') ? players : [], raw_keys: Object.keys(r.raw || {}),
		version: (r.raw && (r.raw.version || r.raw.game)) ? String(r.raw.version || r.raw.game) : '',
	});
} catch (e) {
	out({ success: true, online: false, type, error: String(e && e.message ? e.message : e), elapsed_ms: Date.now() - started });
}
