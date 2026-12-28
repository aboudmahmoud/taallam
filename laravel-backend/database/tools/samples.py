"""
Sample rows for the schema tests (P02-T03/T05): for every table, a value for each NOT NULL
column that satisfies its CHECKs, and for each emulated index the column values that put a
row inside and outside the PostgreSQL predicate. Foreign keys are not followed (the tests
switch foreign key checks off for their session).
"""
import re
from column_types import text_type
import partial as px

DATE, LATER_DATE = '2026-01-01', '2026-06-01'
TS, LATER_TS = '2026-01-01 08:00:00.000000', '2026-01-01 10:00:00.000000'
TIME, LATER_TIME = '08:00:00', '10:00:00'

# Checks a generic value cannot satisfy.
OVERRIDES = {
    'finance_ledger_entry': {'debit_minor': 1, 'credit_minor': 0},
    'finance_counter_sale': {'method': 'CARD'},
    'finance_discount_rule': {'value_type': 'PERCENT'},
    'finance_payroll_run': {'period': '2026-01'},
    'backoffice_support_session': {'duration_minutes': 30},
    'addon_liveclass_live_class': {'duration_minutes': 30},
}

def all_checks(table):
    out = [c.check for c in table.columns if c.check]
    out += [e for _, e in table.checks]
    return out

def allowed_values(table, column):
    """The values a CHECK `column in (...)` allows, or None."""
    for check in all_checks(table):
        m = re.fullmatch(rf"{column} in \(([^)]*)\)", check)
        if m:
            return [v.strip().strip("'") for v in m.group(1).split(',')]
    return None

def later_columns(table):
    later = set()
    for check in all_checks(table):
        for a in atoms(check):
            m = re.fullmatch(r'\(?([a-z_0-9]+) >=? ([a-z_0-9]+)(?: - 1)?\)?', a.strip())
            if m and not re.fullmatch(r'\d+', m.group(2)):
                later.add(m.group(1))
    return later

def atoms(check):
    """Atoms of a check joined by AND/OR, keeping `x between a and b` whole."""
    protected = re.sub(r'between (-?\d+) and (-?\d+)', r'between \1 AND_ \2', check)
    return [a.strip().replace('AND_', 'and') for a in re.split(r'\s+and\s+|\s+or\s+', protected)]

def lower_bound(table, column):
    for check in all_checks(table):
        for a in atoms(check):
            a = a.strip()
            m = re.fullmatch(rf'{column} between (-?\d+) and (-?\d+)', a)
            if m:
                return int(m.group(1))
            if re.fullmatch(rf'{column} (>|<>) 0', a):
                return 1
            m = re.fullmatch(rf'{column} >= (\d+)', a)
            if m:
                return int(m.group(1))
    return None

def exclusive_pairs(table):
    """`(a is null) <> (b is null)`: exactly one is set; the first one is."""
    out = []
    for check in all_checks(table):
        m = re.fullmatch(r'\(([a-z_0-9]+) is null\) <> \(([a-z_0-9]+) is null\)', check)
        if m:
            out.append(m.group(1))
    return out

def value(table, col, later=False):
    t = col.type
    if t in ('uuid',):
        return '00000000-0000-7000-8000-000000000001'
    if t == 'text':
        allowed = allowed_values(table, col.name)
        if allowed:
            return allowed[0]
        kind, size, _ = text_type(table.mysql, col.name)
        if kind == 'char':
            return 'EGP'
        return 'sample' if size is None or size >= 16 else 'sample'[:size]
    if t.startswith('char('):
        return 'EGP'
    if t in ('jsonb', 'uuid[]', 'text[]'):
        return {'__json__': '{}' if t == 'jsonb' else '[]'}
    if t == 'timestamptz':
        return LATER_TS if later else TS
    if t == 'date':
        return LATER_DATE if later else DATE
    if t == 'time':
        return LATER_TIME if later else TIME
    if t == 'boolean':
        return False
    if t in ('bigint', 'int', 'integer', 'smallint') or t.startswith('numeric') or t in ('doubleprecision', 'real'):
        low = lower_bound(table, col.name)
        base = low if low is not None else 0
        return base + (1 if later else 0)
    raise ValueError(t)

def sample_row(table):
    later = later_columns(table)
    row = {}
    for col in table.columns:
        if col.type == 'tsvector':
            continue
        if col.not_null or col.name in exclusive_pairs(table):
            row[col.name] = value(table, col, col.name in later)
    row.update(OVERRIDES.get(table.mysql, {}))
    return row

ANY = {'__any__': True}

def predicate_cases(table, where):
    """(inside, outside): column values that make the predicate hold, and that break it."""
    inside, outside = {}, None
    for a in px.predicate_atoms(where):
        kind, col, val = px.atom(a)
        allowed = allowed_values(table, col) or []
        if kind == 'null':
            inside[col], other = None, ANY
        elif kind == 'notnull':
            inside[col], other = ANY, None
        elif kind == 'eq':
            inside[col], other = val, next((v for v in allowed if v != val), 'OTHER')
        elif kind == 'ne':
            inside[col], other = next((v for v in allowed if v != val), 'OTHER'), val
        elif kind == 'in':
            inside[col], other = val[0], next((v for v in allowed if v not in val), 'OTHER')
        elif kind == 'notin':
            inside[col], other = next((v for v in allowed if v not in val), 'OTHER'), val[0]
        else:
            inside[col], other = True, False
        if outside is None:
            outside = (col, other)
    out = dict(inside)
    out[outside[0]] = outside[1]
    return inside, out
