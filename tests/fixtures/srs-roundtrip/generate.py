#!/usr/bin/env python3
"""H9300 — synthetic SRS round-trip corpus (deterministic generator).

    python3 tests/fixtures/srs-roundtrip/generate.py          # (re)write the fixtures
    python3 tests/fixtures/srs-roundtrip/generate.py --check  # exit 1 when committed files drifted

Synthetic data only: dictionary-style Sanskrit glosses. No student, payment or personal data.
The tests pin the sha256 of both fixtures, so any regeneration is a deliberate, reviewed change.

NFC/NFD note (Unicode 15.1): Devanagari vowel signs have NO canonical decomposition, so
NFD("काम") is byte-identical to NFC("काम"). Real canonical pairs used here:
  Devanagari  U+0929 ऩ  <->  U+0928 U+093C ऩ      (NFC composes, NFD decomposes)
  IAST        ā ī ū ś ṣ ñ  <->  base + U+0304/U+0301/U+0323/U+0303
  Cyrillic    й  <->  и + U+0306
"""
from __future__ import annotations

import hashlib
import json
import sys
import unicodedata
from pathlib import Path

HERE = Path(__file__).resolve().parent
N = 100

# devanagari (NFC), IAST, Cyrillic, Russian translation — public dictionary content.
WORDS = [
    ("धर्म", "dharma", "дхарма", "долг, закон"),
    ("कर्म", "karma", "карма", "дело, действие"),
    ("योग", "yoga", "йога", "практика; соединение"),
    ("विद्या", "vidyā", "видья", "знание, наука"),
    ("शान्ति", "śānti", "шанти", "покой, мир"),
    ("भक्ति", "bhakti", "бхакти", "преданность"),
    ("ज्ञान", "jñāna", "джняна", "знание, мудрость"),
    ("काम", "kāma", "кама", "желание, любовь"),
    ("मोक्ष", "mokṣa", "мокша", "освобождение"),
    ("आनन्द", "ānanda", "ананда", "блаженство, радость"),
    ("पानी", "pānī", "паани", "вода"),
    ("सूर्य", "sūrya", "сурья", "солнце"),
    ("गुरु", "guru", "гуру", "учитель"),
    ("देव", "deva", "дэва", "бог, божественный"),
    ("नदी", "nadī", "нади", "река"),
    ("वन", "vana", "вана", "лес"),
]
NFD_IAST = [3, 4, 6, 7, 8, 9, 10, 11, 14]  # WORDS whose IAST really decomposes
DEVA_NFC = "\u0929\u092e\u0938\u094d\u0915\u093e\u0930"  # ऩमस्कार — NFC (U+0929)
DEVA_NFD = "\u0928\u093c\u092e\u0938\u094d\u0915\u093e\u0930"  # ऩमस्कार — NFD (U+0928 U+093C)


def nfd(text: str) -> str:
    """Canonical decomposition, asserted byte-distinct from the input (a vacuous "NFD" sample is a bug)."""
    out = unicodedata.normalize("NFD", text)
    assert out != text and out != unicodedata.normalize("NFC", text), f"NFD is byte-identical for {text!r}"
    return out


assert unicodedata.normalize("NFC", DEVA_NFD) == DEVA_NFC and DEVA_NFD != DEVA_NFC


