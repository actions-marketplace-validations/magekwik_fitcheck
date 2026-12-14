#!/bin/sh
# Audits the stores that build.sh made. The vulnerable release gets a full audit and a baseline;
# the fixed release is compared with that baseline, as an upgrade pull request would be.
# Costs model time: never part of composer test.
#
#   FITCHECK_AI_COMMAND='<model command>' tools/security-realworld/run.sh WORK [case ...]
#
# Results: WORK/out/<case>-vuln and -fixed (findings.json, report.md, comparison.json).
work=${1:?usage: run.sh WORK [case ...]}; shift
here=$(cd "$(dirname "$0")" && pwd)
bin="$here/../../bin/magekwik-fitcheck"
: "${FITCHECK_AI_COMMAND:?set FITCHECK_AI_COMMAND to the model command}"
[ $# -gt 0 ] || set -- $(cut -f1 "$here/cases.tsv")
mkdir -p "$work/out" "$work/baselines"
for c in "$@"; do
  rm -f "$work/baselines/$c.json"
  "$bin" security:audit -d "$work/stores/$c-vuln" -o "$work/out/$c-vuln" --baseline="$work/baselines/$c.json" --update-baseline --timeout=900 > "$work/out/$c-vuln.log" 2>&1
  echo "$c vulnerable: exit $?"
  "$bin" security:audit -d "$work/stores/$c-fixed" -o "$work/out/$c-fixed" --baseline="$work/baselines/$c.json" --fail-on-new --timeout=900 > "$work/out/$c-fixed.log" 2>&1
  echo "$c fixed: exit $?"
done
