(
set -euo pipefail
umask 077
orchestrator_script=$(mktemp /tmp/orchestrator-inspection.XXXXXXXX.php)
trap 'rm -f -- "$orchestrator_script"' EXIT
trap 'exit 130' HUP INT TERM
cat > "$orchestrator_script" <<'ORCHESTRATOR_PAYLOAD_V2'
@@ORCHESTRATOR_SOURCE@@
ORCHESTRATOR_PAYLOAD_V2
printf '%s  %s\n' '@@ORCHESTRATOR_SHA256@@' "$orchestrator_script" | sha256sum -c - >&2
php -l "$orchestrator_script" >&2
timeout --signal=TERM --kill-after=5s 60s php "$orchestrator_script"
)
