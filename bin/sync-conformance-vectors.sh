#!/usr/bin/env bash
#
# Re-vendor the backend's apex conformance vectors from a local gt-backend
# checkout, byte for byte:
#   <backend>/docs/contracts/apex-conformance-vectors.json
#     -> tests/fixtures/apex-conformance-vectors.json
# then run `make test`. ConformanceVectorsSyncTest fails while the two differ.
#
# Usage: make sync-vectors [ARGS="--backend <path> --allow-stale"]
#    or: bash bin/sync-conformance-vectors.sh [--backend <path>] [--allow-stale]
#
# The backend is --backend, else $GT_BACKEND_DIR, else the nearest sibling
# `gt-backend` directory walking up from this repo (works from a worktree under
# .claude/worktrees/). A checkout whose HEAD lacks origin/main is refused unless
# --allow-stale: copying from it would roll the vendored file back.
set -euo pipefail

VECTORS="docs/contracts/apex-conformance-vectors.json"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TARGET="$ROOT/tests/fixtures/apex-conformance-vectors.json"

backend=""
allow_stale=0
while [ $# -gt 0 ]; do
	case "$1" in
		--backend)
			[ $# -ge 2 ] || { echo "❌ --backend needs a path" >&2; exit 2; }
			backend="$2"
			shift 2
			;;
		--allow-stale)
			allow_stale=1
			shift
			;;
		*)
			echo "❌ Unknown argument: $1" >&2
			exit 2
			;;
	esac
done

if [ -z "$backend" ] && [ -n "${GT_BACKEND_DIR:-}" ]; then
	backend="$GT_BACKEND_DIR"
fi
if [ -z "$backend" ]; then
	dir="$ROOT"
	while [ "$dir" != "/" ]; do
		if [ -f "$(dirname "$dir")/gt-backend/$VECTORS" ]; then
			backend="$(dirname "$dir")/gt-backend"
			break
		fi
		dir="$(dirname "$dir")"
	done
fi
if [ -z "$backend" ]; then
	echo "❌ gt-backend not found: pass --backend <path> or set GT_BACKEND_DIR" >&2
	exit 1
fi
if [ ! -f "$backend/$VECTORS" ]; then
	echo "❌ $backend has no $VECTORS" >&2
	exit 1
fi
backend="$(cd "$backend" && pwd)"

echo "backend: $backend @ $(git -C "$backend" rev-parse --short HEAD 2>/dev/null || echo "no HEAD")"
if ! git -C "$backend" merge-base --is-ancestor origin/main HEAD 2>/dev/null; then
	if [ "$allow_stale" -ne 1 ]; then
		echo "❌ gt-backend HEAD does not contain origin/main: pull it, pass --backend <an up-to-date checkout>, or --allow-stale" >&2
		exit 1
	fi
	echo "⚠️  gt-backend HEAD does not contain origin/main (--allow-stale)"
fi

if cmp -s "$backend/$VECTORS" "$TARGET"; then
	echo "✅ tests/fixtures/apex-conformance-vectors.json is already the backend's file"
else
	cp "$backend/$VECTORS" "$TARGET"
	echo "✅ Copied $VECTORS -> tests/fixtures/apex-conformance-vectors.json; run make test"
fi
