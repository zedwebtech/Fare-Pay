#!/usr/bin/env python3
"""Import a FARE PAY MySQL export (.sql from Admin > Backup) into a SQLite file.
Usage: import_sql_dump.py dump.sql target.sqlite  (target rows are replaced per table)"""
import re, sqlite3, sys

def parse_values(s):
    vals, i, n = [], 0, len(s)
    while i < n:
        c = s[i]
        if c in ' ,':
            i += 1; continue
        if c == "'":
            i += 1; buf = []
            while True:
                c = s[i]
                if c == '\\':
                    nx = s[i + 1]
                    buf.append({'n': '\n', 'r': '\r', '0': '\x00', 'Z': '\x1a'}.get(nx, nx)); i += 2
                elif c == "'":
                    i += 1; break
                else:
                    buf.append(c); i += 1
            vals.append(''.join(buf))
        else:
            m = re.match(r'[^,]+', s[i:]); tok = m.group(0).strip(); i += len(m.group(0))
            if tok == 'NULL': vals.append(None)
            elif re.fullmatch(r'-?\d+', tok): vals.append(int(tok))
            else: vals.append(float(tok))
    return vals

def main(sql_path, db_path):
    db = sqlite3.connect(db_path)
    tables, counts = set(), {}
    with open(sql_path, encoding='utf-8') as f:
        for line in f:
            if not line.startswith('INSERT INTO `'): continue
            m = re.match(r"INSERT INTO `(\w+)` \(([^)]*)\) VALUES \((.*)\);\s*$", line, re.S)
            if not m: raise SystemExit('unparsable line: ' + line[:120])
            table, cols, body = m.group(1), [c.strip('` ') for c in m.group(2).split(',')], m.group(3)
            vals = parse_values(body)
            if len(vals) != len(cols): raise SystemExit(f'{table}: {len(vals)} values for {len(cols)} cols')
            live = {r[1] for r in db.execute(f'PRAGMA table_info({table})')}
            if not live: print('skip unknown table', table); continue
            if table not in tables:
                db.execute(f'DELETE FROM {table}'); tables.add(table)
            keep = [(c, v) for c, v in zip(cols, vals) if c in live]
            db.execute(f"INSERT INTO {table} ({','.join(c for c, _ in keep)}) VALUES ({','.join('?' * len(keep))})", [v for _, v in keep])
            counts[table] = counts.get(table, 0) + 1
    db.commit()
    for t, c in sorted(counts.items()): print(f'{t}: {c}')
    db.close()

if __name__ == '__main__':
    main(sys.argv[1], sys.argv[2])
