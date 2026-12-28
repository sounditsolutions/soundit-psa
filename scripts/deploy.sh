#!/bin/bash
# Deploy soundit-psa to VPS
# Usage: bash scripts/deploy.sh [REVIEWED_REF]
#
# REVIEWED_REF (optional): the exact reviewed commit/ref to deploy (e.g. a SHA or
# tag that is ALREADY on origin via the review/merge gate). Defaults to
# origin/<DEPLOY_BRANCH> (origin/main). The deploy fast-forwards the VPS checkout
# to this ref ff-only, so a diverged production checkout FAILS LOUD instead of
# silently creating a merge commit on prod (so-e67m cutover-safety).
#
# Real deploy targets are read from scripts/deploy.env (gitignored). Copy
# scripts/deploy.env.example to scripts/deploy.env and fill in your values.

set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="$SCRIPT_DIR/deploy.env"

if [ ! -f "$ENV_FILE" ]; then
  echo "Error: $ENV_FILE not found." >&2
  echo "Copy scripts/deploy.env.example to scripts/deploy.env and fill in your values." >&2
  exit 1
fi

set -a
# shellcheck source=/dev/null
. "$ENV_FILE"
set +a

# Absolute path of the file bash is actually executing, for the deploy gate: it
# hashes this file and passes only if the blob equals scripts/deploy.sh at the
# sha being deployed OR at the sha already deployed -- the deploy checkout still
# sits at the deployed sha while a change to this file deploys, so the OLD
# script is the one running -- and its PASS line names which leg matched. Any
# other blob is refused. BOTH halves of the path are re-derived here from
# ${BASH_SOURCE[0]} itself, using ONLY shell builtins and parameter expansion
# -- deliberately NOT from SCRIPT_DIR, which is assigned above, BEFORE
# deploy.env is sourced under `set -a`, and so is reassignable by that
# gitignored, ungated file: taking the directory from it would let a
# `SCRIPT_DIR=/tmp/decoy` line aim the gate at a pristine copy while this file
# is the one running.
#
# Assigning after the source, and `readonly`, guard only against an ACCIDENTAL
# PSA_DEPLOY_SELF= collision in deploy.env (if the name is already readonly the
# assignment fails and `set -e` aborts, which is the correct direction to fail).
# They are NOT a boundary against a hostile deploy.env: that file is executed as
# shell code in this shell (`. "$ENV_FILE"`), so it can shadow `export` and
# `readonly` with functions, install a trap, or exec something else entirely.
# A real boundary would require not sourcing it as code at all.
# The derivation must not route through anything deploy.env can reassign with a
# plain variable line: `dirname` is an external resolved through PATH (bash
# flushes its command hash when PATH is assigned, so the earlier SCRIPT_DIR use
# does not protect a later one), and `cd` consults CDPATH for a bare relative
# operand -- and `bash scripts/deploy.sh`, the documented invocation, yields
# exactly that form. Either one would aim the gate at a pristine decoy while
# this file is the one running, which is the attack this block exists to stop.
# So: directory half by parameter expansion, and the `cd` builtin run with
# CDPATH emptied, -P, and -- .
_psa_self_dir="${BASH_SOURCE[0]%/*}"
if [ "$_psa_self_dir" = "${BASH_SOURCE[0]}" ]; then
  _psa_self_dir="."   # no slash at all: the script is in the cwd
elif [ -z "$_psa_self_dir" ]; then
  _psa_self_dir="/"   # path was /name: the directory is the root
fi
PSA_DEPLOY_SELF="$(CDPATH= cd -P -- "$_psa_self_dir" && pwd -P)/${BASH_SOURCE[0]##*/}"
unset _psa_self_dir
export PSA_DEPLOY_SELF
readonly PSA_DEPLOY_SELF

: "${DEPLOY_HOST:?not set in scripts/deploy.env}"
: "${DEPLOY_PATH:?not set in scripts/deploy.env}"
: "${DEPLOY_DOMAIN:?not set in scripts/deploy.env}"

