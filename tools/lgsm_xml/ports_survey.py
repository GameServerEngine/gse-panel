#!/usr/bin/env python3
"""Which ports does every LinuxGSM game use, and does our game XML keep them in its 100-port block?

    python3 tools/lgsm_xml/ports_survey.py /tmp/LinuxGSM modules/config_games/server_configs docs/audits/lgsm-ports

A server gets a block of 100 ports whose first port is the game port; every other port the game
uses has to be the game port plus a small offset (<reserve_ports> in the game XML), and the panel
writes that port into the game's config file on every start (<replace_texts>, key = the reserve id).

For each LinuxGSM game this reads the ports LinuxGSM lists (modules/info_messages.sh), where each
one comes from (modules/info_game.sh and the game's _default.cfg) and what our game XML does, and
sorts every port into one of these:

  game port            the port the game is reached on
  inherent             the game itself uses game port + N (LinuxGSM computes it that way), nothing to set
  needs a slot         a separate setting (start line or a config file); the XML must reserve a port
                       in the block and hand it to the game
  covered              the XML already does that
  NOT COVERED          the game keeps its own default for this port: it can fall outside the block or
                       collide with a second server of the same game on the host

This is a reading of shell scripts, so a line it cannot read is reported as 'unknown', never guessed.
Writes <prefix>.json and <prefix>.md.
"""
import glob
import json
import os
import re
import sys
import xml.etree.ElementTree as ET

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from game_list import EXISTING, NEW  # noqa: E402

BLOCK = 100
PORT_VAR = re.compile(r'(^port\d*$|port$)')
SEVERITY = ['NOT COVERED', 'unknown', 'offset differs', 'outside block', 'covered', 'inherent', 'game port']


def unquote(v):
    v = v.strip()
    while len(v) >= 2 and v[0] == v[-1] and v[0] in '"\'':
        v = v[1:-1]
    return v


def read_defaults(path):
    out = {}
    for line in open(path, errors='replace'):
        m = re.match(r'^(\w+)=(.*)$', line.strip())
        if m:
            out[m.group(1)] = unquote(m.group(2).split(' #')[0])
    return out


def evaluate(expr, env):
    """expr from a shell assignment -> ('abs', n) | ('off', n) | None. 'off' is relative to the game port."""
    expr = unquote(expr)
    if re.fullmatch(r'\d+', expr):
        return ('abs', int(expr))
    m = re.fullmatch(r'\$\{(\w+)\}', expr)
    if m:
        return env.get(m.group(1))
    m = re.fullmatch(r'\$\(\(\s*\$?\{?(\w+)\}?\s*([+-])\s*(\d+)\s*\)\)', expr)
    if m and env.get(m.group(1)):
        kind, n = env[m.group(1)]
        return (kind, n + int(m.group(3)) if m.group(2) == '+' else n - int(m.group(3)))
    return None


def dispatch_table(text, prefix):
    """[(shortnames, engines, function)] in file order for 'if [ "${shortname}" == "x" ]; then fn_info_..._y'."""
    lines = text.split('\n')
    table = []
    for i, line in enumerate(lines):
        m = re.match(r'^\s*(?:if|elif)\s+\[(.*)\];?\s*then\s*$', line)
        if not m or ('shortname' not in m.group(1) and 'engine' not in m.group(1)):
            continue
        j = i + 1
        while j < len(lines) and not lines[j].strip():
            j += 1
        f = re.match(r'^\s*(' + prefix + r'\w+)\b', lines[j]) if j < len(lines) else None
        if not f:
            continue
        shorts = re.findall(r'shortname\}?"?\s*==\s*"([^"]+)"', m.group(1))
        engines = re.findall(r'engine\}?"?\s*==\s*"([^"]+)"', m.group(1))
        table.append((shorts, engines, f.group(1)))
    return table


def pick(table, short, engine, bodies=None):
    for shorts, engines, fn in table:
        if bodies is not None and fn not in bodies:
            continue
        if short in shorts or (engine and engine in engines):
            return fn
    return None


