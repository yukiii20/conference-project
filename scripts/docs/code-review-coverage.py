#!/usr/bin/env python3
"""File-by-file code review coverage (CODE_REVIEW_COVERAGE.md).

State lives in docs/code-review/coverage.tsv (one row per tracked file), so a review can stop and resume.
  python scripts/docs/code-review-coverage.py init      # (re)build the inventory; keeps existing review rows
  python scripts/docs/code-review-coverage.py set <status> <method> <issues> <fixes> <tests> <pending> <path>...
  python scripts/docs/code-review-coverage.py render    # writes CODE_REVIEW_COVERAGE.md from the TSV
Status values: full (every line read in this audit), targeted (security/data-relevant code located by search and read
in context), earlier-full (line-by-line review documented in an earlier report, file unchanged since apart from noted
fixes), earlier-partial, not-reviewed. Only full / targeted / earlier-full count as "directly reviewed".
"""
import csv, os, re, subprocess, sys
from collections import Counter, defaultdict

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
TSV = os.path.join(ROOT, 'docs', 'code-review', 'coverage.tsv')
OUT = os.path.join(ROOT, 'CODE_REVIEW_COVERAGE.md')
COLS = ['path', 'scope', 'module', 'lines', 'status', 'method', 'issues', 'fixes', 'tests', 'pending']
DIRECT = {'full', 'targeted', 'earlier-full'}

def classify(p):
    """(scope, module) or None when the file is not source at all."""
    name = os.path.basename(p)
    if re.search(r'\.(png|jpe?g|gif|ico|svg|webp|woff2?|ttf|pdf|xlsx|docx|mp4|webm|zip)$', p, re.I): return None
    if p.endswith('.md') or p.startswith('docs/'): return None
    if name in ('package-lock.json', 'composer.lock') or name == '.gitkeep': return None
    if p.startswith('server/'): return ('retired', 'Node reference API (contract only)')
    if p in ('vercel.json', 'render.yaml', 'start.bat') or p.startswith('deploy/vps/'): return ('retired', 'old Node / VPS deployment')
    if p.startswith('demo-video/'): return ('excluded', 'demo video tooling')
    if p.startswith('database-schema/reference/'): return ('excluded', 'reference data (CSV)')
    if p.endswith('.gitignore') or p.startswith('backend-php/storage/') or p.startswith('backend-php/resources/'): return ('excluded', 'placeholders / font metrics')
    if p.startswith('backend-php/scripts/') and p.endswith('.json'): return ('excluded', 'generated inventory JSON')
    if p in ('UAT_TRACKER.xlsx',): return None
    # XAMPP / local-dev fallback (stopped, kept for going back: LIVE_DOCKER.md)
    xampp = ('start-cms.bat', 'stop-cms.bat', 'restart-cms.bat', 'status-cms.bat', 'start-php.ps1', 'stop-php.ps1')
    if p in xampp or p.startswith('deploy/xampp/') or re.match(r'scripts/(start-cms|stop-cms|status-cms|restart-cms|start-and-open-cms|install-xampp-autostart|uninstall-xampp-autostart|restore-xampp-from-live|move-out-of-onedrive)\.ps1$', p):
        return ('excluded', 'XAMPP fallback (stopped)')
    # tests and test tooling
    if p.startswith('backend-php/tests/') or p == 'backend-php/phpunit.xml': return ('test', 'backend tests')
    if p.startswith('backend-php/scripts/'): return ('test', 'migration/contract fixture and verification scripts')
    if p.startswith('e2e/') or p.startswith('playwright') or p == 'vitest.config.ts': return ('test', 'browser / unit test config and specs')
    if re.search(r'\.(test|spec)\.tsx?$', p): return ('test', 'frontend unit tests')
    if p.startswith('scripts/test-lab/') or p.startswith('scripts/ui-ux/') or p.startswith('load/'): return ('test', 'test lab / load / UI audit tooling')
    if p in ('scripts/security-probe.mjs', 'scripts/scalable-test.mjs', 'scripts/scalable-invite-check.mjs', 'scripts/lifecycle-check.mjs',
             'scripts/email-verify.mjs', 'scripts/uat-setup.mjs', 'scripts/uat-tracker.py', 'scripts/run-load-tests.ps1', 'deploy/scalable/load.js'):
        return ('test', 'verification scripts')
    if p.startswith('scripts/docs/'): return ('excluded', 'documentation tooling')
    # active scopes
    if p.startswith('backend-php/app/'):
        parts = p.split('/')
        return ('backend', parts[3] if parts[2] == 'Modules' else parts[2])
    if p.startswith('backend-php/'):
        if p.startswith('backend-php/docker/'): return ('infrastructure', 'PHP image (nginx, FPM, supervisor)')
        return ('backend', 'bootstrap / config / entry')
    if p.startswith('src/'):
        parts = p.split('/')
        if len(parts) == 2: return ('frontend', 'app shell')
        if parts[1] == 'pages' and len(parts) > 3: return ('frontend', 'pages/' + parts[2])
        return ('frontend', parts[1])
    if p == 'index.html': return ('frontend', 'app shell')
    if p.startswith('database-schema/'): return ('database', 'schema and changes')
    if p.startswith('deploy/') or p.startswith('.github/') or p in ('Dockerfile', '.dockerignore'): return ('infrastructure', p.split('/')[1] if p.startswith('deploy/') else 'build / CI')
    if p.startswith('scripts/') or re.match(r'[a-z-]+\.bat$', p): return ('automation', 'operations scripts')
    if p in ('package.json', 'tsconfig.json', 'tsconfig.app.json', 'tsconfig.node.json', 'vite.config.ts', 'eslint.config.js', '.env.example', '.gitattributes'):
        return ('configuration', 'frontend build / repo')
    return ('excluded', 'other')