DEPLOY_BRANCH="${DEPLOY_BRANCH:-main}"
# Deploy a ref that is ALREADY on origin (landed via the review/merge gate). We do
# NOT push local state from here — the deploy target is origin's reviewed ref, never
# whatever happens to be checked out on the deploying box. so-e67m: this replaces the
# old 'git push' (unpinned local branch) + VPS 'git pull' (unconditional non-ff merge).
REVIEWED_REF="${1:-origin/$DEPLOY_BRANCH}"
# Fold CR/LF/TAB out of the ref BEFORE anything echoes it. A git ref cannot
# contain them, so nothing legitimate is lost and nothing resolvable changes —
# but this value is echoed to stdout twice and appended to the gate audit log,
# and a newline in it would let a caller inject a whole extra line into either.
# The line that matters is the GATE-RESOLVED record below, whose only value is
# being true; a second, perfectly-formed record for a deploy that never
# happened is worse than no record. Fixed here, at the single point of entry,
# rather than at each place the value is printed.
REVIEWED_REF="${REVIEWED_REF//[$'\n\r\t']/ }"

echo "=== Deploying to $DEPLOY_HOST ==="
echo "Target ref: $REVIEWED_REF (must already be on origin — land code via the review gate, not this script)"

# =============================================================================
# REVIEW GATE (so-xodo5, for so-kvdoh). Refuses a deploy whose window contains
# held or un-approved work.
#
# Before this block, deploy.sh contained ZERO gate lines — "nothing ungated
# reaches clients" was a BEHAVIOUR, not a control: it held only while whoever
# ran the deploy remembered to read bead metadata first. On 2026-07-26 that was
# tested for real — 17 commits and 4 migrations from two PRs, both carrying an
# explicit "DO NOT MERGE" hold (one with an unresolved auth-bypass blocker),
# reached main. The only thing between that and production was a person
# choosing to check.
#
# ⭐ IT FAILS CLOSED. A missing or non-executable gate is a REFUSAL, never a
# skip — otherwise deleting one file silently disables the whole control and
# "the gate is absent" becomes indistinguishable from "the gate passed".
# =============================================================================
REPO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
PSA_GATE="${PSA_DEPLOY_GATE:-/home/charlie/soundit-office/scripts/psa-deploy-gate.sh}"

# Audit destinations, resolved ONCE here rather than inside the gate-missing
# override branch below, because the GATE-RESOLVED record needs them on every
# path — including the paths that never reach that branch. Defaults unchanged.
# ⚠ COUPLING: this path points at the office city from a file in the client
# repo. Move or rename that directory and records stop being written there —
# which is exactly why both writers below fall back and shout instead of
# failing silently.
_PSA_AUDIT="${PSA_DEPLOY_GATE_AUDIT:-/home/charlie/soundit-office/.gc/psa-deploy-gate.log}"
_PSA_AUDIT_FB="${PSA_DEPLOY_GATE_AUDIT_FALLBACK:-${TMPDIR:-/tmp}/psa-deploy-gate.audit.log}"

# =============================================================================
# GATE IDENTITY RECORD (card 6a9a2420). Names the gate that is ABOUT to be
# consulted, before either branch below, so it is recorded on the refusal, the
# override and the success paths alike.
#
# Why the success path needed this at all: PSA_GATE is resolved directly above
# and invoked well below, and until this block the resolved path reached the
# operator ONLY from the refusal message — i.e. exactly when the gate did NOT
# run. A substituted gate that returns PASS left the deploy log unable to say
# which file passed it.
#
# ⭐ THIS IS DETECTION, NOT A BOUNDARY, and the distinction is not decoration:
#   * `sha256sum` is an external resolved through PATH, and PATH is assignable
#     from the gitignored scripts/deploy.env, which is sourced under `set -a`
#     as shell code in this shell (the same trap documented at lines 43-49 for
#     `dirname`). A hostile deploy.env can shadow the hasher, or this echo.
#   * So this catches substitution by ACCIDENT, drift, and a stale deploy.env,
#     and it is honest evidence in the log afterwards. It stops nothing.
# The path/hash pair is what makes it useful: a same-path different-content
# swap has an unchanged `gate=` and a changed `sha256=`.
#
# The resolved AUDIT paths are named on the line too, and the line goes to
# STDOUT, not only to the audit log. PSA_DEPLOY_GATE_AUDIT is set by the same
# deploy.env this record is a control on, so a record whose only destination
# that file chooses is not a control on that file — one edit would move both
# the gate and the evidence of the gate. Stdout is a SECOND destination that
# deploy.env does not select, and naming the audit path on it is what makes
# RELOCATING the log visible.
# ⚠ Stdout is NOT out of that file's reach, and an earlier draft of this
#   comment said it was. deploy.env is sourced as shell — not read as a list of
#   values — so it can `exec 1>/dev/null`, or define an `echo` function, and
#   suppress this line as easily as it can move the log. Two destinations that
#   must BOTH be subverted is a higher bar and a second thing to get wrong. It
#   is not a boundary; see above.
#
# ⭐ NOTHING HERE MAY REFUSE A DEPLOY. This runs under `set -e`; the
# `[ ! -x "$PSA_GATE" ]` check below is the intended refusal point for a
# missing gate, and this block is not (line numbers deliberately not cited —
# this insertion moved them once already). A gate that is not there records as
# ABSENT and a present-but-unreadable one as UNREADABLE — readability and
# executability are independent bits, and a 0111 gate still satisfies the `-x`
# contract below and RUNS — a missing or broken hasher degrades to UNHASHED, an
# unwritable audit log warns and continues. A control that can brick the deploy
# path it observes is worse than the blindness it fixes.
# =============================================================================
if [ ! -e "$PSA_GATE" ]; then
  # No file at all. The `[ ! -x ]` refusal below is the place that rules on it;
  # this only names it.
  _psa_gate_hash="ABSENT"