def functions(text):
    """name -> body for every 'name() {' at the start of a line."""
    out = {}
    for m in re.finditer(r'^(\w+)\(\)\s*\{\n(.*?)^\}', text, re.S | re.M):
        out[m.group(1)] = m.group(2)
    return out


def lgsl_table(panel_root):
    path = os.path.join(panel_root, 'protocol/lgsl/lgsl_protocol.php')
    out = {}
    if not os.path.exists(path):
        return out
    text = open(path, errors='replace').read()
    for m in re.finditer(r'case "(\w+)"\s*:\s*\$c_to_q = (-?\d+);\s*\$c_def = (\d+);\s*\$q_def = (\d+);\s*\$c_to_s = (-?\d+);', text):
        out[m.group(1)] = {'c_to_q': int(m.group(2)), 'c_def': int(m.group(3)), 'q_def': int(m.group(4))}
    return out


def norm(name):
    return re.sub(r'[^a-z0-9]', '', name.lower())


SYNONYMS = [('sourcetv', 'tv'), ('http', 'web', 'webadmin', 'webinterface', 'dashboard', 'webserver'), ('rcon', 'remote'), ('query', 'qry'), ('steam',), ('client',)]


def stem(name):
    n = norm(name)
    n = n[:-4] if n.endswith('port') else n
    for group in SYNONYMS:
        if n in group:
            return group[0]
    return n


def same_port_name(a, b):
    x, y = stem(a), stem(b)
    return bool(x) and x == y


def read_panel(xml_dir, key):
    path = os.path.join(xml_dir, key + '.xml')
    if not os.path.exists(path):
        return None
    root = ET.parse(path).getroot()
    sections = list(root.find('os')) if root.find('os') is not None else [root]
    out = {'file': key + '.xml', 'protocol': (root.findtext('protocol') or '').strip(),
           'query_name': (root.findtext('lgsl_query_name') or root.findtext('gameq_query_name') or '').strip(), 'os': {}}
    for sec in sections:
        name = sec.tag if sec is not root else 'default'
        reserve = {}
        for p in sec.findall('./reserve_ports/port'):
            n = int((p.text or '0').strip() or 0)
            reserve[p.get('id')] = -n if p.get('type') == 'subtract' else n
        texts = [{'key': t.get('key'), 'var': (t.findtext('var') or '').strip(), 'default': (t.findtext('default') or '').strip()}
                 for t in sec.findall('./replace_texts/text')]
        fields = [{'key': f.get('key'), 'var': (f.findtext('var') or '').strip(), 'default_value': (f.findtext('default_value') or '').strip()}
                  for f in sec.findall('./custom_fields/field')]
        cli = (sec.findtext('cli_template') or '')
        if not cli.strip() and not texts and not reserve:
            continue  # this OS is not offered for the game
        out['os'][name] = {'any_port_token': bool(re.search(r'%(IP_)?PORT%', ET.tostring(sec, encoding='unicode'))), 'reserve': reserve, 'texts': texts, 'port_fields': [f for f in fields if 'port' in (f['var'] + f['key']).lower()],
                           'cli': cli, 'cli_literals': re.findall(r'(?<![\w%.])(\d{4,5})(?![\w%.])', re.sub(r'%\w+%', ' ', cli))}
    return out


