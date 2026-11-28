#!/usr/bin/env python3
"""Builds assets/dark.css: a navy "dim" twin of every colour rule in the panel CSS, scoped to html.dark."""
import math, re, os

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SOURCES = ['assets/app.css']
PHP_STYLE_SOURCES = ['views/layout.php', 'controllers/admin.php', 'controllers/admin_cbalerts.php', 'lib/disputes.php']
MANUAL = 'assets/theme-dark.src.css'
OUT = 'assets/dark.css'

# ---------- colour maths (sRGB <-> OKLCH) ----------
def s2l(c): return c / 12.92 if c <= 0.04045 else ((c + 0.055) / 1.055) ** 2.4
def l2s(c): return 12.92 * c if c <= 0.0031308 else 1.055 * (c ** (1 / 2.4)) - 0.055

def rgb_to_oklab(r, g, b):
    r, g, b = s2l(r), s2l(g), s2l(b)
    l = (0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b) ** (1 / 3)
    m = (0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b) ** (1 / 3)
    s = (0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b) ** (1 / 3)
    return (0.2104542553 * l + 0.7936177850 * m - 0.0040720468 * s,
            1.9779984951 * l - 2.4285922050 * m + 0.4505937099 * s,
            0.0259040371 * l + 0.7827717662 * m - 0.8086757660 * s)

def oklab_to_rgb(L, a, b):
    l = (L + 0.3963377774 * a + 0.2158037573 * b) ** 3
    m = (L - 0.1055613458 * a - 0.0638541728 * b) ** 3
    s = (L - 0.0894841775 * a - 1.2914855480 * b) ** 3
    return (l2s(4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s),
            l2s(-1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s),
            l2s(-0.0041960863 * l - 0.7034186147 * m + 1.7076147010 * s))

def oklch_to_rgb(L, C, h):
    for _ in range(40):
        r, g, b = oklab_to_rgb(L, C * math.cos(math.radians(h)), C * math.sin(math.radians(h)))
        if all(-0.001 <= x <= 1.001 for x in (r, g, b)): break
        C *= 0.93
    return tuple(min(1, max(0, x)) for x in (r, g, b))

def rgb_to_oklch(r, g, b):
    L, a, bb = rgb_to_oklab(r, g, b)
    return L, math.hypot(a, bb), math.degrees(math.atan2(bb, a)) % 360

def hsl_sat_light(r, g, b):
    mx, mn = max(r, g, b), min(r, g, b); l = (mx + mn) / 2
    if mx == mn: return 0.0, l
    d = mx - mn
    return (d / (2 - mx - mn) if l > 0.5 else d / (mx + mn)), l

def hex_rgb(h):
    h = h.lstrip('#'); return tuple(int(h[i:i + 2], 16) / 255 for i in (0, 2, 4))

def mix_lab(c1, c2, t):
    a, b = rgb_to_oklab(*c1), rgb_to_oklab(*c2)
    return tuple(min(1, max(0, x)) for x in oklab_to_rgb(*[a[i] + (b[i] - a[i]) * t for i in range(3)]))

def ramp(anchors, L):
    pts = sorted(((k, hex_rgb(v)) for k, v in anchors.items()), key=lambda x: -x[0])
    if L >= pts[0][0]: return pts[0][1]
    for (k1, c1), (k2, c2) in zip(pts, pts[1:]):
        if k1 >= L >= k2: return mix_lab(c1, c2, (k1 - L) / (k1 - k2) if k1 != k2 else 0)
    return pts[-1][1]

# Neutral ramps: input OKLCH lightness -> dim-navy output
BG = {1.0: '#1a2540', .984: '#1e2a47', .968: '#233050', .929: '#2a395c', .869: '#34456b', .704: '#4a5c86',
      .554: '#5a6c96', .446: '#3a4c77', .372: '#33456f', .279: '#2c3d66', .208: '#27375e', .129: '#1c2948', 0.0: '#0d1526'}
TX = {1.0: '#ffffff', .968: '#f1f5f9', .929: '#e2e8f0', .869: '#cbd5e1', .704: '#7f8db2', .554: '#8f9dc0',
      .446: '#a6b3cf', .372: '#bcc7de', .279: '#d5ddee', .208: '#eef2fb', .129: '#f3f6fc', 0.0: '#f8fafc'}
BD = {1.0: '#2b3a5c', .984: '#263453', .968: '#293756', .929: '#304062', .869: '#3b4c73', .704: '#4b5e8b',
      .554: '#50639a', .446: '#465a88', .279: '#4c6191', .208: '#4f6596', 0.0: '#556a9d'}

def is_neutral(rgb):
    s, l = hsl_sat_light(*rgb)
    return s < 0.55 or l < 0.06