def build_csv_corpus() -> list[dict]:
    """100 SrsCard source records; `expect` holds the authored post-round-trip value where the
    round trip is known NOT to be byte-exact (10 records: 5 trimmed at import, 5 formula-guarded at export)."""
    records: list[dict] = []

    def add(group: str, fields: dict, direction: str, expect: dict | None = None) -> None:
        record = {"n": len(records) + 1, "group": group, "direction": direction,
                  "fields": {key: fields[key] for key in ("devanagari", "iast", "cyrillic", "translation", "alt_answers") if key in fields}}
        if expect:
            record["expect"] = expect
        records.append(record)

    def direction() -> str:
        return "back_front" if len(records) % 2 else "front_back"

    # 1-40 plain (NFC), directions alternate, every third record carries alternatives.
    for i in range(40):
        deva, iast, cyr, ru = WORDS[i % len(WORDS)]
        suffix = "" if i < len(WORDS) else f" {i}"
        fields = {"devanagari": deva + suffix, "iast": iast + suffix, "cyrillic": cyr + suffix, "translation": ru + suffix}
        if i % 3 == 0:
            fields["alt_answers"] = [ru.split(",")[0], f"вариант {i}"]
        add("plain", fields, direction())
    # 41-49 canonical NFD twins of the plain records with the same word (IAST decomposed).
    for index in NFD_IAST:
        deva, iast, cyr, ru = WORDS[index]
        add("nfd", {"devanagari": deva, "iast": nfd(iast), "cyrillic": cyr, "translation": ru}, direction())
    # 50 Devanagari NFD twin (its NFC twin sits in record 88, group "special").
    add("nfd", {"devanagari": DEVA_NFD, "iast": nfd("namaskāra"), "cyrillic": "намаскар", "translation": "приветствие"}, direction())
    # 51-60 multi-line translations.
    multiline = ["долг\nзакон", "учение,\n\"наука\"", "a\r\nb", "первая\nвторая\nтретья", "список:\n- один\n- два",
                 "строка1\nстрока2", "x\r\ny\r\nz", "перед\n\nпосле", "текст\nпродолжение", "1\n2"]
    for i, text in enumerate(multiline):
        deva, iast, cyr, _ = WORDS[i]
        add("multiline", {"devanagari": deva, "iast": iast, "cyrillic": cyr, "translation": text,
                         **({"alt_answers": ["a,\n\"b\"", "c|d", "e\tf"]} if i in (1, 4) else {})}, direction())
    # 61-70 quotes and delimiters.
    tricky = ['«бык», "bull"; a|b', 'сказал: "иди", и пошёл', 'x,y;z|t', 'торжественно, "по-латыни" (IAST: śāstra)',
              'q"q"q', '"в начале"', 'в конце"', '""', 'кавычки «ёлочки» и "лапки", запятая', 'a,b,"c,d",e']
    for i, text in enumerate(tricky):
        deva, iast, _, _ = WORDS[i]
        add("quotes", {"devanagari": deva, "iast": iast, "cyrillic": text.replace("\n", " "), "translation": text,
                       **({"alt_answers": ['"x"', "y,z", "p|q"]} if i in (0, 5) else {})}, direction())
    # 71-75 astral plane, zero-width joiner, polytonic Greek.
    exotic = [("中", "中文;\"тест\"", "тест 中"), ("😀", "улыбка 😀", "смайл"), ("क्‍ष", "kṣa (ZWJ)", "кша"),
              ("🪷", "лотос 🪷; \"лотос\"", "лотос"), ("ᾱ", "ā with iota subscript ᾱ", "альфа longue")]
    for deva, text, cyr in exotic:
        add("astral", {"devanagari": deva, "iast": "iast " + deva, "cyrillic": cyr, "translation": text}, direction())
    # 76-80 leading/trailing whitespace — trimmed at import (Filament ImportColumn::castStateItem).
    padded = ["  ведущие", "хвостовые  ", " \t смешанные \t ", "\nперенос в начале", "перенос в конце\n"]
    for i, text in enumerate(padded):
        deva, iast, _, _ = WORDS[i]
        add("trim", {"devanagari": " " + deva + " ", "iast": iast, "cyrillic": nfd("йога") if i == 2 else "", "translation": text},
            direction(), expect={"devanagari": deva, "translation": text.strip()})
    # 81-85 spreadsheet-formula prefixes — guarded with a leading apostrophe at export (H5086 FormulaGuard).
    guarded = ["-ность", "=сумм", "+плюс", "@имя", "\tтаб"]
    for i, text in enumerate(guarded):
        deva, _, cyr, _ = WORDS[i]
        add("guard", {"devanagari": "-" + deva, "iast": "@iast" + str(i), "cyrillic": cyr, "translation": text},
            direction(), expect={"devanagari": "'-" + deva, "iast": "'@iast" + str(i), "translation": "'" + text})
    # 86-90 BOM inside a value; Devanagari NFC twin; leading apostrophe; leading zeros; Devanagari digits.
    special = [("शा\ufeffстра", "śā\ufeffstra", "уче\ufeffние"),
               (DEVA_NFC, "namaskāra", "a\rb"),
               ("ख", "'kha", "'знание"),
               ("०१२", "012", "007"),
               ("१२३", "123", "0012")]
    for deva, iast, text in special:
        add("special", {"devanagari": deva, "iast": iast, "cyrillic": "", "translation": text}, direction())
    # 91-95 empty optional fields and a long value.
    add("sparse", {"devanagari": "", "iast": "", "cyrillic": "", "translation": "только перевод"}, direction())
    add("sparse", {"iast": "только IAST", "translation": "перевод без деванагари"}, direction())
    add("sparse", {"devanagari": "केवलम्", "translation": "без IAST"}, direction())
    add("sparse", {"cyrillic": "транслит", "translation": "без санскрита", "alt_answers": "строка-альтернатива"}, direction())
    add("sparse", {"devanagari": "दीर्घ", "iast": "dīrgha", "cyrillic": "диргха",
                   "translation": "длинный перевод, " * 24 + "финал"}, direction())
    # 96-100 alternatives under stress.
    alt = [["e\tf"], ["a,\n\"b\"", "c|d"], [], ["'ведущий апостроф", "@собака"], ["x" * 120, "нормальная"]]
    for i, answers in enumerate(alt):
        deva, iast, _, ru = WORDS[i]
        add("alt", {"devanagari": deva, "iast": iast, "cyrillic": "", "translation": ru, "alt_answers": answers}, direction())

    assert len(records) == N, len(records)
    assert sum(1 for r in records if "expect" in r) == 10
    assert sum(1 for r in records if r["direction"] == "back_front") == 50
    assert sum(1 for r in records if unicodedata.normalize("NFC", r["fields"].get("devanagari", "")) != r["fields"].get("devanagari", "")
               or unicodedata.normalize("NFC", r["fields"].get("iast", "")) != r["fields"].get("iast", "")
               or unicodedata.normalize("NFC", r["fields"].get("cyrillic", "")) != r["fields"].get("cyrillic", "")) == 11
    return records


