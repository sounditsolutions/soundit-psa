#!/usr/bin/env bash
#
# Tests for the queue worker restart in scripts/deploy.sh.
#
# Every case runs a COPY of deploy.sh against a scratch "server": a stub `ssh`
# hands the remote command to a local shell, as sshd does, so the real remote part
# runs in a scratch checkout. php, composer, chown, systemctl and sleep are stubs
# that write their calls to a log; `date +%s` is a fixed clock. No case can reach
# a real host, a real service or a real database.
#
# Run from anywhere:
#   scripts/tests/deploy-queue-restart.test.sh
#
# Exits non-zero if any assertion fails.
set -u

HERE="$(cd "$(dirname "$0")" && pwd)"
DEPLOY_SH="${DEPLOY_SH:-$HERE/../deploy.sh}"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
PASS=0
FAIL=0
[ -f "$DEPLOY_SH" ] || { echo "FATAL: $DEPLOY_SH not found"; exit 1; }

export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_SYSTEM=/dev/null
unset DEPLOY_QUEUE_SERVICE PSA_DEPLOY_GATE_OVERRIDE LC_ALL
export TZ=ABC-9                  # the server is not on UTC
REAL_DATE="$(command -v date)"
export REAL_DATE
ASKED=1800000000                 # what `date +%s` answers in every case
stamp() { TZ=UTC LC_ALL=C "$REAL_DATE" -d "@$1" '+%a %Y-%m-%d %H:%M:%S UTC'; }

STUB="$TMP/stub"
mkdir -p "$STUB"
cat >"$STUB/ssh" <<'S'
#!/bin/bash
shift
exec bash -c "$*"
S
cat >"$STUB/php" <<'S'
#!/bin/bash
echo "php $*" >>"$CASE/log"
if [ "$2" = "${PHP_FAILS_ON:-none}" ]; then exit "${PHP_RC:-1}"; fi
exit 0
S
cat >"$STUB/composer" <<'S'
#!/bin/bash
echo "composer $1" >>"$CASE/log"
S
cat >"$STUB/chown" <<'S'
#!/bin/bash
echo "chown $*" >>"$CASE/log"
exit "${CHOWN_RC:-0}"
S
cat >"$STUB/sleep" <<'S'
#!/bin/bash
echo "sleep $1" >>"$CASE/log"
S
cat >"$STUB/date" <<'S'
#!/bin/bash
if [ "$#" -eq 1 ] && [ "$1" = +%s ]; then echo "$FIXED_NOW"; exit 0; fi
exec "$REAL_DATE" "$@"
S
# systemctl answers from "$CASE/reads": one "state|start text" line per try, the
# last line repeated. The start question comes first in a try and moves on.
cat >"$STUB/systemctl" <<'S'
#!/bin/bash
echo "systemctl $*" >>"$CASE/log"
echo "arguments $#" >>"$CASE/log"
[ -f "$CASE/reads" ] || exit 1
n="$(cat "$CASE/n" 2>/dev/null || echo 0)"
case "$*" in *ExecMainStartTimestamp*) n=$((n + 1)); echo "$n" >"$CASE/n" ;; esac
line="$(sed -n "${n}p" "$CASE/reads")"
[ -n "$line" ] || line="$(tail -n 1 "$CASE/reads")"
case "$*" in
  *ActiveState*) echo "${line%%|*}" ;;
  *ExecMainStartTimestamp*)
    # A server on another zone prints a zone name that date(1) may not know.
    text="${line#*|}"
    [ "${TZ:-}" = UTC ] || text="${text/%UTC/XQZ}"
    # And on another locale it may print a day name that date(1) does not know.
    [ "${LC_ALL:-}" = C ] || [ -z "$text" ] || text="Xyz ${text#* }"
    echo "$text" ;;