elif [ ! -r "$PSA_GATE" ]; then
  # Present, but we cannot read it to hash it. NOT the same as absent: `-r` and
  # `-x` are independent, so an execute-only gate reaches the refusal check
  # below, passes it, and is INVOKED. Writing ABSENT for a gate that actually
  # ran states the opposite of what happened, in the one record whose only
  # value is being true.
  _psa_gate_hash="UNREADABLE"
elif _psa_gate_hash="$(sha256sum -- "$PSA_GATE" 2>/dev/null)"; then
  _psa_gate_hash="${_psa_gate_hash%% *}"
  # A hasher that exits 0 but prints nothing must not read as a blank hash.
  [ -n "$_psa_gate_hash" ] || _psa_gate_hash="UNHASHED"
else
  # Absent, shadowed, or failing sha256sum. Recorded as such rather than
  # aborting: the deploy is not less safe than it was before this block.
  _psa_gate_hash="UNHASHED"
fi
# Same zero-exit-but-silent case the hasher is guarded against, one line up: a
# shadowed `date` that prints nothing would otherwise produce a timestampless
# line that still looks well-formed and matches no sentinel.
_psa_ts="$(date -u +%Y-%m-%dT%H:%M:%SZ 2>/dev/null || echo UNDATED)"
[ -n "$_psa_ts" ] || _psa_ts="UNDATED"
# REVIEWED_REF, not TARGET_SHA — the pin happens below, and this record must
# survive the case where the ref never resolves. It correlates the line with
# the deploy attempt that wrote it.
_PSA_GATE_LINE="$_psa_ts GATE-RESOLVED ref=$REVIEWED_REF gate=$PSA_GATE sha256=$_psa_gate_hash audit=$_PSA_AUDIT audit_fallback=$_PSA_AUDIT_FB"
# ONE append, ONE record. REVIEWED_REF is already folded where it is read, so
# this is the same fold applied to the other interpolated fields: the gate and
# audit paths come from deploy.env, and a hasher that prints more than one line
# survives `%% *` with the rest intact. Any of them could otherwise append a
# second, perfectly-formed GATE-RESOLVED line describing a deploy that never
# happened. Belt and braces on purpose — this is the only line here whose value
# is that it is true.
_PSA_GATE_LINE="${_PSA_GATE_LINE//[$'\n\r\t']/ }"
echo "$_PSA_GATE_LINE"
if ! echo "$_PSA_GATE_LINE" >> "$_PSA_AUDIT" 2>/dev/null; then
  if echo "$_PSA_GATE_LINE" >> "$_PSA_AUDIT_FB" 2>/dev/null; then
    echo "⚠️  AUDIT LOG UNWRITABLE ($_PSA_AUDIT) — gate identity recorded to fallback: $_PSA_AUDIT_FB" >&2
  else
    echo "⚠️  GATE IDENTITY NOT RECORDED ON DISK (tried $_PSA_AUDIT and $_PSA_AUDIT_FB) — the line above is stdout-only." >&2
  fi
fi

