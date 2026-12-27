#!/usr/bin/env bash
# test_restore_drill_stub_restic.sh — the stub restic binary used by
# test_restore_drill.sh (H6307/H9152). Installed as "$TMP/bin/restic" on PATH by
# the suite; every call is logged for the leak/args checks. Extracted from the
# suite heredoc to stay under the repo token-size gate (20 000 B/file).
#
# Stub modes (env, set by the suite):
#   STUB_MODE=ok            snapshots + restore + ls + dump all succeed
#   STUB_MODE=unordered     snapshots JSON returned out of chronological order
#   STUB_MODE=fail-snap     snapshots exits 1
#   STUB_MODE=fail-restore  restore exits 7
#   STUB_MODE=empty         restore exits 0 having placed nothing
#   STUB_FIXTURE            bytes the stub restores and dump serves (repository side)
#   STUB_FIXTURE2           optional second manifest entry (second.sql.gz)
#   STUB_MISSING_ONE=1      restore drops the second file yet exits 0 (H9152 missing gzip)
#   STUB_SUBSTITUTE=<file>  restore places DIFFERENT valid-gzip bytes while dump serves
#                           the original fixture (H9152 exit-0 byte substitution)
#   RESTIC_TEST_ARGS_LOG    argv log for assertions and leak sweeps
#!/usr/bin/env bash
echo "restic $*" >> "${RESTIC_TEST_ARGS_LOG:?}"
case "${STUB_MODE:-ok}" in
  unordered)
    case " $* " in *" snapshots "*) echo '[{"id":"aaaaaaaabbbbbbbbaaaaaaaabbbbbbbbaaaaaaaabbbbbbbbaaaaaaaabbbbbbbb","time":"2026-01-01T00:00:00Z"},{"id":"ccccccccddddddddccccccccddddddddccccccccddddddddccccccccdddddddd","time":"2026-01-02T00:00:00Z"}]'; exit 0 ;; esac ;;
  fail-snap) echo '[{"id":"deadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef","time":"2026-01-01T00:00:00Z"}]'; exit 1 ;;
  fail-restore)
    case " $* " in *" snapshots "*) echo '[{"id":"cafebabecafebabecafebabecafebabecafebabecafebabecafebabecafebabe","time":"2026-01-01T00:00:00Z"}]'; exit 0 ;; esac
    echo "stub restore explosion" >&2
    exit 7 ;;
esac
case " $* " in
  *" snapshots "*)
    echo '[{"id":"deadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef","time":"2026-01-01T00:00:00Z"}]'
    exit 0 ;;
  *" restore "*)
    tgt=""
    prev=""
    for a in "$@"; do
      if [ "$prev" = "--target" ]; then tgt="$a"; fi
      prev="$a"
    done
    if [ -n "$tgt" ] && [ -n "${STUB_FIXTURE:-}" ]; then
      mkdir -p "$tgt/var/backups"
      if [ "$STUB_MODE" = empty ]; then exit 0; fi
      cp "$STUB_FIXTURE" "$tgt/var/backups/dump.sql.gz"
      if [ -n "${STUB_FIXTURE2:-}" ] && [ -z "${STUB_MISSING_ONE:-}" ]; then
        cp "$STUB_FIXTURE2" "$tgt/var/backups/second.sql.gz"
      fi
      if [ -n "${STUB_SUBSTITUTE:-}" ]; then
        cp "$STUB_SUBSTITUTE" "$tgt/var/backups/dump.sql.gz"
      fi
    fi
    echo "restored 1 files"
    exit 0 ;;
  *" ls "*)
    echo "snapshot stub of [/var/backups] at 2026-01-01T00:00:00Z filtered by []:"
    echo "/var/backups/dump.sql.gz"
    if [ -n "${STUB_FIXTURE2:-}" ]; then echo "/var/backups/second.sql.gz"; fi
    exit 0 ;;
  *" dump "*)
    case "$*" in
      *" second.sql.gz"*) [ -n "${STUB_FIXTURE2:-}" ] && cat "$STUB_FIXTURE2" ;;
      *) cat "${STUB_FIXTURE:?}" ;;
    esac
    exit 0 ;;
esac
exit 0
