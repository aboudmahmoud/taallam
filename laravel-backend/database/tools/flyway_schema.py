"""
Reads the Flyway migrations of the Kotlin backend (read-only) and returns the final schema:
tables with columns and constraints, indexes, in Flyway version order. Used by
flyway_to_laravel.py (P02). Only the SQL forms that occur in those files are understood;
anything else raises, so a new form cannot be skipped silently.
"""
import os, re
from dataclasses import dataclass, field

@dataclass
class Column:
    name: str
    type: str                  # lower-case PG type, e.g. 'text', 'numeric(5,2)', 'uuid[]'
    not_null: bool = False
    default: str | None = None
    primary: bool = False
    unique: bool = False
    references: tuple | None = None   # (schema.table, column, on_delete)
    check: str | None = None
    generated: str | None = None

@dataclass
class Table:
    schema: str
    name: str
    version: str
    source: str
    columns: list = field(default_factory=list)
    primary_key: list | None = None
    uniques: list = field(default_factory=list)       # list of column lists
    checks: list = field(default_factory=list)        # (name|None, expr)
    foreign_keys: list = field(default_factory=list)  # (cols, ref_table, ref_cols, on_delete)

    @property
    def qualified(self): return f"{self.schema}.{self.name}"
    @property
    def mysql(self): return f"{self.schema}_{self.name}"
    def column(self, name):
        return next(c for c in self.columns if c.name == name)

@dataclass
class Index:
    name: str
    table: str          # schema.table
    unique: bool
    exprs: list         # column names or expressions
    where: str | None
    using: str | None
    version: str
    source: str

def strip_comments(sql):
    out, i, n = [], 0, len(sql)
    while i < n:
        if sql.startswith('--', i):
            j = sql.find('\n', i); i = n if j < 0 else j
        elif sql[i] == "'":
            j = i + 1
            while True:
                j = sql.index("'", j)
                if j + 1 < n and sql[j + 1] == "'": j += 2; continue
                break
            out.append(sql[i:j + 1]); i = j + 1
        elif sql.startswith('$$', i):
            j = sql.index('$$', i + 2); out.append(sql[i:j + 2]); i = j + 2
        else:
            out.append(sql[i]); i += 1
    return ''.join(out)

def statements(sql):
    sql = strip_comments(sql)
    out, buf, i, n = [], [], 0, len(sql)
    while i < n:
        c = sql[i]
        if c == "'":
            j = i + 1
            while True:
                j = sql.index("'", j)
                if j + 1 < n and sql[j + 1] == "'": j += 2; continue
                break
            buf.append(sql[i:j + 1]); i = j + 1
        elif sql.startswith('$$', i):
            j = sql.index('$$', i + 2); buf.append(sql[i:j + 2]); i = j + 2
        elif c == ';':
            s = ''.join(buf).strip()
            if s: out.append(s)
            buf = []; i += 1
        else:
            buf.append(c); i += 1
    s = ''.join(buf).strip()
    if s: out.append(s)
    return out

def split_top(body, sep=','):
    parts, depth, buf, i = [], 0, [], 0
    while i < len(body):
        c = body[i]
        if c == "'":
            j = body.index("'", i + 1)
            while j + 1 < len(body) and body[j + 1] == "'":
                j = body.index("'", j + 2)
            buf.append(body[i:j + 1]); i = j + 1; continue
        if c == '(': depth += 1
        elif c == ')': depth -= 1
        if c == sep and depth == 0:
            parts.append(''.join(buf).strip()); buf = []
        else:
            buf.append(c)
        i += 1
    if ''.join(buf).strip(): parts.append(''.join(buf).strip())
    return parts

def norm(s): return re.sub(r'\s+', ' ', s).strip()

def balanced(s, start):
    """s[start] == '(' → (inner, index after the closing paren)."""
    depth = 0
    for i in range(start, len(s)):
        if s[i] == "'":
            continue
        if s[i] == '(': depth += 1
        elif s[i] == ')':
            depth -= 1
            if depth == 0: return s[start + 1:i], i + 1
    raise ValueError('unbalanced: ' + s[start:start + 80])

TYPE_RE = re.compile(r'^(uuid\[\]|uuid|text\[\]|text|jsonb|timestamptz|date|time|bigint|int|integer|smallint|boolean|numeric(?:\(\s*\d+\s*,\s*\d+\s*\))?|bytea|double precision|real|tsvector|char\(\d+\)|varchar\(\d+\))(?![a-z0-9_])', re.I)

