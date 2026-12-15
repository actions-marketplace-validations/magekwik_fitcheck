#!/bin/sh
# Offline pull request gate on the stores that build.sh made, in both directions, with no model:
# "introduce" makes a baseline from the fixed release and checks the vulnerable one (a pull request
# that adds the bug); "upgrade" does the reverse (a pull request that installs the fix).
#
#   tools/security-realworld/gate.sh WORK [CASES]
#
# Exit 1 means --fail-on-new failed the pull request. Logs: WORK/gate/<case>-intro.log, -up.log.
work=${1:?usage: gate.sh WORK [CASES]}
here=$(cd "$(dirname "$0")" && pwd)
bin="$here/../../bin/magekwik-fitcheck"
cases=${2:-cases.tsv}
mkdir -p "$work/gate"
for c in $(cut -f1 "$here/$cases"); do
  g="$work/gate/$c"; rm -f "$g-f.json" "$g-v.json"
  "$bin" security:audit -d "$work/stores/$c-fixed" -o "$g-f" --offline --baseline="$g-f.json" --update-baseline >/dev/null 2>&1
  "$bin" security:audit -d "$work/stores/$c-vuln" -o "$g-fv" --offline --baseline="$g-f.json" --fail-on-new >"$g-intro.log" 2>&1; a=$?
  "$bin" security:audit -d "$work/stores/$c-vuln" -o "$g-v" --offline --baseline="$g-v.json" --update-baseline >/dev/null 2>&1
  "$bin" security:audit -d "$work/stores/$c-fixed" -o "$g-vf" --offline --baseline="$g-v.json" --fail-on-new >"$g-up.log" 2>&1; b=$?
  echo "$c introduce=$a upgrade=$b"
done
