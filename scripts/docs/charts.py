"""Draws the load-test charts in docs/images from load-results.csv (scalable environment results)."""
import csv, os, sys
src = sys.argv[1] if len(sys.argv) > 1 else os.path.expandvars(r'%LOCALAPPDATA%/ConferenceCMS/scalable/load-results.csv')
rows = list(csv.DictReader(open(src)))
SERIES = [('XAMPP-style server', 'XAMPP-style server', '#257de0'), ('1 copies', '1 copy', '#f47230'),
          ('2 copies', '2 copies', '#00b894'), ('3 copies', '3 copies', '#f2a600')]
LEVELS = [10, 25, 50, 100, 250, 500]
INK, INK2, GRID = '#191919', '#666666', '#e6e6e6'
W, H, L, R, T, B = 760, 420, 64, 150, 78, 52

def esc(s): return s.replace('&', '&amp;').replace('<', '&lt;')

def line_chart(path, title, subtitle, key, unit, ymax, step):
    pw, ph = W - L - R, H - T - B
    x = lambda i: L + pw * i / (len(LEVELS) - 1)
    y = lambda v: T + ph * (1 - v / ymax)
    o = [f'<svg xmlns="http://www.w3.org/2000/svg" width="{W}" height="{H}" viewBox="0 0 {W} {H}" font-family="Segoe UI, Arial, sans-serif">',
         f'<rect width="{W}" height="{H}" fill="#ffffff"/>',
         f'<text x="{L}" y="24" font-size="16" font-weight="600" fill="{INK}">{esc(title)}</text>',
         f'<text x="{L}" y="42" font-size="12" fill="{INK2}">{esc(subtitle)}</text>']
    lx = L
    for _, name, color in SERIES:  # legend
        o.append(f'<line x1="{lx}" x2="{lx + 16}" y1="60" y2="60" stroke="{color}" stroke-width="2"/><circle cx="{lx + 8}" cy="60" r="4" fill="{color}"/>')
        o.append(f'<text x="{lx + 22}" y="64" font-size="12" fill="{INK}">{esc(name)}</text>'); lx += 34 + 7 * len(name)
    v = 0
    while v <= ymax:
        o.append(f'<line x1="{L}" x2="{L + pw}" y1="{y(v):.1f}" y2="{y(v):.1f}" stroke="{GRID}" stroke-width="1"/>')
        o.append(f'<text x="{L - 8}" y="{y(v) + 4:.1f}" font-size="11" fill="{INK2}" text-anchor="end">{v:,}</text>')
        v += step
    for i, lv in enumerate(LEVELS):
        o.append(f'<text x="{x(i):.1f}" y="{T + ph + 18}" font-size="11" fill="{INK2}" text-anchor="middle">{lv}</text>')
    o.append(f'<text x="{L + pw / 2}" y="{H - 10}" font-size="12" fill="{INK2}" text-anchor="middle">simulated people at the same time</text>')
    o.append(f'<text x="14" y="{T + ph / 2}" font-size="12" fill="{INK2}" text-anchor="middle" transform="rotate(-90 14 {T + ph / 2})">{unit}</text>')
    ends = []
    for label, name, color in SERIES:
        pts = [(LEVELS.index(int(r['vus'])), float(r[key])) for r in rows if r['label'] == label and int(r['vus']) in LEVELS]
        pts.sort()
        if not pts: continue
        d = ' '.join(f'{"M" if k == 0 else "L"}{x(i):.1f},{y(val):.1f}' for k, (i, val) in enumerate(pts))
        o.append(f'<path d="{d}" fill="none" stroke="{color}" stroke-width="2" stroke-linejoin="round"/>')
        for i, val in pts:
            o.append(f'<circle cx="{x(i):.1f}" cy="{y(val):.1f}" r="4" fill="{color}" stroke="#ffffff" stroke-width="2"><title>{esc(name)}: {val:,.0f} {unit} at {LEVELS[i]} people</title></circle>')
        i, val = pts[-1]; ends.append([y(val), x(i), name, val])
    ends.sort()
    for k in range(1, len(ends)):  # keep end labels apart
        ends[k][0] = max(ends[k][0], ends[k - 1][0] + 15)
    for ly, lx, name, val in ends:
        o.append(f'<text x="{lx + 10:.1f}" y="{ly + 4:.1f}" font-size="12" fill="{INK}">{esc(name)} <tspan fill="{INK2}">{val:,.0f}</tspan></text>')
    o.append('</svg>')
    open(path, 'w', encoding='utf8', newline='\n').write('\n'.join(o) + '\n')

def bars(path, title, subtitle, items, unit, xmax):
    bw, top = W - 230 - 90, 64
    o = [f'<svg xmlns="http://www.w3.org/2000/svg" width="{W}" height="{top + 46 * len(items) + 20}" font-family="Segoe UI, Arial, sans-serif">',
         f'<rect width="100%" height="100%" fill="#ffffff"/>',
         f'<text x="16" y="24" font-size="16" font-weight="600" fill="{INK}">{esc(title)}</text>',
         f'<text x="16" y="42" font-size="12" fill="{INK2}">{esc(subtitle)}</text>']
    for k, (name, val, color) in enumerate(items):
        yy = top + 46 * k; w_ = max(2, bw * val / xmax)
        o.append(f'<text x="222" y="{yy + 21}" font-size="12" fill="{INK}" text-anchor="end">{esc(name)}</text>')
        o.append(f'<path d="M230,{yy + 6} h{w_ - 4:.1f} a4,4 0 0 1 4,4 v16 a4,4 0 0 1 -4,4 h-{w_ - 4:.1f} z" fill="{color}"><title>{esc(name)}: {val:,} {unit}</title></path>')
        o.append(f'<text x="{230 + w_ + 8:.1f}" y="{yy + 21}" font-size="12" fill="{INK}">{val:,} {unit}</text>')
    o.append('</svg>')
    open(path, 'w', encoding='utf8', newline='\n').write('\n'.join(o) + '\n')

out = 'docs/images'
line_chart(f'{out}/load-throughput.svg', 'Requests answered per second', 'Higher is better. 0% errors in every run.', 'rps', 'requests per second', 450, 50)
line_chart(f'{out}/load-p95.svg', 'Time to answer 95% of requests', 'Lower is better. The XAMPP-style server was tested up to 100 people.', 'p95', 'milliseconds', 4000, 500)
bars(f'{out}/database-time.svg', 'Database time for the same 8-second load (100 people)', 'Before and after the query improvements. Lower is better.',
     [('Before', 41.6, '#257de0'), ('After', 13.0, '#257de0')], 's', 45)
print('charts written')
