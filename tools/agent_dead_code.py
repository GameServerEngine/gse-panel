#!/usr/bin/env python3
"""
Finds dead code in the two agents' agent_core.pl: functions nothing calls (nor a test), functions only a test calls, constants nothing uses, and
statements after an unconditional `return`. It counts every identifier in the agents' Perl, shell and PowerShell files, so a function that is only
named in its own definition is dead. Exit 1 when it finds anything that is not in KNOWN.

    python3 tools/agent_dead_code.py            [--linux PATH] [--windows PATH] [--json out.json]

Run it after removing code: removing a function can leave the ones it called with no caller. Dynamic calls (&$name, ->can) would hide a caller
from this check; grep for them before deleting anything it reports (the agents have none today).
"""
import argparse, json, os, re, sys
def files(root, exts):
    out = []
    for d, dirs, fs in os.walk(root):
        dirs[:] = [x for x in dirs if x not in ('.git', '.devplus', 'node_modules', 'Perl', 'perl', 'lib', 'Crypt', 'GSE', 'fixtures')]
        for f in fs:
            if f.endswith(exts): out.append(os.path.join(d, f))
    return out
def strip_comments(t):
    return '\n'.join(l for l in t.split('\n') if not l.lstrip().startswith('#'))
def analyse(root, core):
    code_files = [f for f in files(root, ('.pl', '.pm', '.sh', '.ps1')) if '/tests/' not in f]
    test_files = [f for f in files(root, ('.pl', '.pm', '.sh', '.t')) if '/tests/' in f]
    code = {f: strip_comments(open(f, errors='replace').read()) for f in code_files}
    tests = {f: strip_comments(open(f, errors='replace').read()) for f in test_files}
    from collections import Counter
    tok = re.compile(r'[A-Za-z0-9_]+')
    cnt = Counter(); tcnt = Counter()
    for t in code.values(): cnt.update(tok.findall(t))
    for t in tests.values(): tcnt.update(tok.findall(t))
    alltext = ''
    src = open(core, errors='replace').read()
    lines = src.split('\n')
    defs = [(m.group(1), i) for i, l in enumerate(lines) for m in [re.match(r'^\s*sub\s+([A-Za-z0-9_:]+)', l)] if m]
    unref, tests_only = [], []
    for name, i in defs:
        n = cnt[name]
        if n <= 1:                                   # only its own definition
            t = tcnt[name]
            (tests_only if t else unref).append((name, i + 1))
    consts = re.findall(r'use constant\s+([A-Z0-9_]+)\s*=>', src)
    unused_consts = [c for c in consts if cnt[c] <= 1]
    # unreachable statements after an unconditional return at the sub's top level (depth 1)
    unreachable = []
    for name, start in defs:
        depth = 0; seen_ret = None; j = start
        while j < len(lines):
            l = lines[j]; s = l.strip()
            if j > start and re.match(r'^\s*sub\s', l) and depth <= 1: break
            opens = l.count('{') - l.count('}')
            if depth == 1 and seen_ret is None and re.match(r'^\s*return\b[^;{]*;\s*(#.*)?$', l) and not re.search(r'\b(if|unless|for|foreach|while)\b', s.split('return', 1)[1] if 'return' in s else ''):
                seen_ret = j
            elif depth == 1 and seen_ret is not None and s and s != '}' and not s.startswith('#') and not re.match(r'^\s*sub\s', l):
                unreachable.append((name, seen_ret + 1, j + 1)); break
            depth += opens
            if depth <= 0 and j > start and '}' in l and seen_ret is None: break
            if depth <= 0 and j > start: break
            j += 1
    return dict(unref=unref, tests_only=tests_only, unused_consts=unused_consts, unreachable=unreachable, subs=len(defs))

# Kept on purpose: the code that reports status changes to the panel as agent events. Nothing calls it today and it has to be reconnected, not deleted.
KNOWN = {'record_server_state_transition', 'write_status_hint', 'read_status_hint'}


def main():
    here = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    ap = argparse.ArgumentParser()
    ap.add_argument('--linux', default=os.environ.get('GSE_AGENT_LINUX', os.path.join(os.path.dirname(here), 'gse-agent-linux')))
    ap.add_argument('--windows', default=os.environ.get('GSE_AGENT_WINDOWS', os.path.join(os.path.dirname(here), 'gse-agent-windows')))
    ap.add_argument('--json')
    a = ap.parse_args()
    roots = {'linux': (a.linux, os.path.join(a.linux, 'agent_core.pl')), 'windows': (a.windows, os.path.join(a.windows, 'AgentScripts', 'agent_core.pl'))}
    res = {k: analyse(*v) for k, v in roots.items()}
    if a.json:
        json.dump(res, open(a.json, 'w'))
    bad = 0
    for k, r in res.items():
        unref = [(n, l) for n, l in r['unref'] if n not in KNOWN]
        tests_only = [(n, l) for n, l in r['tests_only'] if n not in KNOWN]
        known = [n for n, l in r['unref'] + r['tests_only'] if n in KNOWN]
        print('%s: %d functions | never called: %s | only tests call: %s | unused constants: %s | after a return: %s | kept on purpose: %s' % (
            k, r['subs'], ', '.join('%s@%d' % x for x in unref) or '-', ', '.join(n for n, l in tests_only) or '-', ', '.join(r['unused_consts']) or '-',
            ', '.join('%s (from line %d)' % (n, b) for n, a_, b in r['unreachable']) or '-', ', '.join(known) or '-'))
        bad += len(unref) + len(tests_only) + len(r['unused_consts']) + len(r['unreachable'])
    print('OK: no dead code beyond what is kept on purpose.' if not bad else 'DEAD CODE FOUND (%d).' % bad)
    return 1 if bad else 0


if __name__ == '__main__':
    sys.exit(main())