def parse_column(item):
    m = re.match(r'^([a-z_][a-z0-9_]*)\s+(.*)$', item, re.S | re.I)
    name, rest = m.group(1), m.group(2)
    t = TYPE_RE.match(rest)
    if not t: raise ValueError(f'unknown type in: {item}')
    col = Column(name=name, type=norm(t.group(1).lower()).replace(' ', ''))
    rest = rest[t.end():].strip()
    while rest:
        low = rest.lower()
        if low.startswith('not null'): col.not_null = True; rest = rest[8:].strip()
        elif low.startswith('null'): rest = rest[4:].strip()
        elif low.startswith('primary key'): col.primary = True; col.not_null = True; rest = rest[11:].strip()
        elif re.match(r'^unique\b', low): col.unique = True; rest = rest[6:].strip()
        elif low.startswith('default'):
            rest = rest[7:].strip()
            if rest.startswith("'"):
                j = rest.index("'", 1)
                while j + 1 < len(rest) and rest[j + 1] == "'": j = rest.index("'", j + 2)
                dv, rest = rest[:j + 1], rest[j + 1:]
                cast = re.match(r'^::[a-z_\[\]]+', rest)
                if cast: dv += cast.group(0); rest = rest[cast.end():]
            elif rest.startswith('('):
                inner, end = balanced(rest, 0); dv, rest = '(' + inner + ')', rest[end:]
            else:
                mm = re.match(r"^([^\s,]+(?:\(\))?)", rest); dv, rest = mm.group(1), rest[mm.end():]
            col.default = dv.strip(); rest = rest.strip()
        elif low.startswith('references'):
            mm = re.match(r'^references\s+([a-z_]+\.[a-z_]+)\s*(?:\(\s*([a-z_]+)\s*\))?\s*(on delete (cascade|set null|restrict|no action))?', rest, re.I)
            col.references = (mm.group(1).lower(), (mm.group(2) or 'id').lower(), (mm.group(4) or '').lower() or None)
            rest = rest[mm.end():].strip()
        elif re.match(r'^check\s*\(', low):
            k = rest.index('(')
            inner, end = balanced(rest, k); col.check = norm(inner); rest = rest[end:].strip()
        elif low.startswith('generated always as'):
            k = rest.index('(')
            inner, end = balanced(rest, k); col.generated = norm(inner); rest = rest[end:].strip()
            if rest.lower().startswith('stored'): rest = rest[6:].strip()
        elif low.startswith('constraint'):
            mm = re.match(r'^constraint\s+[a-z_0-9]+\s*', rest, re.I); rest = rest[mm.end():]
        else:
            raise ValueError(f'unknown column clause "{rest}" in {item}')
    return col

def parse_table(stmt, version, source):
    m = re.match(r'^create table (?:if not exists )?([a-z_]+)\.([a-z_0-9]+)\s*\(', stmt, re.I)
    body, end = balanced(stmt, m.end() - 1)
    tail = stmt[end:].strip()
    if tail: raise ValueError(f'unexpected table tail {tail!r} in {m.group(2)}')
    t = Table(m.group(1).lower(), m.group(2).lower(), version, source)
    for item in split_top(body):
        it = norm(item); low = it.lower()
        cname = None
        cm = re.match(r'^constraint\s+([a-z_0-9]+)\s+(.*)$', it, re.I)
        if cm: cname, it, low = cm.group(1), cm.group(2), cm.group(2).lower()
        if re.match(r'^primary key\s*\(', low):
            t.primary_key = [c.strip() for c in balanced(it, it.index('('))[0].split(',')]
        elif re.match(r'^unique\s*\(', low):
            inner, end = balanced(it, it.index('('))
            if it[end:].strip(): raise ValueError(it)
            t.uniques.append([c.strip() for c in inner.split(',')])
        elif re.match(r'^check\s*\(', low):
            t.checks.append((cname, norm(balanced(it, it.index('('))[0])))
        elif re.match(r'^foreign key\s*\(', low):
            cols, end = balanced(it, it.index('('))
            mm = re.match(r'^\s*references\s+([a-z_]+\.[a-z_]+)\s*\(([^)]*)\)\s*(on delete (cascade|set null|restrict|no action))?\s*$', it[end:], re.I)
            if not mm: raise ValueError(it)
            t.foreign_keys.append(([c.strip() for c in cols.split(',')], mm.group(1).lower(), [c.strip() for c in mm.group(2).split(',')], (mm.group(4) or '').lower() or None))
        else:
            t.columns.append(parse_column(it))
    for c in t.columns:
        if c.primary: t.primary_key = [c.name]
    return t

def parse_index(stmt, version, source):
    m = re.match(r'^create (unique )?index (?:if not exists )?([a-z_0-9]+) on ([a-z_]+\.[a-z_0-9]+)\s*(?:using (\w+)\s*)?\(', stmt, re.I)
    if not m: raise ValueError('index: ' + stmt)
    inner, end = balanced(stmt, m.end() - 1)
    tail = stmt[end:].strip()
    where = None
    if tail:
        wm = re.match(r'^where\s+(.*)$', tail, re.I | re.S)
        if not wm: raise ValueError('index tail: ' + tail)
        where = norm(wm.group(1))
    return Index(m.group(2).lower(), m.group(3).lower(), bool(m.group(1)), [norm(x) for x in split_top(inner)], where, (m.group(4) or '').lower() or None, version, source)

def migration_files(root):
    files = []
    for d, _, fs in os.walk(root):
        if '/build/' in d + '/' or '/db/migration' not in d: continue
        for f in fs:
            mm = re.match(r'^V(\d+)__.*\.sql$', f)
            if mm: files.append((int(mm.group(1)), os.path.join(d, f)))
    return sorted(files)

def load(root):
    tables, indexes, other = {}, [], []
    for version, path in migration_files(root):
        src = os.path.basename(path)
        for stmt in statements(open(path, encoding='utf-8').read()):
            low = stmt.lower()
            if low.startswith('create table'):
                t = parse_table(stmt, f'{version:04d}', src); tables[t.qualified] = t
            elif re.match(r'^create (unique )?index', low):
                indexes.append(parse_index(stmt, f'{version:04d}', src))
            elif low.startswith('drop index'):
                name = low.split()[-1].split('.')[-1]
                indexes = [i for i in indexes if i.name != name]
            else:
                other.append((f'{version:04d}', src, stmt))
    return tables, indexes, other
