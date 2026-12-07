# Fail-closed гейт против новых MD5/SHA-1-вызовов

В CI и локально (`composer check:legacy-hashes`) новые `md5()`/`sha1()` — включая `hash('md5'|'sha1')` и `hash_hmac` — в `app/` и `config/` теперь отклоняются до установки зависимостей. Унаследованные 16 вызовов в 13 файлах зафиксированы в `scripts/legacy_hash_allowlist.json` с причиной и ожидаемым счётчиком; дрейф реестра тоже красный. Политика — `docs/LEGACY_HASH_GATE.md`. Деньги/доступ и прод не трогались.