def lines(p):
    try:
        with open(os.path.join(ROOT, p), 'rb') as f: return sum(1 for _ in f)
    except OSError: return 0

def load():
    if not os.path.exists(TSV): return {}
    with open(TSV, encoding='utf8', newline='') as f:
        return {r['path']: r for r in csv.DictReader(f, delimiter='\t')}

def save(rows):
    os.makedirs(os.path.dirname(TSV), exist_ok=True)
    with open(TSV, 'w', encoding='utf8', newline='') as f:
        w = csv.DictWriter(f, COLS, delimiter='\t', lineterminator='\n')
        w.writeheader()
        for p in sorted(rows): w.writerow(rows[p])

def init():
    old = load()
    files = subprocess.run(['git', 'ls-files'], cwd=ROOT, capture_output=True, text=True, check=True).stdout.split('\n')
    for extra in subprocess.run(['git', 'ls-files', '--others', '--exclude-standard'], cwd=ROOT, capture_output=True, text=True).stdout.split('\n'):
        if extra and not extra.startswith('docs/university-submission/'): files.append(extra)
    rows = {}
    for p in filter(None, files):
        c = classify(p)
        if c is None: continue
        r = old.get(p) or {'status': 'not-reviewed', 'method': '', 'issues': '', 'fixes': '', 'tests': '', 'pending': ''}
        r.update({'path': p, 'scope': c[0], 'module': c[1], 'lines': str(lines(p))})
        rows[p] = {k: r.get(k, '') for k in COLS}
    save(rows)
    print(f'{len(rows)} files; scopes:', dict(Counter(r["scope"] for r in rows.values())))

def set_(status, method, issues, fixes, tests, pending, paths):
    rows = load()
    for p in paths:
        if p not in rows: sys.exit(f'not in inventory: {p}')
        rows[p].update({'status': status, 'method': method, 'issues': issues, 'fixes': fixes, 'tests': tests, 'pending': pending})
    save(rows)

ACTIVE = ['backend', 'frontend', 'database', 'configuration', 'infrastructure', 'automation']

def render():
    rows = load()
    act = [r for r in rows.values() if r['scope'] in ACTIVE]
    def pct(a, b): return f'{(100 * a / b):.1f} %' if b else '–'
    out = []
    by = defaultdict(list)
    for r in act: by[r['scope']].append(r)
    tot_f = len(act); tot_d = sum(r['status'] in DIRECT for r in act)
    tot_l = sum(int(r['lines'] or 0) for r in act); tot_ld = sum(int(r['lines'] or 0) for r in act if r['status'] in DIRECT)
    out.append('| Scope | Files | Directly reviewed | % files | Lines | Lines reviewed | % lines | full | targeted | earlier-full | earlier-partial | not reviewed |')
    out.append('|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|')
    for s in ACTIVE:
        g = by[s]; c = Counter(r['status'] for r in g)
        d = sum(r['status'] in DIRECT for r in g); l = sum(int(r['lines'] or 0) for r in g); ld = sum(int(r['lines'] or 0) for r in g if r['status'] in DIRECT)
        out.append(f'| {s} | {len(g)} | {d} | {pct(d, len(g))} | {l} | {ld} | {pct(ld, l)} | {c["full"]} | {c["targeted"]} | {c["earlier-full"]} | {c["earlier-partial"]} | {c["not-reviewed"]} |')
    out.append(f'| **total active** | **{tot_f}** | **{tot_d}** | **{pct(tot_d, tot_f)}** | **{tot_l}** | **{tot_ld}** | **{pct(tot_ld, tot_l)}** | | | | | |')
    summary = '\n'.join(out)
    other = Counter(r['scope'] for r in rows.values() if r['scope'] not in ACTIVE)
    other_s = ', '.join(f'{k} {v}' for k, v in sorted(other.items()))
    tables = []
    for s in ACTIVE + ['test']:
        g = sorted((r for r in rows.values() if r['scope'] == s), key=lambda r: (r['module'], r['path']))
        if not g: continue
        tables.append(f'\n### {s} ({len(g)} files)\n')
        tables.append('| File | Module | Lines | Status | Method | Issues discovered | Fixes applied | Related tests | Pending verification |')
        tables.append('|---|---|---:|---|---|---|---|---|---|')
        for r in g:
            esc = lambda v: (v or '').replace('|', '\\|')
            tables.append(f"| `{r['path']}` | {esc(r['module'])} | {r['lines']} | {r['status']} | {esc(r['method'])} | {esc(r['issues'])} | {esc(r['fixes'])} | {esc(r['tests'])} | {esc(r['pending'])} |")
    head = open(os.path.join(ROOT, 'docs', 'code-review', 'header.md'), encoding='utf8').read()
    body = head.replace('{{SUMMARY}}', summary).replace('{{OTHER}}', other_s).replace('{{TESTS}}', str(sum(1 for r in rows.values() if r['scope'] == 'test')))
    with open(OUT, 'w', encoding='utf8', newline='\n') as f:
        f.write(body.rstrip() + '\n' + '\n'.join(tables) + '\n')
    print(f'active {tot_f} files, directly reviewed {tot_d} ({pct(tot_d, tot_f)}); lines {tot_ld}/{tot_l} ({pct(tot_ld, tot_l)})')

if __name__ == '__main__':
    cmd = sys.argv[1] if len(sys.argv) > 1 else ''
    if cmd == 'init': init()
    elif cmd == 'set' and len(sys.argv) >= 9: set_(*sys.argv[2:8], sys.argv[8:])
    elif cmd == 'render': render()
    else: sys.exit(__doc__)
