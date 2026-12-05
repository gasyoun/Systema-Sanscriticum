<?php

declare(strict_types=1);

/*
 | H8792 — Nala XII.4–7 one-week learner recall pilot.
 |
 | The pilot rides the EXISTING course reader and the EXISTING private SRS deck:
 | nothing here creates a second reader, a second entitlement system or a second
 | card store. This file only says which course(s) carry the recall surfaces and
 | how long "one week" is.
 |
 | `courses` is the cohort_courses key (the same key the reader is addressed by),
 | NOT the Course row slug. A course absent from this list keeps the reader
 | read-only exactly as H2168 left it: no «в колоду» button, no recall prompt, no
 | recall routes (404). Tests override this list; production opts in via env.
 */
return [
    /*
     | Cohort-course keys allowed to save words and run the one-week check.
     | Default is the H8792 pilot course only.
     */
    'courses' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('RECALL_PILOT_COURSES', 'nala-reading')),
    ))),

    /*
     | Due boundary: a saved word becomes answerable exactly N days after the
     | save. 7 = "one week" from the confirmed baseline spec. Kept as config, not
     | a hardcoded literal, so a test or a later pilot can pin a different window
     | without touching the service.
     */
    'due_days' => (int) env('RECALL_PILOT_DUE_DAYS', 7),

    /*
     | Answer length. A one-line free-text gloss is the expected shape; the cap
     | is a guard against a pasted essay, not a pedagogical rule.
     */
    'answer_max_chars' => 2000,
];