def tsv_line(cells: list[str]) -> str:
    out = []
    for cell in cells:
        if any(ch in cell for ch in '\t"\n\r'):
            cell = '"' + cell.replace('"', '""') + '"'
        out.append(cell)
    return "\t".join(out)


def build_tsv_rows() -> list[list[str]]:
    """100 feed rows; 90 distinct pack/lemma pairs (rows 71-80 repeat rows 1-10)."""
    rows: list[list[str]] = []
    hk = str.maketrans({"ā": "A", "ī": "I", "ū": "U", "ṛ": "R", "ṣ": "S", "ś": "S", "ñ": "N", "ṃ": "M", "ḥ": "H"})
    for i in range(1, 71):  # rows 1-70
        deva, iast, _, ru = WORDS[i % len(WORDS)]
        surface = deva if i <= 30 or i > 55 else iast.translate(hk) + "am"  # Harvard-Kyoto style like the real feed
        iast_note = nfd(iast) if 31 <= i <= 40 and (i % len(WORDS)) in NFD_IAST else iast
        gloss_ru = ru + (f"; вариант {i}" if i % 2 else "") + (f"\tс табом {i}" if i % 7 == 0 else "")
        gloss_ru = nfd("йога") if i == 33 else gloss_ru
        gloss_en = f"gloss {i}; see (IAST: {iast_note})" + (', "quoted"' if i % 5 == 0 else "") + (f" | alt {i}" if i % 11 == 0 else "")
        rows.append([f"synth-{i % 5}", f"lemma{i:03d}", surface, gloss_ru, gloss_en, str(i)])
    for i in range(1, 11):  # rows 71-80: same pack/lemma as rows 1-10, different glosses — must be ignored
        rows.append([f"synth-{i % 5}", f"lemma{i:03d}", "ДУБЛИКАТ", f"дубликат-строка {i}", "DUPLICATE ROW", "dup"])
    # rows 81-90: keys that collide under a naive (glued) composite key
    rows += [["a|b", "c", "pipa", "коллизия 1", "collision 1", "81"], ["a", "b|c", "pipb", "коллизия 2", "collision 2", "82"],
             ["x|y|z", "w", "picx", "коллизия 3", "collision 3", "83"], ["x", "y|z|w", "picy", "коллизия 4", "collision 4", "84"],
             ["p|q", "r|s", "pipq", "коллизия 5", "collision 5", "85"], ["p", "q|r|s", "pipp", "коллизия 6", "collision 6", "86"],
             ["ab", "c", "cat1", "конкатенация 1", "concat 1", "87"], ["a", "bc", "cat2", "конкатенация 2", "concat 2", "88"],
             ["de", "f", "cat3", "конкатенация 3", "concat 3", "89"], ["d", "ef", "cat4", "конкатенация 4", "concat 4", "90"]]
    # rows 91-100: quotes, embedded tab, Devanagari NFC/NFD twins, digits, BOM inside a cell, long cell
    rows += [["q", "q1", "«бык»", 'сказал: "иди"', '"bull"', "91"],
             ["q", "q2", '"наука"', "кавычки как данные", '"quoted data"', "92"],
             ["q", "q3", "a\tb", "таб внутри ячейки", "tab in cell", "93"],
             ["twin", "nfc", DEVA_NFC, "NFC-близнец", "NFC twin", "94"],
             ["twin", "nfd", DEVA_NFD, "NFD-близнец", "NFD twin", "95"],
             ["digits", "deva", "०१२", "деванагари-цифры", "Devanagari digits", "96"],
             ["bom", "inside", "शा\ufeffстра", "BOM внутри ячейки", "BOM inside a cell", "97"],
             ["long", "cell", "दीर्घ", "длинный глосс, " * 16 + "финал", "long cell, " * 16 + "end", "98"],
             ["eol", "crlf", "क", "строка с CRLF", "CRLF row", "99"],
             ["eol", "short", "ख", "короткая последняя строка"]]
    assert len(rows) == N, len(rows)
    assert len({(r[0], r[1]) for r in rows}) == 90
    return rows


