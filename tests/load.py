"""Lock-time rush simulator. Every member logs in, opens the picks page, picks a random winner in
every game and saves, then looks at the leaderboard -- all at once, like 20 minutes before lock.
Usage: python3 tests/load.py --base http://127.0.0.1:8099 --users 100 --concurrency 40
Members must exist first: php tests/seed_loadtest.php 100   (staging/test databases only!)
Reads the pick form from the page itself, so it works with whatever week is open."""
import argparse, http.cookiejar, random, re, statistics, sys, threading, time, urllib.error, urllib.parse, urllib.request
from concurrent.futures import ThreadPoolExecutor

ap = argparse.ArgumentParser(); ap.add_argument("--base", required=True); ap.add_argument("--users", type=int, default=100)
ap.add_argument("--concurrency", type=int, default=40); ap.add_argument("--p95-limit", type=float, default=2.0)
a = ap.parse_args()
if "thehogline.com" in a.base and "staging" not in a.base:
    sys.exit("Refusing to load-test what looks like the live site. Point --base at staging.")

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *x, **k): return None
lock = threading.Lock(); timings = {}; errors = []

def timed(label, fn):
    t = time.perf_counter()
    try: r = fn()
    except Exception as e:
        with lock: errors.append(f"{label}: {e}")
        return None
    with lock: timings.setdefault(label, []).append(time.perf_counter() - t)
    return r

def one_member(i):
    jar = http.cookiejar.CookieJar()
    op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), NoRedirect)
    def go(path, data=None):
        body = urllib.parse.urlencode(data).encode() if data is not None else None
        try: r = op.open(urllib.request.Request(a.base + path, data=body), timeout=30)
        except urllib.error.HTTPError as e: r = e
        html = r.read().decode("utf8", "replace")
        if r.status >= 500: raise RuntimeError(f"HTTP {r.status} on {path}")
        return r.status, html, r.headers
    tok = lambda h: re.search(r'name="_csrf" value="([0-9a-f]+)"', h).group(1)
    _, html, _ = timed("GET login", lambda: go("/login.php")) or (0, "", 0)
    if not html: return
    s, _, h = timed("POST login", lambda: go("/login.php", {"_csrf": tok(html), "email": f"loadtest{i}@example.test", "password": "loadtest-pass"})) or (0, "", {})
    if s != 302 or "index.php" not in h.get("Location", ""):
        with lock: errors.append(f"member {i}: login failed (HTTP {s})")
        return
    _, page, _ = timed("GET picks page", lambda: go("/index.php")) or (0, "", 0)
    wk = re.search(r'name="week_id" value="(\d+)"', page or "")
    games = re.findall(r'name="pick\[(\d+)\]" value="(\d+)"', page or "")
    if wk and games:
        by_game = {}
        for g, t in games: by_game.setdefault(g, []).append(t)
        form = {"_csrf": tok(page), "week_id": wk.group(1)}
        for g, ts in by_game.items(): form[f"pick[{g}]"] = random.choice(ts)
        timed("POST save picks", lambda: go("/index.php", form))
    timed("GET leaderboard", lambda: go("/leaderboard.php"))
    timed("GET results", lambda: go("/results.php"))

t0 = time.perf_counter()
with ThreadPoolExecutor(max_workers=a.concurrency) as ex: list(ex.map(one_member, range(1, a.users + 1)))
wall = time.perf_counter() - t0
print(f"{a.users} members, concurrency {a.concurrency}, wall time {wall:.1f}s")
print(f"{'request':<18}{'n':>5}{'p50':>8}{'p95':>8}{'max':>8}")
worst95 = 0
for k, v in timings.items():
    v.sort(); p95 = v[min(len(v) - 1, int(len(v) * .95))]; worst95 = max(worst95, p95)
    print(f"{k:<18}{len(v):>5}{statistics.median(v):>8.3f}{p95:>8.3f}{v[-1]:>8.3f}")
print(f"errors: {len(errors)}"); [print("  ", e) for e in errors[:10]]
ok = not errors and worst95 <= a.p95_limit
print("LOAD TEST " + ("PASSED" if ok else f"FAILED (errors, or p95 > {a.p95_limit}s)")); sys.exit(0 if ok else 1)