esac
S
chmod +x "$STUB"/*
export PATH="$STUB:$PATH" FIXED_NOW="$ASKED"

# new_case <name> [deploy.env line] — an operator repo and a server checkout that
# is one commit behind it. Sets CASE and SHA.
new_case() {
    CASE="$TMP/$1"
    export CASE
    mkdir -p "$CASE/op/scripts"
    cp "$DEPLOY_SH" "$CASE/op/scripts/deploy.sh"
    git init -q -b main "$CASE/op"
    git init -q --bare -b main "$CASE/origin.git"
    git -C "$CASE/op" remote add origin "$CASE/origin.git"
    git -C "$CASE/op" -c user.email=t@t -c user.name=t commit -q --allow-empty -m one
    git -C "$CASE/op" push -q origin HEAD:refs/heads/main
    git clone -q "$CASE/origin.git" "$CASE/server"
    mkdir -p "$CASE/server/storage/app"
    echo data >"$CASE/server/db.sqlite"
    printf 'DB_CONNECTION=sqlite\nDB_DATABASE=db.sqlite\n' >"$CASE/server/.env"
    git -C "$CASE/op" -c user.email=t@t -c user.name=t commit -q --allow-empty -m two
    git -C "$CASE/op" push -q origin HEAD:refs/heads/main
    SHA="$(git -C "$CASE/op" rev-parse HEAD)"
    printf '#!/bin/sh\nexit 0\n' >"$CASE/gate.sh"
    chmod +x "$CASE/gate.sh"
    {
        echo 'DEPLOY_HOST=stub-host'
        echo "DEPLOY_PATH=$CASE/server"
        echo 'DEPLOY_DOMAIN=stub.invalid'
        echo "PSA_DEPLOY_GATE=$CASE/gate.sh"
        echo "PSA_DEPLOY_GATE_AUDIT=$CASE/audit.log"
        [ -z "${2:-}" ] || echo "$2"
    } >"$CASE/op/scripts/deploy.env"
    : >"$CASE/log"
}
run() {
    RC=0
    ( cd "$CASE/op" && timeout 60 bash scripts/deploy.sh "$SHA" ) >"$CASE/out" 2>"$CASE/err" || RC=$?
}
ok()  { PASS=$((PASS + 1)); }
bad() { FAIL=$((FAIL + 1)); echo "FAIL [${CASE##*/}] $1"; sed 's/^/    /' "$CASE/log" "$CASE/out" "$CASE/err"; }
is_rc()   { if [ "$RC" = "$1" ]; then ok; else bad "exit code: expected $1, got $RC"; fi; }
has()     { if grep -qF -- "$2" "$CASE/$1"; then ok; else bad "$1 lacks: $2"; fi; }
hasnt()   { if grep -qF -- "$2" "$CASE/$1"; then bad "$1 has: $2"; else ok; fi; }
count()   { local n; n="$(grep -cF -- "$2" "$CASE/$1")"; if [ "$n" = "$3" ]; then ok; else bad "$1 has '$2' $n times, expected $3"; fi; }
last()    { if tail -n 1 "$CASE/$1" | grep -qF -- "$2"; then ok; else bad "last line of $1 lacks: $2"; fi; }
is_live() { if [ "$(git -C "$CASE/server" rev-parse HEAD)" = "$SHA" ]; then ok; else bad "the server is not on the new commit"; fi; }
before()  { # before <first> <second>, whole log lines
    local a b
    a="$(grep -nxF -- "$1" "$CASE/log" | head -1 | cut -d: -f1)"
    b="$(grep -nxF -- "$2" "$CASE/log" | head -1 | cut -d: -f1)"
    if [ -n "$a" ] && [ -n "$b" ] && [ "$a" -lt "$b" ]; then ok; else bad "'$1' does not come before '$2'"; fi
}
OWN='chown -R www-data:www-data storage bootstrap/cache'
LIVE='The new code IS live'
NAMED='DEPLOY_QUEUE_SERVICE=q.service'