def classify(port, section, short_default_port):
    """One LinuxGSM port against one OS section of our XML -> (status, note)."""
    var, kind, value, cfgkey = port['var'], port['kind'], port['value'], port.get('config_key')
    reserve, texts, cli = section['reserve'], section['texts'], section['cli']
    used = lambda rid: ('%' + rid + '%') in cli or any(t['key'] == rid for t in texts)
    if var == 'port':
        ok = bool(re.search(r'%(IP_)?PORT%', cli)) or any(t['key'] == 'port' for t in texts) or section['any_port_token']
        return ('game port', '') if ok else ('NOT COVERED', 'the XML never hands the game port to the game')
    if value == ('off', 0):
        return ('game port', 'same port as the game port')
    if kind == 'derived':
        k = value[1]
        return ('inherent', '+%d' % k) if 0 < k < BLOCK else ('outside block', 'game uses game port %+d by itself' % k)
    # a separate setting: start line or config file; look for a reserved port that is handed to the game
    matches = [rid for rid in reserve if same_port_name(rid, var) and used(rid)]
    if not matches and cfgkey:
        for t in texts:
            if norm(cfgkey) in norm(t['var'] + t['default']) and (t['key'] in reserve or t['key'] in ('port', 'query_port')):
                matches = [t['key']]
                break
    if not matches and var == 'queryport':
        if 'query_port' in [t['key'] for t in texts] or any(re.fullmatch(r'QUERY_?PORT', r, re.I) for r in reserve):
            matches = [r for r in reserve if re.fullmatch(r'QUERY_?PORT', r, re.I)] or ['query_port']
    if matches:
        offs = [reserve[m] for m in matches if m in reserve]
        bad = [o for o in offs if not 0 < o < BLOCK]
        return ('outside block', 'reserve offset %s' % bad) if bad else ('covered', '+%s' % ','.join(str(o) for o in offs) if offs else 'config rule')
    if kind in ('config', 'cli'):
        ref = 'default %s' % (value[1] if value and value[0] == 'abs' else '?')
        return ('NOT COVERED', '%s keeps its own %s (%s)' % (var, 'config setting' if kind == 'config' else 'start line value', ref))
    return ('unknown', 'cannot tell where %s gets its value' % var)


