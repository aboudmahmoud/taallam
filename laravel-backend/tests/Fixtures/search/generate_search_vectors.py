"""
Vectors for App\\Platform\\Search\\ArabicNormalizer (P01-T14).

No PostgreSQL access where these were made, so the expected values come from a Python
re-implementation of the SQL functions, character for character:

  platform.search_text (V2220__arabic_search.sql):
    btrim(regexp_replace(translate(regexp_replace(lower(coalesce(t,'')), '[\\u064B-\\u0670\\u065F\\u0640]', '', 'g'),
          'أإآٱىةؤئ٠١٢٣٤٥٦٧٨٩', 'اااايهوي0123456789'), '[-_/\\\\.,:;()+#"\\'{}<>|&!*@%=?،؛؟\\[\\]\\s]+', ' ', 'g'))
  platform.search_words: regexp_replace(' ' || search_text(t), ' ال(?=[^ ])', ' ', 'g')   (leading space kept)
  communication.normalize (V1600): translate(regexp_replace(lower(coalesce(t,'')), same class, ''), 'أإآٱىة', 'اااايه')

Notes (also true in PostgreSQL): the removed range U+064B–U+0670 contains the Arabic-Indic digits
U+0660–U+0669, so they are deleted before translate() could map them; `\\s` is taken as ASCII
whitespace. Re-run: python3 -I generate_search_vectors.py > arabic-search-vectors.json
"""
import json, re

MARKS = re.compile("[ً-ٰٟـ]")
SEPARATORS = re.compile(r"""[-_/\\.,:;()+#"'{}<>|&!*@%=?،؛؟\[\]\t\n\x0b\f\r ]+""")
TABLE = str.maketrans("أإآٱىةؤئ٠١٢٣٤٥٦٧٨٩", "اااايهوي0123456789")
COMM = str.maketrans("أإآٱىة", "اااايه")

def search_text(t):
    s = MARKS.sub("", (t or "").lower()).translate(TABLE)
    return SEPARATORS.sub(" ", s).strip(" ")

def search_words(t):
    return re.sub(r" ال(?=[^ ])", " ", " " + search_text(t))

def communication(t):
    return MARKS.sub("", (t or "").lower()).translate(COMM)

def prefix_query(q):
    words = [w for w in search_words(q).split(" ") if w != ""]
    return " ".join("+" + w.replace("~", "") + "*" for w in words if w.replace("~", "") != "") or None

inputs = [
    None, "", "   ",
    "محمد أحمد", "مُحَمَّد أَحْمَد", "إبراهيم", "آمنة", "ٱلقرآن",
    "فاطمة الزهراء", "مصطفى", "يحيى", "عائشة", "مؤمن", "رؤى",
    "الرياضيات", "رياض", "ال", "الـــطالب", "عبد الله", "عبدالله", "اللغة العربية",
    "  محمد   علي  ", "سارة/أحمد-علي", "STU-2024/001", "Mohamed Ali", "O'Neil", "Ahmed_Hassan.2",
    "الصف ٣ (أ)", "٢٠٢٤", "ID: 29001011234567", "C++ & Java", "سؤال؟ نعم، لا؛ ربما",
    "a~b", "تَـــعْـــلَّـــم", "مدرسة النور الدولية", "ELEMENTARY ٥", "ﻻ", "شهادة\tميلاد\nجديدة",
]
print(json.dumps({
    "source": "Python re-implementation of the PostgreSQL functions (no PostgreSQL available)",
    "cases": [
        {"input": t, "searchText": search_text(t), "searchWords": search_words(t),
         "communication": communication(t), "prefixQuery": prefix_query(t)}
        for t in inputs
    ],
}, ensure_ascii=False, indent=2))
