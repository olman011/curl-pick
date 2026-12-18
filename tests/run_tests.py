"""Smoke + access tests for The Hog Line. Run through tests/run.sh.
Add rows to ACCESS_MATRIX as roles arrive (Phase 3): (who, method, path, expected status).
Phase 2 will add the cross-club isolation cases to ISOLATION below."""
import http.cookiejar, os, re, subprocess, sys, urllib.error, urllib.parse, urllib.request

BASE = os.environ["TEST_BASE"]; MYSQL = os.environ["TEST_MYSQL"]; DB = os.environ["TEST_DB"]
MODE = os.environ.get("TIME_MODE", "utc")   # "legacy" = old local-time storage, "utc" = Phase 1 storage
PASS = FAIL = 0

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None

class Client:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), NoRedirect)
    def req(self, path, data=None):
        body = urllib.parse.urlencode(data, doseq=True).encode() if data is not None else None
        try:
            r = self.op.open(urllib.request.Request(BASE + path, data=body), timeout=20)
        except urllib.error.HTTPError as e:
            r = e
        return r.status if hasattr(r, "status") else r.code, r.read().decode("utf8", "replace"), r.headers
    def csrf(self, path):
        s, html, _ = self.req(path)
        m = re.search(r'name="_csrf" value="([0-9a-f]+)"', html); return m.group(1) if m else ""
    def login(self, email, pw="testpass123"):
        tok = self.csrf("/login.php")
        return self.req("/login.php", {"_csrf": tok, "email": email, "password": pw})

def check(name, ok, detail=""):
    global PASS, FAIL
    if ok: PASS += 1; print(f"  ok    {name}")
    else:  FAIL += 1; print(f"  FAIL  {name} {detail}")

def sql(q):
    # In utc mode the app runs its database session in UTC, so the test's NOW() must too.
    pre = "SET time_zone='+00:00'; " if MODE == "utc" else ""
    return subprocess.run(MYSQL.split() + ["-N", DB, "-e", pre + q], capture_output=True, text=True, check=True).stdout.strip()

BAD = re.compile(r"(Warning|Notice|Fatal error|Deprecated|Parse error)</b>|\b(Warning|Notice|Fatal error): ")
PUBLIC_PAGES = ["/index.php", "/results.php", "/leaderboard.php", "/standings.php", "/profile.php"]
ADMIN_PAGES = ["/admin/index.php", "/admin/seasons.php", "/admin/teams.php", "/admin/schedule.php",
               "/admin/import.php", "/admin/users.php", "/admin/theme.php", "/admin/invites.php", "/admin/settings.php"]

ADMIN_PAGES.append("/admin/week.php?id=1")
# create two ordinary members and make sure the seeded ones can log in
sql("UPDATE users SET is_admin=0 WHERE email<>'admin@example.com'")
sql("UPDATE users SET password_hash=(SELECT p FROM (SELECT password_hash p FROM users WHERE email='admin@example.com') x) WHERE email<>'admin@example.com'")

print("anonymous visitor")
anon = Client()
for p in ["/index.php", "/leaderboard.php"] + ADMIN_PAGES:
    s, _, h = anon.req(p); check(f"{p} redirects to login", s == 302 and "login.php" in h.get("Location", ""), f"(got {s})")
s, html, h = anon.req("/login.php")
check("login page 200", s == 200)
check("login page not cacheable", "no-store" in h.get("Cache-Control", "") or "private" in h.get("Cache-Control", ""), h.get("Cache-Control"))

print("login and CSRF")
c = Client(); s, _, _ = c.req("/login.php", {"email": "admin@example.com", "password": "testpass123"})
check("POST without CSRF token rejected", s == 400, f"(got {s})")
s, _, h = c.login("admin@example.com", "wrong-password"); check("wrong password stays on login", s == 302 and "login.php" in h.get("Location", ""))
s, _, h = c.login("admin@example.com"); check("correct password logs in", s == 302 and "index.php" in h.get("Location", ""), f"(got {s} {h.get('Location')})")

print("admin pages")
for p in PUBLIC_PAGES + ADMIN_PAGES:
    s, html, h = c.req(p)
    check(f"admin {p} 200, no PHP warnings", s == 200 and not BAD.search(html), f"(got {s})")
check("logged-in page not cacheable", "no-store" in c.req("/index.php")[2].get("Cache-Control", ""))

print("ordinary member")
m = Client(); s, _, h = m.login("dana@example.com"); check("member logs in", s == 302 and "index.php" in h.get("Location", ""), f"(got {s})")
for p in PUBLIC_PAGES:
    s, html, _ = m.req(p); check(f"member {p} 200, no warnings", s == 200 and not BAD.search(html), f"(got {s})")
for p in ADMIN_PAGES:
    s, _, _ = m.req(p); check(f"member blocked from {p}", s == 403, f"(got {s})")
s, html, _ = m.req("/index.php"); check("member sees no emails of others", "sam@example.com" not in html)