# Resolve the ref to an IMMUTABLE SHA and deploy THAT. The gate has to judge the
# exact commit that ships: if we gated "origin/main" and then let the VPS fetch
# "origin/main" for itself, anything merged in between would ship un-gated
# through a gate that returned PASS. Pinning closes that window.
echo "Refreshing origin refs..."
git -C "$REPO_DIR" fetch --prune --quiet origin
if ! TARGET_SHA="$(git -C "$REPO_DIR" rev-parse --verify "${REVIEWED_REF}^{commit}" 2>/dev/null)"; then
  echo "🔴 DEPLOY REFUSED: cannot resolve '$REVIEWED_REF' to a commit in $REPO_DIR." >&2
  echo "   The target must already be on origin. Nothing was deployed." >&2
  exit 2
fi
echo "Pinned target: $TARGET_SHA"

if [ ! -x "$PSA_GATE" ]; then
  echo "🔴 DEPLOY REFUSED: review gate not found or not executable at:" >&2
  echo "     $PSA_GATE" >&2
  echo "   This is a HARD REFUSAL, not a skip. A missing gate is not a passing gate." >&2
  echo "   Restore it, or if you are certain, set an explicit recorded override:" >&2
  echo "     PSA_DEPLOY_GATE_OVERRIDE=\"<reason>\" $0 $*" >&2
  # An override must still be reachable here or a lost file bricks emergency
  # deploys — but it has to be the SAME explicit, recorded override, never a
  # silent fallthrough.
  if [ -z "${PSA_DEPLOY_GATE_OVERRIDE:-}" ]; then
    exit 2
  fi
  # Fold CR/LF/TAB out of the reason BEFORE either sink sees it, for the same
  # reason the ref is folded at its point of entry. This is the least
  # constrained value in the script — free-form operator text, or a standing
  # assignment in the gitignored deploy.env under `set -a` — and it is
  # interpolated into the same stdout and the same audit log as the
  # GATE-RESOLVED record above. A newline in it would append a second,
  # perfectly-formed GATE-RESOLVED line asserting that the real gate was
  # consulted for this sha, on the one run where the gate was MISSING. Folded
  # once here so both sinks get the same value.
  _PSA_OVERRIDE_REASON="${PSA_DEPLOY_GATE_OVERRIDE//[$'\n\r\t']/ }"
  echo "⚠️  OVERRIDE ACCEPTED (gate missing): ${_PSA_OVERRIDE_REASON}"
  # An override that is not recorded is just an off switch, so a failed append
  # must SCREAM rather than be swallowed. _PSA_AUDIT and _PSA_AUDIT_FB are
  # resolved once above, alongside the GATE-RESOLVED record, with the same
  # defaults and the coupling note that used to sit here.
  _PSA_LINE="$(date -u +%Y-%m-%dT%H:%M:%SZ) OVERRIDE-GATE-MISSING target=$TARGET_SHA reason=${_PSA_OVERRIDE_REASON}"
  # Belt and braces, as on the identity record: TARGET_SHA is a resolved sha and
  # the timestamp is a date(1) format string, but ONE append must stay ONE
  # record even if either of those ever stops being true.
  _PSA_LINE="${_PSA_LINE//[$'\n\r\t']/ }"
  if ! echo "$_PSA_LINE" >> "$_PSA_AUDIT" 2>/dev/null; then
    if echo "$_PSA_LINE" >> "$_PSA_AUDIT_FB" 2>/dev/null; then
      echo "⚠️  AUDIT LOG UNWRITABLE ($_PSA_AUDIT) — recorded to fallback: $_PSA_AUDIT_FB" >&2
    else
      echo "############################################################################" >&2
      echo "## ⚠  GATE-MISSING OVERRIDE **NOT RECORDED ANYWHERE ON DISK**             ##" >&2
      echo "##    LOST LINE: $_PSA_LINE" >&2
      echo "##    COPY THIS INTO THE BEAD BY HAND before you proceed." >&2
      echo "############################################################################" >&2
    fi
  fi
else
  # The gate handles (and records) its own override internally. Exit codes:
  #   0 = clear, or explicitly overridden and logged
  #   2 = BLOCKED
  #   3 = cannot assess — also a refusal: unable-to-assess is not permission.
  if ! "$PSA_GATE" "$TARGET_SHA"; then
    echo "" >&2
    echo "🔴 DEPLOY REFUSED by the review gate (reasons above). Nothing was deployed." >&2
    echo "   Fix it upstream of the deploy — in the merge — not here." >&2
    exit 2
  fi
