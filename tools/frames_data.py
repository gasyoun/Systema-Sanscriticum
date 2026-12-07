"""Card frames from lessons - data layer: corpus run, works, report.

Reads lesson bodies locally and homework works already de-identified, and
builds the aggregate report. Only aggregates may be committed; see the
152-FZ contract in frame_classifier.py.
"""

import collections
import json
import os
import re

from frames_core import (
    COURSE,
    MAX_WINDOWS_PER_MOVE,
    _episode_window,
    _read_jsonl,
    _sha256_bytes,
    _window,
    classify_frames,
    deid,
    markup_text,
    segment_episodes,
)

# Corpus pipeline
# ---------------------------------------------------------------------------

def resolve_course_ref(subset, inventory, course=COURSE):
    groups = collections.defaultdict(list)
    for row in inventory:
        groups[row["course_ref"]].append(row)
    candidates = [ref for ref, rows in groups.items() if len(rows) == len(subset)]
    if len(candidates) != 1:
        raise ValueError("course_ref not unique for '%s' by row count (%d candidates)"
                         % (course, len(candidates)))
    ref = candidates[0]
    manifest_bytes = sum(row["size"] for row in subset)
    census_bytes = sum(row["bytes"] for row in groups[ref])
    return ref, manifest_bytes, census_bytes


def run_pipeline(args, det, word_re, extract_text, book, rubric, frames):
    manifest = _read_jsonl(args.manifest)
    inventory = _read_jsonl(args.inventory)
    subset = [row for row in manifest if args.course in row["old_path"]]
    if not subset:
        raise ValueError("course subset is empty")
    course_ref, manifest_bytes, census_bytes = resolve_course_ref(subset, inventory)

    labels = []
    skipped = []
    for row in sorted(subset, key=lambda r: r["sha256"][:16]):
        body_path = os.path.join(args.private_root, row["dest_path"])
        try:
            text = extract_text(body_path)
        except (OSError, ValueError):
            skipped.append(row["sha256"][:16])
            continue
        if not text:
            skipped.append(row["sha256"][:16])
            continue
        events, counts = markup_text(text, book["compiled"])
        episodes = segment_episodes(events)
        frame_stats = classify_frames(episodes, frames, book["invariants"])
        windows = []
        for move_id in book["moves"]:
            taken = 0
            for event in events:
                if event["move"] != move_id or taken >= MAX_WINDOWS_PER_MOVE:
                    continue
                windows.append({"move": move_id, "cue": event["cue"],
                                "offset": event["offset"],
                                "text": _window(text, event["offset"], event["end"],
                                               det, word_re)})
                taken += 1
        labels.append({
            "quote_id": row["sha256"][:16],
            "course_ref": course_ref,
            "sid": None,
            "format": row["format"],
            "counts": {m: counts.get(m, 0) for m in book["moves"]},
            "episodes": len(episodes),
            "frames": frame_stats,
            "labeled": bool(events),
            "codebook_sha256": book["sha256"],
            "rubricator_sha256": rubric["sha256"],
            "markup_kind": "heuristic-candidate",
            "windows": windows,
        })
    payload = ("\n".join(json.dumps(row, ensure_ascii=False, sort_keys=True)
                         for row in labels) + "\n").encode("utf-8")
    meta = {
        "subset": len(subset), "processed": len(labels), "skipped": len(skipped),
        "course_ref": course_ref,
        "manifest_bytes": manifest_bytes, "census_bytes": census_bytes,
        "byte_delta": census_bytes - manifest_bytes,
        "codebook_sha256": book["sha256"], "rubricator_sha256": rubric["sha256"],
        "labels_sha256": _sha256_bytes(payload), "labels": labels,
        "frames": [f["id"] for f in frames],
    }
    return payload, meta


def attach_episodes(meta, args, extract_text, book):
    """Re-derive episodes and key them by quote_id (for gold offset matching)."""
    manifest = _read_jsonl(args.manifest)
    subset = {row["sha256"][:16]: row for row in manifest
              if args.course in row["old_path"]}
    for label in meta["labels"]:
        row = subset.get(label["quote_id"])
        if row is None:
            label["_episodes"] = []
            continue
        text = extract_text(os.path.join(args.private_root, row["dest_path"]))
        events, _counts = markup_text(text, book["compiled"])
        label["_episodes"] = segment_episodes(events)


# ---------------------------------------------------------------------------

# Homework works
# ---------------------------------------------------------------------------