def tint(rgb, L, C, h, boost=1.0):
    a = .13 if L >= .975 else .17 if L >= .95 else .22 if L >= .9 else .28 if L >= .85 else .34
    return oklch_to_rgb(0.70, min(max(C * 2.5, 0.09), 0.16), h), min(1.0, a * boost)

def transform(rgb, role):
    """Returns (rgb, alpha_factor)."""
    L, C, h = rgb_to_oklch(*rgb)
    neutral = is_neutral(rgb)
    if role == 'shadow':
        return ((2 / 255, 6 / 255, 20 / 255), 2.2) if neutral else (rgb, 1.0)
    if role == 'bg':
        if neutral: return ramp(BG, L), 1.0
        return tint(rgb, L, C, h) if L > 0.8 else (rgb, 1.0)
    if role == 'border':
        if neutral: return ramp(BD, L), 1.0
        return tint(rgb, L, C, h, 1.45) if L > 0.8 else (rgb, 1.0)
    if neutral:
        return (rgb, 1.0) if L >= 0.8 else (ramp(TX, L), 1.0)
    if L >= 0.75: return rgb, 1.0
    return oklch_to_rgb(min(0.87, max(0.76, 0.80 + (0.55 - L) * 0.25)), min(C, 0.15), h), 1.0

# ---------- colour token parsing ----------
NESTED = r'\((?:[^()]|\([^()]*\))*\)'
COLOR_RE = re.compile(r'#[0-9a-fA-F]{3,8}\b|(?:rgba?|hsla?)' + NESTED + r'|\b(?:white|black)\b')

def parse_alpha(s):
    s = s.strip()
    if s.startswith('var('): return 1.0, s
    if s.endswith('%'): return float(s[:-1]) / 100, None
    return float(s), None

