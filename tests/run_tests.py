"""Smoke + access tests for The Hog Line. Run through tests/run.sh.
Add rows to ACCESS_MATRIX as roles arrive (Phase 3): (who, method, path, expected status).
Phase 2 will add the cross-club isolation cases to ISOLATION below."""
import http.cookiejar, os, re, subprocess, sys, urllib.error, urllib.parse, urllib.request

BASE = os.environ["TEST_BASE"]; MYSQL = os.environ["TEST_MYSQL"]; DB = os.environ["TEST_DB"]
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
    return subprocess.run(MYSQL.split() + ["-N", DB, "-e", q], capture_output=True, text=True, check=True).stdout.strip()

BAD = re.compile(r"(Warning|Notice|Fatal error|Deprecated|Parse error)</b>|\b(Warning|Notice|Fatal error): ")
PUBLIC_PAGES = ["/index.php", "/results.php", "/leaderboard.php", "/standings.php", "/profile.php"]
ADMIN_PAGES = ["/admin/index.php", "/admin/seasons.php", "/admin/teams.php", "/admin/schedule.php",
               "/admin/import.php", "/admin/users.php", "/admin/theme.php", "/admin/invites.php"]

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

print("deactivated account")
sql("UPDATE users SET is_active=0 WHERE email='sam@example.com'")
s, _, h = Client().login("sam@example.com"); check("deactivated user cannot log in", s == 302 and "login.php" in h.get("Location", ""))

print(f"\n{PASS} passed, {FAIL} failed")
sys.exit(1 if FAIL else 0)
