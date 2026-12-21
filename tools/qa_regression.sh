#!/bin/sh
# Usage: qa_regression.sh BUILD REPORT COMMAND [ARG...]
# Poll once. Only the local CI configuration supplies the command and file path.
set -eu
if [ "$#" -lt 3 ]; then
    echo "Usage: $0 BUILD REPORT COMMAND [ARG...]" >&2
    exit 2
fi
build=$1
report=$2
shift 2
client=$(dirname "$0")/qa_ci.py
job=$(python3 "$client" --poll)
if [ -z "$job" ]; then
    echo "No regression job due."
    exit 0
fi
if [ -e "$report" ]; then
    echo "Use a fresh report path so an old result cannot be submitted." >&2
    exit 2
fi
status=0
(unset QA_CI_TOKEN; "$@") || status=$?
if [ ! -s "$report" ]; then
    echo "No report produced. Job remains pending." >&2
    exit 1
fi
python3 "$client" "$report" --build "$build" --job "$job"
exit "$status"