fi

# Exit 75 means one thing only: the new code IS live, and the queue worker was not
# seen to restart and run. It is not a failed deploy. The remote part below keeps
# 75 for that case, also when a command it runs happens to exit 75 itself.
QUEUE_NOT_RESTARTED_RC=75

# Deploy on VPS (deploy path, PINNED reviewed sha and queue service name passed as
# $1/$2/$3 into the remote shell; the service name goes through %q, because ssh
# hands the whole command to a shell)
echo "Deploying on VPS..."
REMOTE_RC=0
ssh "$DEPLOY_HOST" bash -s "$DEPLOY_PATH" "$TARGET_SHA" "$(printf '%q' "${DEPLOY_QUEUE_SERVICE:-}")" << 'REMOTE' || REMOTE_RC=$?
set -eo pipefail
QUEUE_NOT_RESTARTED=0
trap 'rc=$?; if [ "$rc" -eq 75 ] && [ "$QUEUE_NOT_RESTARTED" != 1 ]; then exit 1; fi' EXIT
cd "$1"
TARGET="$2"
QUEUE_SERVICE="${3:-}"

# ONE deploy at a time into this checkout (card 8qSgt6MA). Two seats each ran this
# script for the same sha 61 s apart on 2026-09-27; both gate passes were
# legitimate, so nothing upstream of here refused the second one. The claim log
# is supposed to stop a second worker on one leg, and it depends on each seat
# remembering to read it before acting — which is exactly what failed. So the
# exclusion is enforced here, where every seat and every caller has to pass
# through it, rather than in a habit.
#
# Taken BEFORE the fetch, not merely before the merge: the ff-only decision and
# the tracked/untracked blocker checks below all read a repo state a concurrent
# run is moving, so a lock held only over the mutating half would still let two
# runs interleave their reads and act on each other's half-applied state.
#
# -n (fail immediately), never -w: a queued second deploy would wake up and redo
# work the first one has already finished, against a checkout that is no longer
# the one its gate measured. Refusing is the honest answer — the operator can
# re-read prod and decide.
#
# The lock file sits in this checkout's own git dir and is created 0600, so
# creating, opening or holding it needs an account that can already write that
# git dir. A fixed name in world-writable /run/lock would let any local account,
# www-data included, hold or pre-create it and refuse every deploy. The file is
# left on disk after a run. That is harmless: the flock lives on the open file
# description, not on the file, and ends when the last descriptor on it closes.
#
# fd 9 is held by THIS shell, and this shell is also the only thing that issues
# the deploy steps. They run in the `{ ... } 9>&-` group below, which is in this
# same process and not a subshell, so no separate process can be killed and
# leave the rest of the deploy running unlocked. For the length of the group,
# bash moves fd 9 onto a saved descriptor that it marks close-on-exec. This
# shell keeps the lock, and no program it runs inherits it: not git (so not
# git's detached auto-gc/maintenance either), not mysqldump, composer or
# artisan. A command substitution or pipeline stage that bash forks without
# exec does carry the saved copy, and it holds the lock only until that step
# ends. Nothing can keep the lock held once the deploy is over. If this shell
# dies mid-run, even by SIGKILL, it issues no further step. The lock is gone by
# the time the step then in flight finishes, and that one step may finish
# unlocked.
DEPLOY_LOCK="$(git rev-parse --absolute-git-dir)/soundit-psa-deploy.lock"
_DEPLOY_UMASK="$(umask)"
umask 077
exec 9>"$DEPLOY_LOCK"
umask "$_DEPLOY_UMASK"
if ! flock -n 9; then
  echo "  ERROR: another deploy of this checkout is already running ($DEPLOY_LOCK is held)." >&2
  echo "  Refusing rather than queueing: by the time a queued run acquired the lock," >&2
  echo "  the checkout would no longer be the one its review gate measured." >&2
  echo "  Wait for the running deploy to finish, then re-read prod HEAD and decide whether" >&2
  echo "  this deploy is still needed. Nothing was fetched, backed up, pruned, or changed." >&2
  exit 3
fi

