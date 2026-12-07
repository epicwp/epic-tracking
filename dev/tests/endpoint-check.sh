#!/usr/bin/env bash
# Endpoint check: tracking endpoints accept session data.
# Run: bash dev/tests/endpoint-check.sh   (requires ddev site running)
set -euo pipefail

SITE_DIR="${HOME}/dev/epicwpsolutions"
URL="https://epicwpsolutions.ddev.site/wp-admin/admin-ajax.php"
BROWSER_UA='Mozilla/5.0 (Macintosh) Chrome/120'
BOT_UA='Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'
S1='22222222-2222-4222-8222-222222222222'
S4='44444444-4444-4444-8444-444444444444'
S3='33333333-3333-4333-8333-333333333333'

q() {
	(cd "$SITE_DIR" && ddev wp db query --skip-column-names "$1") | tr -d '\r'
}

cleanup() {
	q "DELETE FROM wp_epictr_visits WHERE visitor_id LIKE 'epictr-test-ep%'" >/dev/null || true
	q "DELETE FROM wp_epictr_event_log WHERE visitor_id LIKE 'epictr-test-ep%'" >/dev/null || true
	q "DELETE FROM wp_epictr_sessions WHERE visitor_id LIKE 'epictr-test-ep%'" >/dev/null || true
}
trap cleanup EXIT
cleanup

post() {
	local ua="$1"; shift
	local args=()
	for kv in "$@"; do args+=(--data-urlencode "$kv"); done
	curl -sk -A "$ua" -X POST "$URL" "${args[@]}" >/dev/null
}

post_code() {
	local ua="$1"; shift
	local args=()
	for kv in "$@"; do args+=(--data-urlencode "$kv"); done
	curl -sk -o /dev/null -w '%{http_code}' -A "$ua" -X POST "$URL" "${args[@]}"
}

FAILS=0
assert_eq() {
	if [ "$2" = "$3" ]; then echo "PASS: $1"; else echo "FAIL: $1 (expected '$3', got '$2')"; FAILS=$((FAILS+1)); fi
}

post "$BROWSER_UA" action=epictr_track_visit visitor_id=epictr-test-ep1 page_url=/ep-landing/ referrer=https://youtube.com/ session_id=$S1 utm_source=youtube 'utm_content=Video X'
post "$BROWSER_UA" action=epictr_track_visit visitor_id=epictr-test-ep1 page_url=/ep-second/ session_id=$S1
post "$BROWSER_UA" action=epictr_track_visit visitor_id=epictr-test-ep2 page_url=/ep-old/
post "$BOT_UA" action=epictr_track_visit visitor_id=epictr-test-ep3 page_url=/ep-bot/ session_id=$S3

CODE4="$(post_code "$BROWSER_UA" action=epictr_track_visit visitor_id=epictr-test-ep4 page_url=/ep-array/ session_id=$S4 'utm_source[]=x')"
post "$BROWSER_UA" action=epictr_track_event event_id=999999 visitor_id=epictr-test-ep1 page_url=/ep-second/ session_id=$S1

assert_eq "array utm_source returns 200" "$CODE4" "200"
assert_eq "array utm visit row exists" "$(q "SELECT COUNT(*) FROM wp_epictr_visits WHERE visitor_id='epictr-test-ep4' AND session_id='$S4'")" "1"
assert_eq "array utm session has empty utm_source" "$(q "SELECT CONCAT('n=',COUNT(*),',utm=',IFNULL(MAX(utm_source),'')) FROM wp_epictr_sessions WHERE session_id='$S4'")" "n=1,utm="
assert_eq "event row carries session_id" "$(q "SELECT COUNT(*) FROM wp_epictr_event_log WHERE visitor_id='epictr-test-ep1' AND session_id='$S1'")" "1"
assert_eq "session exists, pageviews=2" "$(q "SELECT pageviews FROM wp_epictr_sessions WHERE session_id='$S1'")" "2"
assert_eq "landing_page" "$(q "SELECT landing_page FROM wp_epictr_sessions WHERE session_id='$S1'")" "/ep-landing/"
assert_eq "utm_content" "$(q "SELECT utm_content FROM wp_epictr_sessions WHERE session_id='$S1'")" "Video X"
assert_eq "ep1 visits linked" "$(q "SELECT COUNT(*) FROM wp_epictr_visits WHERE visitor_id='epictr-test-ep1' AND session_id='$S1'")" "2"
assert_eq "ep2 visit without session" "$(q "SELECT COUNT(*) FROM wp_epictr_visits WHERE visitor_id='epictr-test-ep2' AND session_id=''")" "1"
assert_eq "ep2 no session row" "$(q "SELECT COUNT(*) FROM wp_epictr_sessions WHERE visitor_id='epictr-test-ep2'")" "0"
assert_eq "ep3 bot no session" "$(q "SELECT COUNT(*) FROM wp_epictr_sessions WHERE session_id='$S3'")" "0"
assert_eq "ep3 bot no visit" "$(q "SELECT COUNT(*) FROM wp_epictr_visits WHERE visitor_id='epictr-test-ep3'")" "0"

cleanup
trap - EXIT
if [ "$FAILS" -eq 0 ]; then echo "ALL PASS"; else echo "$FAILS FAILED"; exit 1; fi
