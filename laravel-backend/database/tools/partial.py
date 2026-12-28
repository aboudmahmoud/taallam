"""
Indexes PostgreSQL has and MySQL does not (P02-T03, 04 §4.3–§4.5):

  partial UNIQUE (cols) WHERE p  → a VIRTUAL generated column that is 1 when p holds and
                                   NULL otherwise, appended to the key: InnoDB ignores
                                   keys with a NULL part, so rows outside p never collide.
                                   p = "x is not null" for key columns needs nothing.
  partial index  (cols) WHERE p  → plain index with p's columns added (§4.4): before a
                                   trailing range/order column, else at the end.
  coalesce(c, k) in a key        → VIRTUAL generated column coalesce(c, k).
  lower(email)                   → the column itself: email is case-insensitive (§4.5).
  "col desc"                     → descending key part (MySQL 8).
"""
import re

def predicate_atoms(where):
    """The predicate as a list of atoms joined by AND (the only connective used)."""
    return [a.strip() for a in re.split(r'\s+and\s+', where, flags=re.I)]

ATOM = re.compile(r"""^(?:
    (?P<null>[a-z_0-9]+)\s+is\s+(?P<not>not\s+)?null |
    (?P<eq>[a-z_0-9]+)\s*(?P<op>=|<>)\s*'(?P<value>[^']*)' |
    (?P<in>[a-z_0-9]+)\s+(?P<notin>not\s+)?in\s*\((?P<list>[^)]*)\) |
    (?P<bool>[a-z_0-9]+)
)$""", re.X | re.I)

def atom(a):
    m = ATOM.match(a)
    if not m:
        raise ValueError(f'predicate atom not understood: {a}')
    if m.group('null'):
        return ('notnull' if m.group('not') else 'null', m.group('null'), None)
    if m.group('eq'):
        return ('eq' if m.group('op') == '=' else 'ne', m.group('eq'), m.group('value'))
    if m.group('in'):
        values = [v.strip().strip("'") for v in m.group('list').split(',')]
        return ('notin' if m.group('notin') else 'in', m.group('in'), values)
    return ('true', m.group('bool'), None)

def mysql_predicate(where):
    """PostgreSQL predicate → MySQL expression (same syntax for these forms; casts dropped)."""
    return re.sub(r"::[a-z]+", '', where)

def predicate_columns(where):
    return [atom(a)[1] for a in predicate_atoms(where)]

def only_key_not_nulls(where, key):
    return all(atom(a)[0] == 'notnull' and atom(a)[1] in key for a in predicate_atoms(where))

RANGE = re.compile(r'(_at|_on|_date|due|deadline|window_end|not_before)$')

COALESCE = re.compile(r"^coalesce\(\s*([a-z_0-9]+)\s*,\s*(.+?)\s*\)$", re.I)