# Not re-indented, to keep the diff reviewable. Closes at `} 9>&-` just before REMOTE.
# A brace group and not a subshell: every step runs in the shell that holds the
# lock. `exit` and set -e in here end that shell directly, with the same code.
{
echo "  Fetching origin..."
git fetch --prune origin

# Non-mutating ff check BEFORE the dump: a deploy that is going to be refused at
# the ff-only guard below must not write a backup slot or prune an older one, or
# a retry loop on a diverged checkout evicts the very pre-migration snapshots the
# 10-slot retention window exists to keep. This only decides whether to continue;
# the `git merge --ff-only` below is still the thing that moves the checkout.
if ! git merge-base --is-ancestor HEAD "$TARGET"; then
  echo "  ERROR: cannot fast-forward the production checkout to $TARGET." >&2
  echo "  The prod checkout has DIVERGED from origin (local commits, or a non-ancestor ref)." >&2
  echo "  Refusing to merge/rewrite history on production. Inspect 'git status' / 'git log --oneline -5'" >&2
  echo "  and reconcile manually — do NOT --force. (so-e67m cutover-safety guard.)" >&2
  echo "  Nothing was backed up, pruned, or changed." >&2
  exit 1
fi

# ff-only refuses for a second reason ancestry cannot see: a working tree the
# fast-forward would have to overwrite. HEAD is still an ancestor in that state,
# so the check above passes and the dump + prune would run before the refusal —
# same eviction, different input. Both checks are read-only.
# Scoped to the paths the fast-forward actually rewrites — ff-only carries local
# edits to files it does not touch straight across, so an unrelated dirty file
# must not block the deploy. --no-renames so a rename is reported as its D source
# plus its A destination (both of which the checkout really does write) instead of
# a single R pair that the pathspec would then miss.
TRACKED_BLOCKERS="$(git diff -z --name-only --no-renames HEAD "$TARGET" | xargs -0 -r git --literal-pathspecs diff --name-only HEAD --)"
if [ -n "$TRACKED_BLOCKERS" ]; then
  echo "  ERROR: uncommitted changes on prod to tracked files that $TARGET rewrites:" >&2
  echo "$TRACKED_BLOCKERS" | sed 's/^/    /' >&2
  echo "  'git merge --ff-only' would refuse to overwrite them, so the deploy stops here." >&2
  echo "  Inspect 'git status' / 'git diff' and either land those edits upstream or discard" >&2
  echo "  them on prod ('git checkout --') — do NOT --force. (so-e67m cutover-safety guard.)" >&2
  echo "  Nothing was backed up, pruned, or changed." >&2
  exit 1
fi

# Same for untracked files sitting where $TARGET adds a file: scoped to the paths
# the fast-forward would actually create, so unrelated stray files don't block.
# --no-renames because diff.renames defaults on: a rename destination would be
# reported as R and dropped by --diff-filter=A, yet ff-only still refuses to
# overwrite an untracked file sitting at it.
UNTRACKED_BLOCKERS="$(git diff -z --name-only --no-renames --diff-filter=A HEAD "$TARGET" | xargs -0 -r git --literal-pathspecs ls-files --others --exclude-standard --)"
if [ -n "$UNTRACKED_BLOCKERS" ]; then
  echo "  ERROR: untracked files on prod occupy paths that $TARGET adds:" >&2
  echo "$UNTRACKED_BLOCKERS" | sed 's/^/    /' >&2
  echo "  'git merge --ff-only' would refuse to overwrite them, so the deploy stops here." >&2
  echo "  Move or remove them on prod — do NOT --force. (so-e67m cutover-safety guard.)" >&2
  echo "  Nothing was backed up, pruned, or changed." >&2
  exit 1
fi

# The backup runs BEFORE the code swap (issue #733). It reads only .env and the
# live database — nothing from the new tree — so ordering it first costs nothing
# and buys two things: the serve-new-code-before-migrate window shrinks from
# composer + a multi-minute mysqldump down to composer install alone (it does
# NOT close — closing it is #675's app-side durable-ingest half), and a FAILED
# backup now aborts before anything mutates, instead of stranding prod on
# already-swapped code with no migration run. Accepted trade: the dump is taken
# minutes earlier, so a rollback restore is very slightly staler.
echo "  Backing up database (pre-checkout/pre-migration safety net)..."
BACKUP_DIR="storage/app/backups"
mkdir -p "$BACKUP_DIR"
# The name must be unique per run on its own terms, not only because the deploy
# lock serialises this script (#4136): the second-granular stamp alone let two
# runs in one second resolve to one path, and the survivor of the overwrite was a
# complete dump, so the empty-file check below could not see the loss. The shell
# pid separates concurrent runs; the noclobber redirect below refuses, rather
# than replaces, any path that is somehow still occupied.
STAMP="$(date +%Y%m%d-%H%M%S)-$$"
# Read DB settings straight from the app's .env (strip surrounding double quotes).
env_val() { grep -E "^$1=" .env | head -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }
DB_CONNECTION="$(env_val DB_CONNECTION)"
case "$DB_CONNECTION" in
  mysql|mariadb)
    DB_HOST="$(env_val DB_HOST)"; DB_PORT="$(env_val DB_PORT)"
    DB_USERNAME="$(env_val DB_USERNAME)"; DB_DATABASE="$(env_val DB_DATABASE)"
    BACKUP_FILE="$BACKUP_DIR/pre-deploy-$STAMP.sql.gz"
    # --single-transaction: consistent snapshot without locking a live InnoDB DB.
    # --no-tablespaces: avoids needing the PROCESS privilege. Password via MYSQL_PWD
    # so it never appears in the process list. pipefail aborts the deploy if the
    # dump fails (a failed/empty gzip must NOT look like success).
    ( set -C
      MYSQL_PWD="$(env_val DB_PASSWORD)" mysqldump \
        --single-transaction --quick --no-tablespaces \
        -h "${DB_HOST:-127.0.0.1}" -P "${DB_PORT:-3306}" \
        -u "$DB_USERNAME" "$DB_DATABASE" | gzip > "$BACKUP_FILE" )
    ;;
  sqlite)
    DB_FILE="$(env_val DB_DATABASE)"
    BACKUP_FILE="$BACKUP_DIR/pre-deploy-$STAMP.sqlite"
    # cat, not cp: noclobber governs redirects only. A redirect creates the file
    # 0666 & ~umask instead of copying the source's mode, so umask 077 keeps a
    # restricted DB from getting a wider copy. The source is checked to be a
    # regular file and opened (< before >) before the backup path is created, so
    # a missing, unreadable or non-file DB_DATABASE aborts without leaving an
    # empty backup behind to take a retention slot.
    ( set -C; umask 077
      DB_SRC="${DB_FILE:-database/database.sqlite}"
      if [ ! -f "$DB_SRC" ]; then
        echo "  ERROR: sqlite database $DB_SRC is missing or not a regular file — aborting before migrate." >&2
        exit 1
      fi
      cat < "$DB_SRC" > "$BACKUP_FILE" )
    ;;
  *)
    echo "  ERROR: unsupported DB_CONNECTION '$DB_CONNECTION' — refusing to migrate without a backup." >&2
    exit 1
    ;;