# The worker starts again on the third read.
new_case seen "$NAMED"
{ echo "active|$(stamp $((ASKED - 900)))"; echo 'activating|'; echo "active|$(stamp $((ASKED + 7)))"; } >"$CASE/reads"
run
is_rc 0
is_live
has out "Queue worker started again at $("$REAL_DATE" -u -d "@$((ASKED + 7))" +%Y-%m-%dT%H:%M:%SZ) (restart asked at $("$REAL_DATE" -u -d "@$ASKED" +%Y-%m-%dT%H:%M:%SZ))"
count log 'sleep 2' 2
count log 'php artisan queue:restart' 1
has log 'systemctl show -p ExecMainStartTimestamp --value -- q.service'
before 'php artisan migrate --force' 'php artisan view:cache'
before 'php artisan view:cache' 'php artisan queue:restart'
before 'php artisan queue:restart' "$OWN"
before "$OWN" 'systemctl show -p ActiveState --value -- q.service'
hasnt err "$LIVE"
hasnt out 'NOT CHECKED'

# The old worker goes on: 90 seconds of waiting, then exit 75 in plain words.
new_case not-seen "$NAMED"
echo "active|$(stamp $((ASKED - 900)))" >"$CASE/reads"
QUEUE_NEW_START=left-over run
is_rc 75
is_live
count log 'sleep 2' 45
has log "$OWN"
has err "the script saw no new start of q.service that it could read. Last start text: $(stamp $((ASKED - 900))), state: active."
has out '=== Deploy complete ==='
last err "$LIVE and the deploy is finished; do not deploy again or roll back for this. Only the background worker was not seen to restart and run"

# A start in the same second as the request is not proof.
new_case same-second "$NAMED"
echo "active|$(stamp "$ASKED")" >"$CASE/reads"
run
is_rc 75

# A later start of a service that is not active now is not proof either.
new_case not-active "$NAMED"
echo "failed|$(stamp $((ASKED + 7)))" >"$CASE/reads"
run
is_rc 75
has err "q.service started again ($(stamp $((ASKED + 7)))), but the script did not see it active with a new start that it could read. State read with that start: failed."
hasnt err 'no new start'
last err 'was not seen to restart and run'

# Nor is one that has stopped: "inactive" is not "active".
new_case stopped "$NAMED"
echo "inactive|$(stamp $((ASKED + 7)))" >"$CASE/reads"
run
is_rc 75
has err 'State read with that start: inactive.'

# The old worker is active on one read, the new start has failed on the next.
new_case old-active-new-failed "$NAMED"
{ echo "active|$(stamp $((ASKED - 900)))"; echo "failed|$(stamp $((ASKED + 7)))"; } >"$CASE/reads"
run
is_rc 75
has err 'State read with that start: failed.'

# One new start with two states: the warning shows the last one.
new_case starts-then-fails "$NAMED"
{ echo "activating|$(stamp $((ASKED + 7)))"; echo "failed|$(stamp $((ASKED + 7)))"; } >"$CASE/reads"
run
is_rc 75
has err 'State read with that start: failed.'

# A service that is still starting is not proof either.
new_case still-starting "$NAMED"
echo "activating|$(stamp $((ASKED + 7)))" >"$CASE/reads"
run
is_rc 75
has err 'State read with that start: activating.'

# It is still starting on one read and active on the next: the wait goes on.
new_case starts-slowly "$NAMED"
{ echo "activating|$(stamp $((ASKED + 7)))"; echo "active|$(stamp $((ASKED + 7)))"; } >"$CASE/reads"
run
is_rc 0
count log 'sleep 2' 1

# Two new starts: the warning shows the last one and the state read with that one.
new_case two-starts "$NAMED"
{ echo "activating|$(stamp $((ASKED + 7)))"; echo "failed|$(stamp $((ASKED + 9)))"; } >"$CASE/reads"
run
is_rc 75
has err "q.service started again ($(stamp $((ASKED + 9)))), but the script did not see it active with a new start that it could read. State read with that start: failed."

# After a new start, a read with an old start or with one that date(1) cannot read
# changes neither the start nor the state in the warning.
for LATER in "old|$(stamp $((ASKED - 900)))" 'odd|Xyz 2027-01-15 08:00:07 XQZ'; do
  new_case "${LATER%%|*}-later" "$NAMED"
  { echo "activating|$(stamp $((ASKED + 7)))"; echo "active|${LATER#*|}"; } >"$CASE/reads"
  run
  is_rc 75
  has err "q.service started again ($(stamp $((ASKED + 7)))), but the script did not see it active with a new start that it could read. State read with that start: activating."
