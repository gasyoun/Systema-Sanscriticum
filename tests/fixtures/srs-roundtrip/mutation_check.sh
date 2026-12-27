#!/usr/bin/env bash
# H9300 — mutation check for the SRS round-trip regression tests.
#
#   bash tests/fixtures/srs-roundtrip/mutation_check.sh
#
# Each mutation is applied to ONE product file, the two regression suites are run, and the file is
# restored from HEAD. A mutation counts as DETECTED when the suite that owns the behaviour fails.
# Independence: the other suite must still pass under that mutation.
#
#   M1a  direction: drop the exported-header guess        (reverts PR #5768 — real-world regression)
#   M1b  direction: swap back_front -> front_back on import (the literal handoff mutation)
#   M2a  composite key: glue pack|lemma without the length prefix (reverts PR #5765)
#   M2b  composite key: glue pack and lemma with no separator at all
#
# Refuses to run when the two product files carry uncommitted changes. Synthetic SQLite only.
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"
IMPORTER="app/Filament/Imports/SrsCardImporter.php"
DECK="app/Support/StartChteniyaSrsDeck.php"
CSV_SUITE="tests/Feature/Srs/SrsCardCsvRoundtripIntegrityTest.php"
TSV_SUITE="tests/Feature/StartChteniya/CohortSrsDeckRoundtripIntegrityTest.php"
PHPUNIT="vendor/bin/phpunit --colors=never"

if ! { git diff --quiet HEAD -- "$IMPORTER" && git diff --quiet HEAD -- "$DECK"; }; then
  echo "REFUSED: $IMPORTER or $DECK has uncommitted changes — the check restores them from HEAD." >&2
  exit 2
fi
restore() { git checkout -q HEAD -- "$IMPORTER" "$DECK"; }
trap restore EXIT

mutate() { # mutate <file> <python replace-file>
  python3 - "$1" "$2" <<'PY'
import sys
path, script = sys.argv[1], sys.argv[2]
source = open(path, encoding="utf-8").read()
old, new = open(script, encoding="utf-8").read().split("\n<==>\n")
assert source.count(old) == 1, f"anchor found {source.count(old)} times in {path}"
open(path, "w", encoding="utf-8").write(source.replace(old, new))
PY
  php -l "$1" > /dev/null
}

suite() { # suite <name> <file>  -> prints PASSED or "FAILED (<failing tests>)"
  local out status
  out=$($PHPUNIT --testdox "$2" 2>&1) && status=0 || status=$?
  if [ "$status" -eq 0 ]; then
    echo "PASSED"
  else
    echo "FAILED [$(printf '%s\n' "$out" | grep -E '✘' | sed -E 's/^ *✘ //; s/ with data set.*//' | paste -sd ';' -)]"
  fi
}

row() { # row <label> <csv-result> <tsv-result> <owner: csv|tsv>
  local ok=NO owner_result other_result
  if [ "$4" = "csv" ]; then owner_result=$2; other_result=$3; else owner_result=$3; other_result=$2; fi
  if [ "$owner_result" != "PASSED" ] && [ "$other_result" = "PASSED" ]; then ok=DETECTED; fi
  printf '%-30s | csv %-48s | tsv %-70s | %s\n' "$1" "$2" "$3" "$ok"
  [ "$ok" = "DETECTED" ] || FAILED=1
}

FAILED=0
echo "control (no mutation)            | csv $(suite csv "$CSV_SUITE") | tsv $(suite tsv "$TSV_SUITE")"

mutate "$IMPORTER" <(cat <<'M'
                ->guess(['Направление'])
<==>
M
)
row "M1a  drop header guess (#5768)" "$(suite csv "$CSV_SUITE")" "$(suite tsv "$TSV_SUITE")" csv
restore

mutate "$IMPORTER" <(cat <<'M'
                ->guess(['Направление'])
<==>
                ->guess(['Направление'])
                ->fillRecordUsing(function (SrsCard $record, mixed $state): void {
                    $record->direction = $state === 'back_front' ? 'front_back' : $state;
                })
M
)
row "M1b  back_front -> front_back" "$(suite csv "$CSV_SUITE")" "$(suite tsv "$TSV_SUITE")" csv
restore

mutate "$DECK" <(cat <<'M'
        return strlen($pack).':'.$pack.'|'.($fields['lemma_slp1'] ?? '');
<==>
        return $pack.'|'.($fields['lemma_slp1'] ?? '');
M
)
row "M2a  glue pack|lemma (#5765)" "$(suite csv "$CSV_SUITE")" "$(suite tsv "$TSV_SUITE")" tsv
restore

mutate "$DECK" <(cat <<'M'
        return strlen($pack).':'.$pack.'|'.($fields['lemma_slp1'] ?? '');
<==>
        return $pack.($fields['lemma_slp1'] ?? '');
M
)
row "M2b  concatenate pack+lemma" "$(suite csv "$CSV_SUITE")" "$(suite tsv "$TSV_SUITE")" tsv
restore

mutate "$IMPORTER" <(cat <<'M'
                ->guess(['Направление'])
<==>
                ->guess(['Направление'])
                ->fillRecordUsing(function (SrsCard $record, mixed $state): void {
                    $record->direction = $state === 'back_front' ? 'front_back' : $state;
                })
M
)
mutate "$DECK" <(cat <<'M'
        return strlen($pack).':'.$pack.'|'.($fields['lemma_slp1'] ?? '');
<==>
        return $pack.'|'.($fields['lemma_slp1'] ?? '');
M
)
both_csv=$(suite csv "$CSV_SUITE"); both_tsv=$(suite tsv "$TSV_SUITE")
restore
if [ "$both_csv" != "PASSED" ] && [ "$both_tsv" != "PASSED" ]; then both=DETECTED; else both=MISSED; FAILED=1; fi
printf '%-34s | csv %-62s | tsv %-62s | %s\n' "M1b + M2a together" "$both_csv" "$both_tsv" "$both"

git diff --quiet HEAD -- "$IMPORTER" "$DECK" || { echo "RESTORE FAILED: product files differ from HEAD" >&2; exit 3; }
[ "$FAILED" -eq 0 ] && echo "MUTATION CHECK: all mutations detected independently, product files restored" || echo "MUTATION CHECK: A MUTATION WAS MISSED"
exit "$FAILED"