esac
if [ ! -s "$BACKUP_FILE" ]; then
  echo "  ERROR: backup $BACKUP_FILE is empty — aborting before migrate." >&2
  exit 1
fi
echo "  Backed up to $BACKUP_FILE ($(du -h "$BACKUP_FILE" | cut -f1))"
# Retain only the 10 most recent pre-deploy backups.
ls -1t "$BACKUP_DIR"/pre-deploy-* 2>/dev/null | tail -n +11 | xargs -r rm -f

echo "  Fast-forwarding to $TARGET (ff-only — a diverged prod checkout FAILS LOUD, no silent merge)..."
if ! git merge --ff-only "$TARGET"; then
  echo "  ERROR: cannot fast-forward the production checkout to $TARGET." >&2
  echo "  The prod checkout has DIVERGED from origin (local commits, or a non-ancestor ref)." >&2
  echo "  Refusing to merge/rewrite history on production. Inspect 'git status' / 'git log --oneline -5'" >&2
  echo "  and reconcile manually — do NOT --force. (so-e67m cutover-safety guard.)" >&2
  exit 1
fi

echo "  Installing dependencies..."
composer install --no-dev --optimize-autoloader --quiet

echo "  Running migrations..."
php artisan migrate --force

echo "  Caching config/routes/views..."
php artisan config:cache
php artisan route:cache
php artisan view:cache

