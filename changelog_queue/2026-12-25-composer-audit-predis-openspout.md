# Composer audit: predis 3.8.1 → 3.8.2 и openspout 4.32.0 → 4.33.1 (lock-only, advisories 25-12-2026)

_Created: 25-12-2026 · Last updated: 25-12-2026_

25-12-2026 ночью (00:58–00:59 UTC) вышли три адвизори, и шаг «Composer security audit (locked dependencies)» в обязательной проверке `PHP 8.3 — tests` покраснел на каждом PR: `predis/predis` 3.8.1 — «String client options can be called as PHP functions» (low, GHSA-wq5p-q267-q2qv) и «TLS settings not applied to discovered cluster and replication nodes» (medium, GHSA-694h-p8j6-pw4j), оба лечатся ≥ 3.8.2; `openspout/openspout` 4.32.0 — «ODS and XLSX readers: unbounded attributes in a crafted file cause memory exhaustion (DoS)» (GHSA-84qc-g7hh-cwgg, диапазон ≥3.4.0 ≤4.33.0). Тот же паттерн, что cross-spawn 01-12-2026: `composer update predis/predis openspout/openspout` поднимает лочные версии внутри существующих констрейнтов (`^3.6` и транзитивный) — 3.8.2 и 4.33.1, только lock (40 строк), код не тронут, `composer audit` чист. Тесты-смоук затронутых классов H8973 зелёные.

_Dr. Mārcis Gasūns_
