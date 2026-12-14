#!/bin/sh
# Brings the topic branches of the FPM worker / async work up to date with each
# other and rebuilds the integration branch. See BRANCHES.md (notes branch). Layout of 2026-12-14; not yet run against it.
#
#   branch-sync.sh [-n] [-v] [-a REF] [-i] [-r REMOTE]
#
#   -n         dry run: print what would be merged, test every merge with
#              "git merge-tree" and change nothing
#   -v         list the topic branches in dependency order and exit
#   -a REF     after merging, compare fpm-async with REF (default: nothing)
#   -i         only merge the topic branches into fpm-async (skip the
#              parent -> dependent merges)
#   -r REMOTE  fetch the topic branches from REMOTE first
#
# The topic branches are merged into fpm-async leaves first, so that the merge of
# a branch that contains its parents brings them in with it (see BRANCHES.md,
# "Lessons").
#
# Run it in a clean worktree of this repository (it switches branches). It
# stops at the first conflict and says which merge it was; resolve it there,
# commit, and run the script again. "git config rerere.enabled true" makes the
# resolution stick for the merges that come after.

set -u

INTEGRATION=fpm-async

# branch: parents, in the order they are merged. Dependency order: a branch
# comes after every branch it lists.
TOPICS='
topic/io-hook:
topic/io-additions: topic/io-hook
topic/io-streams: topic/io-hook
topic/io-sockets: topic/io-hook
topic/io-dns: topic/io-hook
topic/io-process: topic/io-hook
topic/io-time-select: topic/io-hook
topic/io-ftp: topic/io-hook
topic/io-curl: topic/io-hook
topic/io-files: topic/io-additions
topic/io-pgsql: topic/io-additions
topic/io-all: topic/io-streams topic/io-sockets topic/io-dns topic/io-process topic/io-time-select topic/io-ftp topic/io-curl topic/io-files topic/io-pgsql
topic/request-state: topic/io-all
topic/worker-scheduler: topic/request-state
topic/fpm-worker: topic/worker-scheduler
topic/fpm-threads: topic/fpm-worker
topic/parallel-compat: topic/fpm-threads
'

dry=0
list=0
only_integration=0
against=
remote=

while getopts nvia:r: opt; do
	case $opt in
	n) dry=1 ;;
	v) list=1 ;;
	i) only_integration=1 ;;
	a) against=$OPTARG ;;
	r) remote=$OPTARG ;;
	*) sed -n '2,20p' "$0"; exit 2 ;;
	esac
done

branches() {
	echo "$TOPICS" | sed -n 's/^\([^:]*\):.*/\1/p'
}

# the same, leaves first: merging a branch covers every branch it contains
rbranches() {
	branches | sed '1!G;h;$!d'
}

parents_of() {
	echo "$TOPICS" | sed -n "s|^$1:[[:space:]]*||p"
}

if [ "$list" = 1 ]; then
	for b in $(branches); do
		printf '%s <-%s\n' "$b" " $(parents_of "$b")"
	done
	exit 0
fi

die() {
	echo "branch-sync: $*" >&2
	exit 1
}

git rev-parse --git-dir >/dev/null 2>&1 || die "not in a git repository"
if [ "$dry" = 0 ]; then
	git diff --quiet && git diff --cached --quiet || die "the worktree is not clean"
	git config rerere.enabled true
	start=$(git symbolic-ref -q --short HEAD || git rev-parse HEAD)
	before=$(git rev-parse "$INTEGRATION^{commit}" 2>/dev/null || true)
fi

if [ -n "$remote" ]; then
	for b in $(branches); do
		if [ "$dry" = 1 ]; then
			echo "would: git fetch $remote $b:$b"
		else
			git fetch "$remote" "$b:$b" || die "could not fetch $b"
		fi
	done
fi

for b in $(branches); do
	git rev-parse --verify -q "$b^{commit}" >/dev/null || die "branch $b does not exist"
done

# merge SRC into the current branch DST ($1 = SRC, $2 = DST); in a dry run test it
merge_into() {
	src=$1
	dst=$2
	if git merge-base --is-ancestor "$src" "$dst"; then
		echo "  $dst already has $src"
		return 0
	fi
	if [ "$dry" = 1 ]; then
		if git merge-tree --write-tree "$dst" "$src" >/dev/null 2>&1; then
			echo "  would merge $src into $dst (clean)"
		else
			echo "  would merge $src into $dst: CONFLICTS, resolve by hand"
		fi
		return 0
	fi
	echo "  merging $src into $dst"
	if ! git merge --no-ff --no-edit -m "Merge branch '$src' into $dst" "$src"; then
		echo "branch-sync: conflict merging $src into $dst." >&2
		echo "Resolve it, commit, and run branch-sync.sh again (rerere remembers the resolution)." >&2
		exit 1
	fi
}

if [ "$only_integration" = 0 ]; then
	echo "== parents into dependents"
	for b in $(branches); do
		ps=$(parents_of "$b")
		[ -n "$ps" ] || continue
		[ "$dry" = 1 ] || git switch -q "$b" || die "cannot switch to $b"
		for p in $ps; do
			merge_into "$p" "$b"
		done
	done
fi

echo "== topic branches into $INTEGRATION"
if [ "$dry" = 1 ]; then
	if git rev-parse --verify -q "$INTEGRATION^{commit}" >/dev/null; then
		for b in $(rbranches); do
			if git merge-base --is-ancestor "$b" "$INTEGRATION"; then
				echo "  $INTEGRATION already has $b"
			elif git merge-tree --write-tree "$INTEGRATION" "$b" >/dev/null 2>&1; then
				echo "  would merge $b into $INTEGRATION (clean)"
			else
				echo "  would merge $b into $INTEGRATION: CONFLICTS, resolve by hand"
			fi
		done
	else
		echo "  $INTEGRATION does not exist yet"
	fi
else
	git switch -q "$INTEGRATION" || die "cannot switch to $INTEGRATION"
	# leaves first (parallel-compat before fpm-worker, and so on): the merge of a
	# branch that already contains the others brings them in with it, so the
	# shared tables in the docs conflict once, not once per topic
	for b in $(rbranches); do
		merge_into "$b" "$INTEGRATION"
	done
fi

if [ "$dry" = 0 ]; then
	echo "== sanity"
	if [ -n "$before" ]; then
		echo "-- what this run changed in $INTEGRATION"
		git diff --stat "$before" "$INTEGRATION"
	fi
	for b in $(branches); do
		git merge-base --is-ancestor "$b" "$INTEGRATION" || echo "NOT merged: $b"
	done
	if [ -n "$against" ]; then
		echo "-- git diff --stat $against $INTEGRATION"
		git diff --stat "$against" "$INTEGRATION"
	fi
	git switch -q "$start" 2>/dev/null || true
else
	if [ -n "$against" ]; then
		echo "-- (dry run) git diff --stat $against $INTEGRATION"
		git diff --stat "$against" "$INTEGRATION"
	fi
fi
