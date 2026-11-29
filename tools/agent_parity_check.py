#!/usr/bin/env python3
"""
Compares the Linux and the Windows agent and fails when they drift further apart.

Owner rule: the two agents behave the same toward the panel and differ only where the operating system forces it
(for example how the server start script is written). This check makes that measurable and keeps it from getting worse.

    python3 tools/agent_parity_check.py                 report; exit 1 if the agents drifted further than the baseline
    python3 tools/agent_parity_check.py --update-baseline   after a change that REDUCED the differences, save the new numbers

By default the agents are the sibling folders ../gse-agent-linux and ../gse-agent-windows (or GSE_AGENT_LINUX and
GSE_AGENT_WINDOWS). The baseline is tools/agent_parity_baseline.json: the known one-sided RPC methods and the counts.
It is a ratchet: the differences may only go down.
"""
import argparse, difflib, json, os, re, sys

HERE = os.path.dirname(os.path.abspath(__file__))
BASELINE = os.path.join(HERE, 'agent_parity_baseline.json')
SHARED_IDENTICAL = ['GameManager.pm']                   # must be byte for byte the same in both agents
SAME_LINE = [r'use constant AGENT_LOG_FILE =>.*']       # must be the same line in both agent_core.pl files


def read(path):
    with open(path, errors='replace') as f:
        return f.read()


def subs(text):
    """name -> source, nested (indented) subs included."""
    lines = text.split('\n')
    out, name, start = {}, None, 0
    for i, line in enumerate(lines):
        m = re.match(r'^\s*sub\s+([A-Za-z0-9_:]+)', line)
        if m:
            if name:
                out[name] = '\n'.join(lines[start:i])
            name, start = m.group(1), i
    if name:
        out[name] = '\n'.join(lines[start:])
    return out


def norm(src):
    return [re.sub(r'\s+', ' ', l).strip() for l in src.split('\n') if l.strip() and not l.strip().startswith('#')]


def rpc_methods(text):
    m = re.search(r'methods\s*=>\s*\{(.*?)\n\s*\}\s*[,;)]', text, re.S)
    block = m.group(1) if m else ''
    return dict(re.findall(r"""['"]?([A-Za-z0-9_.]+)['"]?\s*=>\s*\\&([A-Za-z0-9_:]+)""", block))


def analyse(linux_dir, windows_dir):
    lcore, wcore = os.path.join(linux_dir, 'agent_core.pl'), os.path.join(windows_dir, 'AgentScripts', 'agent_core.pl')
    lt, wt = read(lcore), read(wcore)
    L, W = subs(lt), subs(wt)
    both = sorted(set(L) & set(W))
    same = [n for n in both if norm(L[n]) == norm(W[n])]
    diff = [n for n in both if n not in same]
    sizes = []
    for n in diff:
        a, b = norm(L[n]), norm(W[n])
        sm = difflib.SequenceMatcher(None, a, b, autojunk=False)
        sizes.append((sum(max(i2 - i1, j2 - j1) for t, i1, i2, j1, j2 in sm.get_opcodes() if t != 'equal'), n, len(a), len(b)))
    sizes.sort(reverse=True)
    lr, wr = rpc_methods(lt), rpc_methods(wt)
    res = {
        'sub_identical': len(same), 'sub_different': len(diff),
        'sub_only_linux': len(set(L) - set(W)), 'sub_only_windows': len(set(W) - set(L)),
        'rpc_both': len(set(lr) & set(wr)),
        'rpc_only_linux': sorted(set(lr) - set(wr)), 'rpc_only_windows': sorted(set(wr) - set(lr)),
        'biggest_differences': sizes[:15],
        'shared_files': {}, 'same_line': {},
    }
    for f in SHARED_IDENTICAL:
        a, b = os.path.join(linux_dir, f), os.path.join(windows_dir, 'AgentScripts', f)
        res['shared_files'][f] = os.path.exists(a) and os.path.exists(b) and read(a) == read(b)
    for pat in SAME_LINE:
        a, b = re.search(pat, lt), re.search(pat, wt)
        res['same_line'][pat] = bool(a and b and a.group(0) == b.group(0))
    return res


def main():
    here = os.path.dirname(HERE)
    ap = argparse.ArgumentParser()
    ap.add_argument('--linux', default=os.environ.get('GSE_AGENT_LINUX', os.path.join(os.path.dirname(here), 'gse-agent-linux')))
    ap.add_argument('--windows', default=os.environ.get('GSE_AGENT_WINDOWS', os.path.join(os.path.dirname(here), 'gse-agent-windows')))
    ap.add_argument('--update-baseline', action='store_true')
    a = ap.parse_args()
    r = analyse(a.linux, a.windows)

    print('Agent parity (Linux %s, Windows %s)' % (a.linux, a.windows))
    print('  functions in both: %d identical, %d different | only in Linux: %d | only in Windows: %d'
          % (r['sub_identical'], r['sub_different'], r['sub_only_linux'], r['sub_only_windows']))
    print('  RPC methods the panel can call: %d in both | only Linux: %s | only Windows: %s'
          % (r['rpc_both'], ', '.join(r['rpc_only_linux']) or '-', ', '.join(r['rpc_only_windows']) or '-'))
    for f, ok in r['shared_files'].items():
        print('  %-24s %s' % (f, 'identical in both agents' if ok else 'DIFFERS between the agents'))
    for pat, ok in r['same_line'].items():
        print('  line %-40s %s' % (pat[:40], 'same in both' if ok else 'DIFFERS'))
    print('  largest differences between functions that exist in both (changed lines, name, lines linux/windows):')
    for c, n, la, lb in r['biggest_differences']:
        print('    %4d  %-44s %4d / %4d' % (c, n, la, lb))

    if a.update_baseline:
        keep = {k: r[k] for k in ('sub_identical', 'sub_different', 'sub_only_linux', 'sub_only_windows', 'rpc_only_linux', 'rpc_only_windows')}
        with open(BASELINE, 'w') as f:
            json.dump(keep, f, indent=2, sort_keys=True)
            f.write('\n')
        print('baseline saved to', BASELINE)
        return 0

    problems = []
    for f, ok in r['shared_files'].items():
        if not ok:
            problems.append('%s is not identical in both agents' % f)
    for pat, ok in r['same_line'].items():
        if not ok:
            problems.append('the line %r differs between the agents' % pat)
    if os.path.exists(BASELINE):
        base = json.load(open(BASELINE))
        for k in ('rpc_only_linux', 'rpc_only_windows'):
            new = sorted(set(r[k]) - set(base.get(k, [])))
            if new:
                problems.append('new %s methods: %s' % (k.replace('rpc_', '').replace('_', ' '), ', '.join(new)))
        # Deleting dead code that was identical in both agents lowers the identical count and is fine, so the measure is the
        # differences: functions that differ plus functions that exist on one side only.
        drift, drift0 = r['sub_different'] + r['sub_only_linux'] + r['sub_only_windows'], base['sub_different'] + base['sub_only_linux'] + base['sub_only_windows']
        if drift > drift0:
            problems.append('the differences grew (%d > %d)' % (drift, drift0))
        for k in ('sub_different', 'sub_only_linux', 'sub_only_windows'):
            if r[k] > base[k]:
                problems.append('%s grew (%d > %d)' % (k, r[k], base[k]))
    else:
        print('no baseline yet: run with --update-baseline to save the current numbers')
    if problems:
        print('\nDRIFT:')
        for p in problems:
            print('  -', p)
        return 1
    print('\nOK: the agents are no further apart than the baseline.')
    return 0


if __name__ == '__main__':
    sys.exit(main())