def run_works(path, book, det, word_re):
    """Classify de-identified homework works: student text vs teacher text."""
    rows = _read_jsonl(path)
    out = []
    for row in rows:
        student_text = " ".join(c["body"] for c in row.get("comments", [])
                                if c.get("role") == "student" and c.get("body"))
        teacher_text = " ".join(c["body"] for c in row.get("comments", [])
                                if c.get("role") == "teacher" and c.get("body"))
        st_events, st_counts = markup_text(deid(student_text, det, word_re), book["compiled"])
        te_events, te_counts = markup_text(deid(teacher_text, det, word_re), book["compiled"])
        out.append({
            "work_ref": row["work_ref"],
            "status": row.get("status"),
            "student_chars": len(student_text),
            "teacher_chars": len(teacher_text),
            "student_moves": {m: st_counts.get(m, 0) for m in book["moves"]},
            "teacher_moves": {m: te_counts.get(m, 0) for m in book["moves"]},
            "student_episodes": len(segment_episodes(st_events)),
            "teacher_episodes": len(segment_episodes(te_events)),
        })
    covered = [r for r in out if any(r["student_moves"].values())]
    return {"works": len(out), "with_text": sum(1 for r in out if r["student_chars"]),
            "student_move_coverage": len(covered), "rows": out}


# ---------------------------------------------------------------------------
# Report
# ---------------------------------------------------------------------------