# A queue worker keeps the code it started with. queue:restart asks every worker to
# stop after the job it is on; its service then starts it again on the new code.
# This runs before the ownership fix, because with CACHE_STORE=file the restart
# mark is a file in storage and this shell may be root. From here on the new code is
# live, so nothing about the worker may end the deploy early: the result is kept and
# decided at the very end.
echo "  Asking the queue worker to restart after its current job..."
QUEUE_ASKED_AT="$(date +%s)"
if ! php artisan queue:restart; then
  QUEUE_NOT_RESTARTED=1
  echo "  WARNING: 'php artisan queue:restart' failed." >&2
fi

echo "  Fixing storage permissions..."
chown -R www-data:www-data storage bootstrap/cache

# Only a start in a LATER second than the request counts: a start in the same
# second could be the old worker's own hourly restart from just before it.
if [ "$QUEUE_NOT_RESTARTED" = 1 ]; then
  :
elif [ -z "$QUEUE_SERVICE" ]; then
  echo "  Queue worker restart NOT CHECKED: DEPLOY_QUEUE_SERVICE is not set in scripts/deploy.env."
else
  echo "  Waiting up to 90 seconds for $QUEUE_SERVICE to start again..."
  QUEUE_NOT_RESTARTED=1
  QUEUE_NEW_START=""
  for _try in $(seq 0 45); do
    [ "$_try" = 0 ] || sleep 2
    # The start first, then the state: the state shown with a start is never older than it.
    QUEUE_START="$(TZ=UTC LC_ALL=C systemctl show -p ExecMainStartTimestamp --value -- "$QUEUE_SERVICE" 2>/dev/null)" || QUEUE_START=""
    QUEUE_STATE="$(systemctl show -p ActiveState --value -- "$QUEUE_SERVICE" 2>/dev/null)" || QUEUE_STATE=""
    # An empty text would read as midnight today, so it is refused before date sees it.
    [ -n "$QUEUE_START" ] || continue
    QUEUE_START_S="$(date -d "$QUEUE_START" +%s 2>/dev/null)" || continue
    [ "$QUEUE_START_S" -gt "$QUEUE_ASKED_AT" ] || continue
    QUEUE_NEW_START="$QUEUE_START"
    QUEUE_NEW_STATE="$QUEUE_STATE"
    if [ "$QUEUE_STATE" = active ]; then
      QUEUE_NOT_RESTARTED=0
      echo "  Queue worker started again at $(date -u -d "@$QUEUE_START_S" +%Y-%m-%dT%H:%M:%SZ) (restart asked at $(date -u -d "@$QUEUE_ASKED_AT" +%Y-%m-%dT%H:%M:%SZ))."
      break
    fi
  done
  if [ "$QUEUE_NOT_RESTARTED" = 1 ] && [ -n "$QUEUE_NEW_START" ]; then
    echo "  WARNING: $QUEUE_SERVICE started again ($QUEUE_NEW_START), but the script did not see it active with a new start that it could read. State read with that start: ${QUEUE_NEW_STATE:-unknown}." >&2
  elif [ "$QUEUE_NOT_RESTARTED" = 1 ]; then
    echo "  WARNING: the script saw no new start of $QUEUE_SERVICE that it could read. Last start text: ${QUEUE_START:-none}, state: ${QUEUE_STATE:-unknown}." >&2
  fi
fi

echo "  Done!"
} 9>&-
if [ "$QUEUE_NOT_RESTARTED" = 1 ]; then
  exit 75
fi
REMOTE

if [ "$REMOTE_RC" -ne 0 ] && [ "$REMOTE_RC" -ne "$QUEUE_NOT_RESTARTED_RC" ]; then
  exit "$REMOTE_RC"
fi

echo ""
echo "=== Deploy complete ==="
echo "Live at: https://$DEPLOY_DOMAIN"
if [ "$REMOTE_RC" -eq "$QUEUE_NOT_RESTARTED_RC" ]; then
  echo "The new code IS live and the deploy is finished; do not deploy again or roll back for this. Only the background worker was not seen to restart and run, so background jobs may run the old code or not run at all: check the queue worker (exit $QUEUE_NOT_RESTARTED_RC)." >&2
  exit "$QUEUE_NOT_RESTARTED_RC"
fi
if [ -z "${DEPLOY_QUEUE_SERVICE:-}" ]; then
  echo "Queue worker restart NOT CHECKED: DEPLOY_QUEUE_SERVICE is not set in scripts/deploy.env."
fi
