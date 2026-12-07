# Метадок — Каркасы из занятий (Z8N)

_Created: 07-12-2026 · Last updated: 07-12-2026_

Спутник документа
[FRAMES_FROM_LESSONS_METHOD.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/pedagogy/FRAMES_FROM_LESSONS_METHOD.md).

---

## Назначение

Дать учебному контуру Systema промежуточный язык между моделью H2585 (что за операция
и что можно делегировать ИИ) и формой сдачи ДЗ (что студент обязан показать): **каркас**
эпизода — ходы преподавания, их порядок и инвариант. Метод отвечает на вопрос «как из
стенограмм занятий получается проверяемое требование к работе студента», а не «какие
метки поставить на реплики».

## Аудитория

MG; сессии агентов, правящие `frame_codebook.yaml`, `frames/*.yaml` и классификатор;
преподаватели, которым форма ДЗ предъявляет требования.

## Провенанс

- **Handoff.** Z8N (GTD-строка, минчена 07-12-2026 из грилла AI Didactics).
- **Решение-источник.** [GRILL_DECISIONS_AI_DIDACTICS_YANDEX_2026-12-07.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/GRILL_DECISIONS_AI_DIDACTICS_YANDEX_2026-12-07.md)
  (Q2, Q3, Q6) и модель [ARCHITECTURE_AI_NATIVE_PEDAGOGICAL_DESIGN_MODEL.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/ARCHITECTURE_AI_NATIVE_PEDAGOGICAL_DESIGN_MODEL.md).
- **Образец инструмента.** H8534 / [ADR-0018](https://github.com/gasyoun/Uprava/blob/main/docs/adr/0018-stenogrammy-methodology-pilot.md):
  контракт 152-ФЗ, де-ид сначала, JSONL вне Git, агрегатный отчёт.
- **Материал.** 89 записей «Бюлероведение 2023-2024», тела локально в приватном сиблинге;
  эталон снятия сандхи — DCS-gold (CoNLL-U).
- **Исполнитель.** OpenCode (SubQ Savant 1.4), 07-12-2026.

## Что держится на чём

| Утверждение | Основание | Прочность |
|---|---|---|
| Ход можно определить по лексическому сигналу | Кодбук + 89 записей | Эвристика: P 0,856 / R 0,365 на золоте 40 эпизодов |
| Инварианты описывают форму эпизода | 5 правил, проверены на 4 640 эпизодах | Нарушения есть у всех (INV2 623) — правило описывает, а не идеализирует |
| Студенты не показывают ходы в ДЗ | 15 из 68 работ с текстом дали ход | Ограничено текстом; 131 работа без текста — `INCONCLUSIVE` |
| Гейт должен быть OFF по умолчанию | Урок не несёт рунг/операцию | Механически: гейт зависит от флага и текста задания |

## Ранжированный бэклог улучшений

1. **Семантический слой классификатора** — recall 0,365 на функциональных ходах без cue-слов
   (`worked`, `meta`, `repair`, `check`). Пороги не подкручивать: нужен контекстный слой.
2. **Маркер «урок → операция/рунг»** в следе Systema — без него гейт ДЗ не различает A2 и C1
   и обязан оставаться OFF.
3. **OCR файлов работ** (131 работа) — иначе прогон по работам видит только текст.
4. **Второй аннотатор золота** — сейчас золото размечено одним (не слепым) аннотатором.
5. **Расширить каркас за пределы op.sandhi_split** (op.morph_parse, op.translate_learning).

## Ограничения

- Золото не преподавательское и не межаннотаторское согласие.
- ASR-корпус без пунктуации и атрибуции спикеров.
- Доли работ и ходов ограничены текстовым слоем и одним курсом.

## Смежные документы

- [FRAMES_FROM_LESSONS_PILOT_2026-12-07.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/pedagogy/FRAMES_FROM_LESSONS_PILOT_2026-12-07.md) — агрегатный отчёт прогона
- [frame_codebook.yaml](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/schema/frame_codebook.yaml) — кодбук ходов и инвариантов
- [op.sandhi_split.yaml](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/schema/frames/op.sandhi_split.yaml) — первый каркас

## Журнал ревизий

| Дата | Что изменилось | Кто |
|---|---|---|
| 07-12-2026 | Создано: кодбук, каркас op.sandhi_split, классификатор, золото 40 эпизодов, пилот на 89 записях и 199 работах, гейт ДЗ за флагом | OpenCode (SubQ Savant 1.4), Z8N |