def build_report(meta, gold=None, works=None):
    labels = meta["labels"]
    move_ids = list(labels[0]["counts"]) if labels else []
    lines = [
        "# Каркасы из занятий - пилот классификатора ходов",
        "",
        "_Created: 07-12-2026 · Z8N · executor: OpenCode (SubQ Savant 1.4)_",
        "",
        "Метод: [FRAMES_FROM_LESSONS_METHOD](FRAMES_FROM_LESSONS_METHOD.md) · "
        "кодбук: [frame_codebook.yaml](../schema/frame_codebook.yaml) · "
        "каркас: [op.sandhi_split.yaml](../schema/frames/op.sandhi_split.yaml).",
        "",
        "## 1. Контракт безопасности",
        "",
        "Тела читались локально в приватном сиблинге; в этом файле - только агрегаты, "
        "`course_ref`, `quote_id = sha256[:16]` и короткие де-идентифицированные "
        "фрагменты (имена → `[ИМЯ]`). Полный JSONL с окнами и выгрузка работ лежат вне "
        "Git. Метки ходов - **эвристические кандидаты**, не преподавательский вердикт.",
        "",
        "## 2. Источники и воспроизводимость",
        "",
        "| Параметр | Значение |",
        "|---|---|",
        "| Кодбук (sha256) | `%s` |" % meta["codebook_sha256"],
        "| Рубрикатор, потреблён как есть (sha256) | `%s` |" % meta["rubricator_sha256"],
        "| Выборка | %d записей, `course_ref` = `%s` |" % (meta["subset"], meta["course_ref"]),
        "| Обработано / пропущено | %d / %d |" % (meta["processed"], meta["skipped"]),
        "| Каркасы | %s |" % ", ".join(meta["frames"]),
        "| sha256 локального JSONL | `%s` |" % meta["labels_sha256"],
        "",
        "`course_ref` восстановлен по уникальному числу строк де-id инвентаря (H8601). "
        "Пофайловый `sid` не восстанавливается: HMAC-ключ уничтожен (H8133).",
        "",
        "## 3. Покрытие ходов",
        "",
        "| Ход | Записей с ходом | Вхождений |",
        "|---|---|---|",
    ]
    for move in move_ids:
        rows = [r for r in labels if r["counts"].get(move, 0)]
        total = sum(r["counts"].get(move, 0) for r in labels)
        lines.append("| %s | %d | %d |" % (move, len(rows), total))
    labeled = [r for r in labels if r["labeled"]]
    episodes = sum(r["episodes"] for r in labels)
    coverage = 100.0 * len(labeled) / max(1, len(labels))
    lines += [
        "",
        "**Покрытие:** %d из %d записей (%.1f %%) дали хотя бы один ход; "
        "эпизодов всего: %d." % (len(labeled), len(labels), coverage, episodes),
        "",
        "## 4. Матчинг каркаса op.sandhi_split",
        "",
        "| Метрика | Значение |",
        "|---|---|",
    ]
    for fid in (labels[0]["frames"] if labels else {}):
        tot_ep = sum(r["frames"][fid]["episodes"] for r in labels if fid in r["frames"])
        tot_match = sum(r["frames"][fid]["matched"] for r in labels if fid in r["frames"])
        tot_min = sum(r["frames"][fid]["minimal_matched"] for r in labels if fid in r["frames"])
        lines.append("| %s: эпизодов / совпало / минимальная форма | %d / %d / %d |" % (
            fid, tot_ep, tot_match, tot_min))
    lines += ["", "Нарушения инвариантов (по всем записям):", ""]
    viol = collections.Counter()
    for row in labels:
        for st in row["frames"].values():
            viol.update(st["violations"])
    if viol:
        for inv, n in sorted(viol.items()):
            lines.append("- %s: %d" % (inv, n))
    else:
        lines.append("- нет")
    lines += ["", "## 5. Золото эпизодов", ""]
    if gold:
        lines += [
            "Размер золота: %d эпизодов; сопоставлено: %d; не сопоставлено: %d." % (
                gold["episodes"], gold["episodes"] - gold["unmatched"], gold["unmatched"]),
            "",
            "| Ход | TP | FP | FN | Precision | Recall |",
            "|---|---|---|---|---|---|",
        ]
        for move, st in gold["per_move"].items():
            lines.append("| %s | %d | %d | %d | %.3f | %.3f |" % (
                move, st["tp"], st["fp"], st["fn"], st["precision"], st["recall"]))
        lines += [
            "",
            "**Микро:** precision %.3f · recall %.3f · F1 %.3f." % (
                gold["precision"], gold["recall"], gold["f1"]),
            "",
            "Золото размечено одним аннотатором (не слепым) по де-идентифицированным "
            "окнам; это не преподавательская разметка и не межаннотаторское согласие.",
        ]
    else:
        lines.append("Золото не прогонялось в этом отчёте.")
    lines += ["", "## 6. Прогон по работам ДЗ", ""]
    if works:
        lines += [
            "| Метрика | Значение |",
            "|---|---|",
            "| Работ | %d |" % works["works"],
            "| С текстом студента | %d |" % works["with_text"],
            "| Студент показал хотя бы один ход | %d |" % works["student_move_coverage"],
            "",
            "Карточка Z8N называет 83 работы - это замер 12-08-2026 из "
            "`trace_reality` модели; на 07-12-2026 в проде %d работ. Цифра карточки "
            "не воспроизводится как текущая, и это записано, а не подогнано." % works["works"],
            "",
            "Ограничение: файлы работ (изображения, PDF, docx) не разбирались - "
            "классифицируется только текст комментариев. Работа без текста - "
            "`INCONCLUSIVE`, а не «ходов нет».",
        ]
        teacher_moves = collections.Counter()
        student_moves = collections.Counter()
        for row in works["rows"]:
            teacher_moves.update({k: v for k, v in row["teacher_moves"].items() if v})
            student_moves.update({k: v for k, v in row["student_moves"].items() if v})
        lines += ["", "| Ход | У студента | У преподавателя |", "|---|---|---|"]
        for move in (works["rows"][0]["student_moves"] if works["rows"] else {}):
            lines.append("| %s | %d | %d |" % (move, student_moves.get(move, 0),
                                             teacher_moves.get(move, 0)))
    else:
        lines.append("Прогон по работам не выполнялся.")
    lines += [
        "",
        "## 7. Ограничения честности",
        "",
        "- Эвристическая разметка ходов не валидирована против преподавательского "
        "золота; золото 40 эпизодов размечено одним аннотатором.",
        "- ASR-корпус без пунктуации и атрибуции спикеров: часть ходов неотличима от "
        "реплик студентов.",
        "- Уроки не несут рунг или id операции, поэтому гейт в форме ДЗ включается по "
        "подсказке в тексте задания и по флагу - это записанный остаток, не решение.",
        "",
    ]
    return "\n".join(lines)


def scan_report(report_text, det, word_re, manifest):
    failures = []
    if re.search(r"(?<![A-Za-z])[A-Za-z]:[\\/]|/Users/|/home/", report_text):
        failures.append("absolute path in report")
    for row in manifest:
        if row["old_path"] in report_text or row["dest_path"] in report_text:
            failures.append("corpus path in report")
            break
    for row in manifest:
        if row["sha256"] in report_text:
            failures.append("raw sha256 in report")
            break
    for token in word_re.findall(report_text):
        kind, _case = det.classify_token(token)
        if kind in ("name", "patr", "surn"):
            failures.append("personal token in report")
            break
    return failures


# ---------------------------------------------------------------------------