def main() -> int:
    corpus = {"_generated": "this file is generated by tests/fixtures/srs-roundtrip/generate.py — do not edit by hand",
              "_meta": {"handoff": "H9300", "records": N, "synthetic": True,
                        "asymmetric": "records with `expect` are NOT byte-exact after export→import (5 trimmed at import, 5 formula-guarded at export)"},
              "records": build_csv_corpus()}
    csv_bytes = (json.dumps(corpus, ensure_ascii=False, indent=1) + "\n").encode("utf-8")
    tsv_rows = build_tsv_rows()
    lines = ["pack\tlemma_slp1\tsurface\tgloss_ru\tgloss_en\tlocus"] + [tsv_line(row) for row in tsv_rows]
    # row 99 ends with CRLF; the last row is short (4 cells) and has no trailing newline.
    tsv_text = "\ufeff" + "\n".join(lines[:99]) + "\r\n" + tsv_line(tsv_rows[98]) + "\r\n" + tsv_line(tsv_rows[99][:4])
    tsv_bytes = tsv_text.encode("utf-8")
    outputs = {"srs_cards_100.json": csv_bytes, "cohort_100.tsv": tsv_bytes}
    manifest = {
        "handoff": "H9300",
        "srs_cards_100.json": {"sha256": hashlib.sha256(csv_bytes).hexdigest(), "records": N, "byte_exact": 90, "asymmetric": 10},
        "cohort_100.tsv": {"sha256": hashlib.sha256(tsv_bytes).hexdigest(), "rows": N, "unique_pairs": 90, "utf8_bom": True},
    }
    outputs["manifest.json"] = (json.dumps(manifest, ensure_ascii=False, indent=1) + "\n").encode("utf-8")
    drifted = []
    for name, data in outputs.items():
        path = HERE / name
        if "--check" in sys.argv:
            if not path.exists() or path.read_bytes() != data:
                drifted.append(name)
        else:
            path.write_bytes(data)
    if drifted:
        print("DRIFTED: " + ", ".join(drifted) + " — run generate.py and review the diff")
        return 1
    for name, info in manifest.items():
        if isinstance(info, dict):
            print(f"{name}  sha256={info['sha256']}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