def parse_color(tok):
    t = tok.lower()
    if t == 'white': return (1, 1, 1), 1.0, None
    if t == 'black': return (0, 0, 0), 1.0, None
    if t.startswith('#'):
        hx = t[1:]
        if len(hx) in (3, 4): hx = ''.join(ch * 2 for ch in hx)
        if len(hx) not in (6, 8): return None
        a = int(hx[6:8], 16) / 255 if len(hx) == 8 else 1.0
        return hex_rgb(hx[:6]), a, None
    fn, inner = t.split('(', 1); inner = inner[:-1]
    alpha, avar = 1.0, None
    if '/' in inner and not inner.strip().startswith('var('):
        inner, al = inner.split('/', 1); alpha, avar = parse_alpha(al)
    parts = [p for p in re.split(r'[\s,]+', inner.strip()) if p]
    if len(parts) == 4 and avar is None: alpha, avar = parse_alpha(parts[3]); parts = parts[:3]
    if len(parts) != 3 or any(p.startswith('var(') for p in parts): return None
    try:
        if fn.startswith('rgb'):
            vals = [float(p[:-1]) * 2.55 if p.endswith('%') else float(p) for p in parts]
            return tuple(v / 255 for v in vals), alpha, avar
        hh = float(parts[0].replace('deg', '')); ss = float(parts[1].rstrip('%')) / 100; ll = float(parts[2].rstrip('%')) / 100
        c = (1 - abs(2 * ll - 1)) * ss; x = c * (1 - abs((hh / 60) % 2 - 1)); m = ll - c / 2
        r, g, b = [(c, x, 0), (x, c, 0), (0, c, x), (0, x, c), (x, 0, c), (c, 0, x)][int(hh // 60) % 6]
        return (r + m, g + m, b + m), alpha, avar
    except ValueError:
        return None

def fmt(rgb, alpha, avar):
    r, g, b = (round(x * 255) for x in rgb)
    if avar:
        al = avar if abs(alpha - 1) < 1e-6 else 'calc(%s*%s)' % (avar, ('%.3f' % alpha).rstrip('0').rstrip('.'))
        return 'rgb(%d %d %d/%s)' % (r, g, b, al)
    alpha = min(1.0, alpha)
    if alpha >= 0.999: return '#%02x%02x%02x' % (r, g, b)
    return 'rgba(%d,%d,%d,%s)' % (r, g, b, ('%.3f' % alpha).rstrip('0').rstrip('.') or '0')

def map_value(val, role):
    def rep(m):
        p = parse_color(m.group(0))
        if not p: return m.group(0)
        rgb, a, avar = p
        nrgb, f = transform(rgb, role)
        return fmt(nrgb, a * f, avar)
    return COLOR_RE.sub(rep, val)

ROLE = {}
for p in ('background-color', 'background-image', '--tw-gradient-from', '--tw-gradient-to', '--tw-gradient-stops', '--tw-ring-offset-color'): ROLE[p] = 'bg'
for p in ('color', 'fill', 'stroke', 'caret-color', 'text-decoration-color', '-webkit-text-fill-color', '-webkit-text-stroke-color'): ROLE[p] = 'text'
for p in ('border-color', 'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color', 'outline-color',
          '--tw-ring-color', 'column-rule-color', 'border-inline-start-color', 'border-inline-end-color'): ROLE[p] = 'border'
for p in ('box-shadow', '--tw-shadow', '--tw-shadow-colored', '--tw-shadow-color', 'text-shadow'): ROLE[p] = 'shadow'
SHORTHAND = {'background': ('background-color', 'bg'), 'border': ('border-color', 'border'), 'border-top': ('border-top-color', 'border'),
             'border-right': ('border-right-color', 'border'), 'border-bottom': ('border-bottom-color', 'border'),
             'border-left': ('border-left-color', 'border'), 'outline': ('outline-color', 'border')}
KEYWORD_RE = re.compile(r'var' + NESTED + r'|\b(?:currentColor|transparent|inherit|initial|unset)\b', re.I)

def split_top(s, sep):
    out, depth, cur, q = [], 0, '', None
    for ch in s:
        if q:
            cur += ch
            if ch == q: q = None
            continue
        if ch in '"\'': q = ch
        elif ch in '([': depth += 1
        elif ch in ')]': depth -= 1
        if ch == sep and depth == 0: out.append(cur); cur = ''
        else: cur += ch
    if cur.strip(): out.append(cur)
    return out

def dark_decl(prop, val):
    prop = prop.strip().lower(); val = val.strip()
    imp = ''
    if val.lower().endswith('!important'): val, imp = val[:-10].strip(), '!important'
    if prop in ROLE:
        if not (COLOR_RE.search(val) or KEYWORD_RE.search(val)): return None
        return '%s:%s%s' % (prop, map_value(val, ROLE[prop]), imp)
    if prop in SHORTHAND:
        long, role = SHORTHAND[prop]
        if prop == 'background' and 'gradient(' in val:
            return 'background-image:%s%s' % (map_value(val, 'bg'), imp)
        if 'url(' in val: return None
        toks = [t for t in split_top(val, ' ') if t.strip() and (COLOR_RE.search(t) or KEYWORD_RE.search(t))
                and t.strip().lower() not in ('inherit', 'initial', 'unset')]
        if not toks: return None
        return '%s:%s%s' % (long, map_value(toks[-1].strip(), role), imp)
    return None

def prefix_sel(sel):
    s = sel.strip()
    if not s: return s
    if s.startswith(':root'): return 'html.dark' + s[5:]
    if re.match(r'html(?![\w-])', s): return 'html.dark' + s[4:]
    return 'html.dark ' + s

def process(css):
    out, i, n = [], 0, len(css)
    css = re.sub(r'/\*.*?\*/', '', css, flags=re.S)
    n = len(css)
    while i < n:
        j = css.find('{', i)
        if j < 0: break
        head = css[i:j].strip()
        depth, k = 1, j + 1
        while k < n and depth:
            if css[k] == '{': depth += 1
            elif css[k] == '}': depth -= 1
            k += 1
        body = css[j + 1:k - 1]
        i = k
        if head.startswith('@'):
            if head.startswith(('@media', '@supports')):
                inner = process(body)
                if inner: out.append('%s{%s}' % (head, inner))
            continue
        decls = [d for d in (dark_decl(*x.split(':', 1)) for x in split_top(body, ';') if ':' in x) if d]
        if not decls: continue
        sels = ','.join(prefix_sel(s) for s in split_top(head, ','))
        out.append('%s{%s}' % (sels, ';'.join(decls)))
    return '\n'.join(out)

def php_styles(path):
    txt = open(os.path.join(ROOT, path), encoding='utf-8').read()
    blocks = []
    for m in re.finditer(r'<style>(.*?)</style>', txt, re.S):
        b = m.group(1)
        if '{$' in b or "'." in b or '".' in b: continue
        blocks.append(b.replace("\\'", "'"))
    return '\n'.join(blocks)

def main():
    parts = ['/* AUTO-GENERATED by scripts/build_dark_css.py - edit assets/theme-dark.src.css instead. */']
    for s in SOURCES: parts.append(process(open(os.path.join(ROOT, s), encoding='utf-8').read()))
    for p in PHP_STYLE_SOURCES: parts.append(process(php_styles(p)))
    parts.append(open(os.path.join(ROOT, MANUAL), encoding='utf-8').read())
    open(os.path.join(ROOT, OUT), 'w', encoding='utf-8').write('\n'.join(x for x in parts if x) + '\n')
    print('wrote', OUT, os.path.getsize(os.path.join(ROOT, OUT)), 'bytes')

if __name__ == '__main__':
    main()
