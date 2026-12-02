#!/usr/bin/env bash
# Verifies Cloudflare/Apache are not caching pages that differ per member.
# Usage: ops/check-cache.sh https://pick.thehogline.com
# Pages must say no-store/private and must NOT report cf-cache-status HIT. Static assets may be cached.
BASE="${1:?base url, e.g. https://pick.thehogline.com}"; fail=0
hdr(){ curl -sS -o /dev/null -D - -A 'hogline-cache-check' "$BASE$1" | tr -d '\r'; }
for p in /login.php /forgot.php /; do
  for i in 1 2; do H="$(hdr "$p")"; done        # twice: a HIT would show on the second request
  cc="$(echo "$H" | grep -i '^cache-control:' | head -1)"; cf="$(echo "$H" | grep -i '^cf-cache-status:' | head -1)"
  printf '%-14s %s | %s\n' "$p" "${cc:-no cache-control header}" "${cf:-no cf-cache-status}"
  echo "$cc" | grep -qiE 'no-store|private' || { echo "   FAIL: $p is not marked no-store/private"; fail=1; }
  echo "$cf" | grep -qi 'HIT' && { echo "   FAIL: Cloudflare is serving $p from cache"; fail=1; }
done
H="$(hdr /assets/app.css)"; echo "/assets/app.css $(echo "$H" | grep -iE '^(cache-control|cf-cache-status):' | tr '\n' ' ')"
[ $fail = 0 ] && echo "CACHE CHECK PASSED" || { echo "CACHE CHECK FAILED"; exit 1; }