def main():
    lgsm, xml_dir, prefix = sys.argv[1:4]
    panel_root = os.path.dirname(os.path.dirname(os.path.abspath(xml_dir.rstrip('/'))))
    info_game = open(os.path.join(lgsm, 'lgsm/modules/info_game.sh'), errors='replace').read()
    info_msgs = open(os.path.join(lgsm, 'lgsm/modules/info_messages.sh'), errors='replace').read()
    g_fns, m_fns = functions(info_game), functions(info_msgs)
    g_table, m_table = dispatch_table(info_game, 'fn_info_game_'), dispatch_table(info_msgs, 'fn_info_messages_')
    m_with_ports = {n for n, b in m_fns.items() if 'fn_port ' in b}
    lgsl = lgsl_table(panel_root)
    keymap = {s: k for s, k in EXISTING.items()}
    for s, (k, _n) in NEW.items():
        keymap.setdefault(s, [k])
    games = []
    for d in sorted(glob.glob(os.path.join(lgsm, 'lgsm/config-default/config-lgsm/*server'))):
        cfg = os.path.join(d, '_default.cfg')
        if not os.path.exists(cfg):
            continue
        df = read_defaults(cfg)
        short, engine = df.get('shortname', os.path.basename(d)[:-6]), df.get('engine', '')
        env = {}
        for k, v in df.items():
            if PORT_VAR.search(k):
                e = evaluate(v, env)
                if e:
                    env[k] = e
        gport = env.get('port')
        gdefault = gport[1] if gport and gport[0] == 'abs' else None
        env['port'] = ('off', 0)
        msg_fn = pick(m_table, short, engine, m_with_ports)
        game_fn = pick(g_table, short, engine)
        body_g = g_fns.get(game_fn, '') if game_fn else ''
        kinds, cfgkeys = {}, {}
        for m in re.finditer(r'^\s*(\w+)="(.*)"\s*$', body_g, re.M):
            var, expr = m.group(1), m.group(2)
            if not PORT_VAR.search(var):
                continue
            alias = re.match(r'\$\{(\w+):-', expr)
            if alias and alias.group(1) == var:
                continue  # keeps its own value from the config file or _default.cfg
            e = evaluate('${%s}' % alias.group(1), env) if alias else evaluate(expr, env)
            if e:
                env[var] = e
                kinds[var] = 'derived' if e[0] == 'off' else 'abs'
        for m in re.finditer(r'^\s*fn_info_game_\w+\s+"(\w*port\w*)"\s+"([^"]*)"', body_g, re.M):
            kinds[m.group(1)] = 'config'
            q = re.findall(r"name='(\w+)'", m.group(2)) or re.findall(r'\w+', m.group(2))
            cfgkeys[m.group(1)] = q[-1] if q else ''
        start = df.get('startparameters', '')
        ports = []
        for m in re.finditer(r'fn_port\s+"([^"]+)"\s+(\w+)\s+(\w+)', m_fns.get(msg_fn, '') if msg_fn else ''):
            label, var, proto = m.groups()
            if label == 'header' or var == 'header':
                continue
            val = env.get(var)
            kind = kinds.get(var) or ('derived' if val and val[0] == 'off' else None)
            if kind is None and var in df and re.search(r'\$\{?' + var + r'\b', start):
                kind = 'cli'
            if kind is None and var in df:
                kind = 'cli'
            if val and val[0] == 'abs' and gdefault is not None:
                delta = val[1] - gdefault
            else:
                delta = val[1] if val and val[0] == 'off' else None
            ports.append({'label': label, 'var': var, 'proto': proto, 'kind': kind, 'value': val, 'delta_from_default_game_port': delta,
                          'config_key': cfgkeys.get(var, '')})
        keys = keymap.get(short, [])
        keys = keys if isinstance(keys, (list, tuple)) else [keys]
        row = {'lgsm': short, 'name': df.get('gamename', ''), 'engine': engine, 'game_keys': keys, 'info_messages_fn': msg_fn,
               'info_game_fn': game_fn, 'default_game_port': gdefault, 'ports': ports, 'panel': []}
        worst = 'game port'
        if not msg_fn:
            row['verdict'] = 'unparsed'
        elif not keys or not any(read_panel(xml_dir, k) for k in keys):
            row['verdict'] = 'no game XML'
        else:
            for k in keys:
                p = read_panel(xml_dir, k)
                if not p:
                    continue
                entry = {'game_key': k, 'file': p['file'], 'query_name': p['query_name'], 'lgsl': lgsl.get(p['query_name']), 'os': {}}
                for osn, sec in p['os'].items():
                    res = []
                    for port in ports:
                        status, note = classify(port, sec, gdefault)
                        res.append({'var': port['var'], 'status': status, 'note': note})
                        if SEVERITY.index(status) < SEVERITY.index(worst):
                            worst = status
                    entry['os'][osn] = {'ports': res, 'reserve': sec['reserve'], 'port_fields': sec['port_fields'], 'cli_literals': sec['cli_literals']}
                row['panel'].append(entry)
            row['verdict'] = worst
        games.append(row)
    json.dump({'lgsm_games': len(games), 'games': games}, open(prefix + '.json', 'w'), indent=1, default=list)
    counts = {}
    for g in games:
        counts[g['verdict']] = counts.get(g['verdict'], 0) + 1
    md = ['# LinuxGSM ports vs our game XML', '', 'Generated by `tools/lgsm_xml/ports_survey.py` from a LinuxGSM checkout. A server gets %d ports; the game port is the first.' % BLOCK, '',
          '## Summary', '', '| Verdict | Games |', '| --- | --- |'] + ['| %s | %d |' % (k, counts[k]) for k in sorted(counts, key=lambda x: (SEVERITY + ['no game XML', 'unparsed']).index(x) if x in SEVERITY + ['no game XML', 'unparsed'] else 99)]
    md += ['', '## Games that need work (NOT COVERED, outside block, unknown)', '', '| LinuxGSM | Game | XML | Problem ports |', '| --- | --- | --- | --- |']
    for g in games:
        if g['verdict'] not in ('NOT COVERED', 'outside block', 'unknown', 'offset differs'):
            continue
        probs = []
        for e in g['panel']:
            for osn, o in e['os'].items():
                for r in o['ports']:
                    if r['status'] in ('NOT COVERED', 'outside block', 'unknown', 'offset differs'):
                        probs.append('%s (%s): %s %s' % (r['var'], osn[:3], r['status'], r['note']))
        md.append('| %s | %s | %s | %s |' % (g['lgsm'], g['name'], ', '.join(e['file'] for e in g['panel']), '; '.join(sorted(set(probs)))[:300]))
    md += ['', '## Not checked', '']
    for g in games:
        if g['verdict'] in ('no game XML', 'unparsed'):
            md.append('- `%s` %s: %s' % (g['lgsm'], g['name'], g['verdict']))
    open(prefix + '.md', 'w').write('\n'.join(md) + '\n')
    print(json.dumps(counts, indent=1))


if __name__ == '__main__':
    main()