print("picks")
wk = {r.split("\t")[0]: r.split("\t")[1] for r in sql("SELECT week_number,id FROM weeks").splitlines()}
uid = sql("SELECT id FROM users WHERE email='dana@example.com'")
def games(week): return sql(f"SELECT id,home_team_id FROM games WHERE week_id={wk[week]} ORDER BY id").splitlines()
open_games = games("2"); g_id, home = open_games[0].split("\t")
tok = m.csrf(f"/index.php?week={wk['2']}")
m.req("/index.php", {"_csrf": tok, "week_id": wk["2"], f"pick[{g_id}]": home})
check("pick saved on open week", sql(f"SELECT COUNT(*) FROM picks WHERE user_id={uid} AND game_id={g_id}") == "1")
lg_id, lhome = games("1")[0].split("\t")
before = sql(f"SELECT COUNT(*) FROM picks WHERE user_id={uid} AND game_id={lg_id}")
tok = m.csrf(f"/index.php?week={wk['1']}")
m.req("/index.php", {"_csrf": tok, "week_id": wk["1"], f"pick[{lg_id}]": lhome})
check("pick on locked week ignored", sql(f"SELECT COUNT(*) FROM picks WHERE user_id={uid} AND game_id={lg_id}") == before)
# trying to sneak a locked-week game through an open-week form
tok = m.csrf(f"/index.php?week={wk['2']}")
m.req("/index.php", {"_csrf": tok, "week_id": wk["2"], f"pick[{lg_id}]": lhome})
check("locked game can't be smuggled via open week", sql(f"SELECT COUNT(*) FROM picks WHERE user_id={uid} AND game_id={lg_id}") == before)
sql(f"DELETE FROM picks WHERE user_id={uid} AND game_id={g_id}")

print(f"time handling ({MODE} mode)")
s, html, _ = c.req("/index.php?week=" + wk["2"])
check("picks banner names the zone (CT)", re.search(r"Open until [A-Za-z]{3} [A-Za-z]{3} \d+, \d+:\d\d [AP]M CT", html) is not None)
s, html, _ = c.req("/")
check("footer names the league zone", "America/Chicago (CT)" in c.req("/index.php")[1])
tok = c.csrf("/admin/schedule.php")
c.req("/admin/schedule.php", {"_csrf": tok, "action": "add", "week_number": "88", "game_date": "2027-01-17", "lock_time": "20:45"})
want = "2027-01-18 02:45:00" if MODE == "utc" else "2027-01-17 20:45:00"
check("new week stores the lock time in the " + MODE + " format", sql("SELECT lock_at FROM weeks WHERE week_number=88") == want, sql("SELECT lock_at FROM weeks WHERE week_number=88"))
w88 = sql("SELECT id FROM weeks WHERE week_number=88")
s, html, _ = c.req(f"/admin/week.php?id={w88}")
check("week form shows the lock time as typed (20:45)", 'name="lock_time" value="20:45"' in html)
check("week page shows the zone beside it", "Sun Jan 17, 8:45 PM CT" in html)
tok = c.csrf(f"/admin/week.php?id={w88}")
s, _, _ = c.req("/admin/week.php", {"_csrf": tok, "week_id": w88, "action": "week", "game_date": "2026-03-08", "lock_time": "02:30", "is_published": "1", "notes": ""})
s, html, _ = c.req(f"/admin/week.php?id={w88}")
check("a time inside the spring-forward gap is moved and the admin is told", "does not exist" in html)
want = "2026-03-08 08:30:00" if MODE == "utc" else "2026-03-08 03:30:00"
check("  gap time stored as the same wall time after the jump", sql("SELECT lock_at FROM weeks WHERE week_number=88") == want, sql("SELECT lock_at FROM weeks WHERE week_number=88"))
tok = c.csrf(f"/admin/week.php?id={w88}")
c.req("/admin/week.php", {"_csrf": tok, "week_id": w88, "action": "week", "game_date": "2026-11-01", "lock_time": "01:30", "is_published": "1", "notes": ""})
s, html, _ = c.req(f"/admin/week.php?id={w88}")
check("a repeated fall-back time is flagged", "happens twice" in html)
sql("DELETE FROM weeks WHERE week_number=88")
tok = c.csrf("/admin/schedule.php")
s, _, h = c.req("/admin/schedule.php", {"_csrf": tok, "action": "add", "week_number": "89", "game_date": "not-a-date", "lock_time": "8pm"})
check("bad date/time is rejected with a message, no crash", s == 302 and sql("SELECT COUNT(*) FROM weeks WHERE week_number=89") == "0")
if MODE == "utc":
    tok = c.csrf("/admin/settings.php")
    c.req("/admin/settings.php", {"_csrf": tok, "timezone": "America/Toronto", "time_format": "24", "default_lock_time": "20:45", "games_per_week": "8"})
    s, html, _ = c.req("/index.php?week=" + wk["2"])
    check("changing the league zone changes the display (ET, 24-hour)", re.search(r"Open until [A-Za-z]{3} [A-Za-z]{3} \d+, \d\d:\d\d ET", html) is not None)
    tok = c.csrf("/admin/settings.php")
    c.req("/admin/settings.php", {"_csrf": tok, "timezone": "Mars/Base", "time_format": "12", "default_lock_time": "20:45", "games_per_week": "8"})
    check("an invalid zone is refused", "America/Toronto" in c.req("/admin/settings.php")[1])
    tok = c.csrf("/admin/settings.php")
    c.req("/admin/settings.php", {"_csrf": tok, "timezone": "America/Chicago", "time_format": "12", "default_lock_time": "20:45", "games_per_week": "8"})
    check("zone restored to Central", "CT" in c.req("/index.php?week=" + wk["2"])[1])
else:
    s, html, _ = c.req("/admin/settings.php")
    check("settings page explains zone changes wait for the migration", "migration hasn't been run" in html)

print("deactivated account")
sql("UPDATE users SET is_active=0 WHERE email='sam@example.com'")
s, _, h = Client().login("sam@example.com"); check("deactivated user cannot log in", s == 302 and "login.php" in h.get("Location", ""))

print(f"\n{PASS} passed, {FAIL} failed")
sys.exit(1 if FAIL else 0)