done

# A new start is read once and no start after it: the warning keeps that start and
# the state that was read with it.
new_case start-lost "$NAMED"
{ echo "activating|$(stamp $((ASKED + 7)))"; echo 'active|'; } >"$CASE/reads"
run
is_rc 75
has err "q.service started again ($(stamp $((ASKED + 7)))), but the script did not see it active with a new start that it could read. State read with that start: activating."

# A new start whose state cannot be read.
new_case no-state "$NAMED"
echo "|$(stamp $((ASKED + 7)))" >"$CASE/reads"
run
is_rc 75
has err 'State read with that start: unknown.'

# A start text that date(1) cannot read is skipped, and the wait goes on.
new_case odd-text "$NAMED"
{ echo 'active|not a date'; echo "active|$(stamp $((ASKED + 7)))"; } >"$CASE/reads"
run
is_rc 0
count log 'sleep 2' 1

# Only start texts that date(1) cannot read: the warning says that it could read none.
new_case odd-only "$NAMED"
echo 'active|Xyz 2027-01-15 08:00:07 XQZ' >"$CASE/reads"
run
is_rc 75
has err 'the script saw no new start of q.service that it could read. Last start text: Xyz 2027-01-15 08:00:07 XQZ, state: active.'

# No start time at all (an unknown service name). An empty text is midnight today
# to date(1), so the clock here is long past: midnight today would be a later start.
new_case no-start "$NAMED"
echo 'active|' >"$CASE/reads"
FIXED_NOW=1000000000 run
is_rc 75
has err 'Last start text: none'

# systemctl itself fails.
new_case no-systemctl "$NAMED"
run
is_rc 75
has log "$OWN"
has err 'Last start text: none, state: unknown.'

# queue:restart fails: every later step still runs, and there is nothing to wait for.
new_case ask-fails "$NAMED"
echo "active|$(stamp $((ASKED + 7)))" >"$CASE/reads"
PHP_FAILS_ON=queue:restart run
is_rc 75
is_live
has log "$OWN"
hasnt log systemctl
has err "'php artisan queue:restart' failed"
last err "$LIVE"

# queue:restart fails and then a later step does too: that step's own code is kept.
new_case ask-fails-chown-fails "$NAMED"
PHP_FAILS_ON=queue:restart CHOWN_RC=3 run
is_rc 3
hasnt err "$LIVE"

# No service name: the worker is still asked, nothing is checked, and it is said twice.
new_case no-name
run
is_rc 0
has log 'php artisan queue:restart'
has log "$OWN"
hasnt log systemctl
count out 'Queue worker restart NOT CHECKED: DEPLOY_QUEUE_SERVICE is not set' 2
last out 'Queue worker restart NOT CHECKED'

# No name and the request fails: still 75.
new_case no-name-ask-fails
PHP_FAILS_ON=queue:restart run
is_rc 75
has log "$OWN"
has err "'php artisan queue:restart' failed"
hasnt out 'NOT CHECKED'

# A real failure keeps its own code and is never told as "live".
new_case migrate-fails "$NAMED"
PHP_FAILS_ON=migrate PHP_RC=9 run
is_rc 9
hasnt log queue:restart
hasnt err "$LIVE"
hasnt out '=== Deploy complete ==='

# 75 is kept for the worker: a step that happens to exit 75 becomes 1.
new_case migrate-75 "$NAMED"
PHP_FAILS_ON=migrate PHP_RC=75 run
is_rc 1
hasnt err "$LIVE"

# The name reaches the server as one word and is not run by the server's shell.
ODD='q w'"'"'; touch ran-as-code #$(touch ran-as-code)'
new_case odd-name "DEPLOY_QUEUE_SERVICE=$(printf '%q' "$ODD")"
echo "active|$(stamp $((ASKED + 7)))" >"$CASE/reads"
run
is_rc 0
has log "systemctl show -p ActiveState --value -- $ODD"
count log 'arguments 6' 2
if [ -z "$(find "$CASE" -name ran-as-code)" ]; then ok; else bad 'the service name ran as code'; fi

echo
echo "deploy queue restart tests: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
