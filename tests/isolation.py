"""Phase 2 isolation + league tests. Run through tests/run.sh (needs the demo season as league 1).
The point: nothing from one league is readable or writable from another, by any route."""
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
    def csrf(self, path="/profile.php"):
        s, html, _ = self.req(path)
        m = re.search(r'name="_csrf" value="([0-9a-f]+)"', html); return m.group(1) if m else ""
    def post(self, path, data, token_page="/profile.php"):
        return self.req(path, {"_csrf": self.csrf(token_page), **data})
    def login(self, email, pw="testpass123"):
        tok = self.csrf("/login.php")
        return self.req("/login.php", {"_csrf": tok, "email": email, "password": pw})

def check(name, ok, detail=""):
    global PASS, FAIL
    if ok: PASS += 1; print(f"  ok    {name}")
    else:  FAIL += 1; print(f"  FAIL  {name} {detail}")

def sql(q):
    return subprocess.run(MYSQL.split() + ["-N", DB, "-e", "SET time_zone='+00:00'; " + q], capture_output=True, text=True, check=True).stdout.strip()

BAD = re.compile(r"(Warning|Notice|Fatal error|Deprecated|Parse error)</b>|\b(Warning|Notice|Fatal error): ")

# ---------------------------------------------------------------- fixture
L1 = int(sql("SELECT MIN(id) FROM leagues"))
sql("UPDATE users SET is_active=1")
pw = sql("SELECT password_hash FROM users WHERE email='admin@example.com'")
sql("INSERT INTO clubs (name, slug, league_cap) VALUES ('North Club','north',2)")
CB = int(sql("SELECT id FROM clubs WHERE slug='north'"))
sql(f"INSERT INTO leagues (club_id, name, slug, timezone) VALUES ({CB},'Northern League','northern','America/Chicago')")
L2 = int(sql(f"SELECT id FROM leagues WHERE slug='northern'"))
sql(f"INSERT INTO seasons (league_id, name, is_active) VALUES ({L2}, 'North Season', 1)")
S2 = int(sql(f"SELECT id FROM seasons WHERE league_id={L2}"))
S1 = int(sql(f"SELECT id FROM seasons WHERE league_id={L1} AND is_active=1"))
for t in ["Zebra Rink", "Yak Rink", "Walrus Rink", "Vole Rink"]:
    sql(f"INSERT INTO teams (season_id, name) VALUES ({S2}, '{t}')")
T2 = [int(x) for x in sql(f"SELECT id FROM teams WHERE season_id={S2} ORDER BY id").split()]
sql(f"INSERT INTO weeks (season_id, week_number, game_date, lock_at, is_published) VALUES ({S2},1,CURDATE(),DATE_SUB(NOW(), INTERVAL 3 DAY),1),({S2},2,CURDATE(),DATE_ADD(NOW(), INTERVAL 3 DAY),1)")
W2A, W2B = [int(x) for x in sql(f"SELECT id FROM weeks WHERE season_id={S2} ORDER BY week_number").split()]
sql(f"INSERT INTO games (week_id, slot, home_team_id, away_team_id, home_score, away_score, status) VALUES ({W2A},1,{T2[0]},{T2[1]},8,4,'final'),({W2B},1,{T2[0]},{T2[1]},NULL,NULL,'scheduled')")
G2A, G2B = [int(x) for x in sql(f"SELECT id FROM games WHERE week_id IN ({W2A},{W2B}) ORDER BY id").split()]
W1 = {int(r.split('\t')[0]): int(r.split('\t')[1]) for r in sql(f"SELECT week_number,id FROM weeks WHERE season_id={S1}").splitlines()}
G1B = int(sql(f"SELECT id FROM games WHERE week_id={W1[2]} ORDER BY id LIMIT 1"))
def mk(email, name, admin=0):
    sql(f"INSERT INTO users (email,name,password_hash,is_admin) VALUES ('{email}','{name}','{pw}',{admin})")
    return int(sql(f"SELECT id FROM users WHERE email='{email}'"))
BEA = mk("bea@example.com", "Bea Northern"); CARL = mk("carl@example.com", "Carl Both"); OUT = mk("out@example.com", "Olive Outsider")
ADM2 = mk("admin2@example.com", "North Admin", 1)
LADM1 = mk("ladmin@example.com", "League One Admin", 1)
sql(f"INSERT INTO league_members (user_id, league_id) VALUES ({BEA},{L2}),({CARL},{L1}),({CARL},{L2}),({ADM2},{L2}),({LADM1},{L1})")
# Admin rights now come from roles: a league admin in each league. (admin@example.com is the platform admin.)
sql(f"INSERT INTO admin_roles (user_id, role, scope_id) VALUES ({ADM2},'league',{L2}),({LADM1},'league',{L1})")
DANA = int(sql("SELECT id FROM users WHERE email='dana@example.com'")); SAM = int(sql("SELECT id FROM users WHERE email='sam@example.com'"))
ADM1 = int(sql("SELECT id FROM users WHERE email='admin@example.com'"))
sql(f"INSERT INTO picks (user_id, game_id, picked_team_id) VALUES ({BEA},{G2A},{T2[0]}),({CARL},{G2A},{T2[1]})")
sql(f"INSERT INTO invites (league_id, code, max_uses, expires_at) VALUES ({L2}, 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2', 2, DATE_ADD(NOW(), INTERVAL 5 DAY))")
sql(f"INSERT INTO invites (league_id, code, max_uses, expires_at) VALUES ({L1}, 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1', 1, DATE_ADD(NOW(), INTERVAL 5 DAY))")
INV2 = int(sql("SELECT id FROM invites WHERE code LIKE 'b2b2%'")); INV1 = int(sql("SELECT id FROM invites WHERE code LIKE 'a1a1%'"))
L2NAMES = ["Zebra Rink", "Yak Rink", "Walrus Rink", "Vole Rink", "North Season", "Northern League", "North Club"]
def leaks(html): return [n for n in L2NAMES if n in html]
def count(q): return int(sql(q))

# ---------------------------------------------------------------- a member of league 1 sees only league 1
print("member of league 1 cannot reach league 2")
d = Client(); d.login("dana@example.com")
for p in ["/index.php", f"/index.php?week={W2B}", f"/index.php?week={W2A}", "/results.php", f"/results.php?season={S2}", f"/results.php?week={W2A}",
          "/leaderboard.php", f"/leaderboard.php?season={S2}", f"/leaderboard.php?week={W2A}", "/standings.php", f"/standings.php?season={S2}"]:
    s, html, _ = d.req(p); check(f"dana {p}: no league 2 data", s == 200 and not leaks(html) and not BAD.search(html), f"(status {s}, leaks {leaks(html)})")
s, html, _ = d.req("/leaderboard.php"); check("league 1 leaderboard does not list a league-2-only member", "Bea Northern" not in html and "Dana Curler" in html)
check("a single-league member sees no switcher", "league-switch" not in d.req("/index.php")[1])
before = count(f"SELECT COUNT(*) FROM picks WHERE game_id={G2B}")
d.post("/index.php", {"week_id": W2B, f"pick[{G2B}]": T2[0]})
check("cannot save a pick on a league 2 game (its week id)", count(f"SELECT COUNT(*) FROM picks WHERE game_id={G2B}") == before)
d.post("/index.php", {"week_id": W1[2], f"pick[{G2B}]": T2[0]})
check("cannot smuggle a league 2 game through a league 1 week", count(f"SELECT COUNT(*) FROM picks WHERE game_id={G2B}") == before)
s, _, h = d.post("/switch.php", {"league_id": L2, "back": "/index.php"})
check("switching to a league you are not in is refused", s == 302)
check("  and nothing changed", not leaks(d.req("/index.php")[1]))
s, html, _ = d.req("/admin/index.php"); check("a plain member has no admin access", s == 403)

# ---------------------------------------------------------------- the other direction
print("member of league 2 cannot reach league 1")
b = Client(); b.login("bea@example.com")
s, html, _ = b.req("/index.php"); check("bea sees league 2 (Zebra Rink)", s == 200 and "Zebra Rink" in html and "Northern League" in html and "North Club" in html, f"(status {s})")
for p in [f"/index.php?week={W1[2]}", f"/results.php?season={S1}", f"/leaderboard.php?season={S1}", f"/standings.php?season={S1}", f"/results.php?week={W1[1]}"]:
    s, html, _ = b.req(p); check(f"bea {p}: no league 1 data", s == 200 and "Anderson" not in html and "Demo Season" not in html and "Dana Curler" not in html, f"(status {s})")
s, html, _ = b.req("/leaderboard.php"); check("league 2 leaderboard excludes league 1 members", "Dana Curler" not in html and "Bea Northern" in html)

# ---------------------------------------------------------------- someone in no league
print("account in no league")
o = Client(); o.login("out@example.com")
for p in ["/index.php", "/results.php", "/leaderboard.php", "/standings.php", f"/index.php?week={W1[2]}", f"/results.php?season={S2}"]:
    s, html, _ = o.req(p); check(f"outsider {p}: told they have no league, sees no data", s == 200 and "not in a league" in html and "Anderson" not in html and not leaks(html), f"(status {s})")
check("outsider admin pages blocked", o.req("/admin/index.php")[0] == 403)

# ---------------------------------------------------------------- two leagues, one account
print("one account in two leagues")
c = Client(); c.login("carl@example.com")
s, html, _ = c.req("/index.php"); check("carl lands in a league and sees the switcher", s == 200 and "league-switch" in html and "My Curling Club" in html and "Northern League" in html)
mine_first = "Anderson" in html
c.post("/switch.php", {"league_id": L2, "back": "/results.php"}, "/index.php")
s, html, _ = c.req("/index.php"); check("after switching, carl sees league 2 only", "Zebra Rink" in html and "Anderson" not in html)
s, html, _ = c.req("/leaderboard.php"); check("league 2 leaderboard has carl, not league 1 members", "Carl Both" in html and "Dana Curler" not in html)
c.post("/switch.php", {"league_id": L1, "back": "/index.php?week=" + str(W2B)}, "/index.php")
s, html, _ = c.req("/index.php"); check("switching back shows league 1 again", "Anderson" in html and "Zebra Rink" not in html)
s, _, h = c.post("/switch.php", {"league_id": L2, "back": "//evil.example.com/x"}, "/index.php")
check("switch never redirects off-site", h.get("Location", "") == "/index.php", h.get("Location"))
s, _, h = c.post("/switch.php", {"league_id": L2, "back": "/admin/users.php"}, "/index.php")
check("switch never lands on an admin page", h.get("Location", "") == "/index.php", h.get("Location"))
sql(f"UPDATE league_members SET status='removed' WHERE user_id={CARL} AND league_id={L2}")
s, html, _ = c.req("/index.php"); check("removed from league 2 while viewing it: falls back to league 1, no league 2 data", s == 200 and not leaks(html.replace("North Club", "")) and "league-switch" not in html)
check("  and its ids no longer work", not leaks(c.req(f"/results.php?season={S2}")[1]))
sql(f"UPDATE league_members SET status='active' WHERE user_id={CARL} AND league_id={L2}")
sql(f"UPDATE leagues SET status='archived' WHERE id={L2}")
b2 = Client(); b2.login("bea@example.com")
check("members of an archived league are shut out", "not in a league" in b2.req("/index.php")[1])
sql(f"UPDATE leagues SET status='active' WHERE id={L2}")

# ---------------------------------------------------------------- admins
print("league 1 admin cannot touch league 2")
a = Client(); a.login("ladmin@example.com")
check("admin pages work for the league's own admin", all(a.req(p)[0] == 200 for p in ["/admin/index.php", "/admin/seasons.php", "/admin/teams.php", "/admin/schedule.php", "/admin/users.php", "/admin/invites.php", "/admin/settings.php", "/admin/admins.php", "/admin/audit.php"]))
check("admin sees no league 2 data on admin pages", not any(leaks(a.req(p)[1]) for p in ["/admin/index.php", "/admin/seasons.php", "/admin/teams.php", "/admin/schedule.php", "/admin/users.php", "/admin/invites.php"]))
check("admin cannot open a league 2 week", a.req(f"/admin/week.php?id={W2B}")[0] == 404)
n_games = count(f"SELECT COUNT(*) FROM games WHERE week_id={W2B}")
a.post("/admin/week.php", {"week_id": W2B, "action": "games", "home_1": T2[2], "away_1": T2[3]}, "/admin/invites.php")
check("admin cannot rewrite a league 2 week's games", sql(f"SELECT home_team_id FROM games WHERE id={G2B}") == str(T2[0]))
a.post("/admin/week.php", {"week_id": W1[2], "action": "games", "home_1": T2[2], "away_1": T2[3]}, "/admin/invites.php")
check("admin cannot put a league 2 team into a league 1 game", count(f"SELECT COUNT(*) FROM games WHERE home_team_id IN ({T2[2]},{T2[3]}) OR away_team_id IN ({T2[2]},{T2[3]})") == 0)
a.post("/admin/teams.php", {"action": "rename", "team_id": T2[0], "name": "HACKED"}, "/admin/invites.php")
check("admin cannot rename a league 2 team", sql(f"SELECT name FROM teams WHERE id={T2[0]}") == "Zebra Rink")
a.post("/admin/teams.php", {"action": "toggle", "team_id": T2[0]}, "/admin/invites.php")
check("admin cannot deactivate a league 2 team", sql(f"SELECT is_active FROM teams WHERE id={T2[0]}") == "1")
a.post("/admin/schedule.php", {"action": "delete", "week_id": W2B}, "/admin/invites.php")
check("admin cannot delete a league 2 week", count(f"SELECT COUNT(*) FROM weeks WHERE id={W2B}") == 1)
a.post("/admin/invites.php", {"action": "revoke", "invite_id": INV2}, "/admin/invites.php")
check("admin cannot revoke a league 2 invite", sql(f"SELECT expires_at > NOW() FROM invites WHERE id={INV2}") == "1")
snap = sql(f"SELECT CONCAT(name,'|',is_active,'|',is_hidden,'|',drop_weeks) FROM seasons WHERE id={S2}")
for act in ["activate", "rename", "hide", "delete", "set_drop_weeks"]:
    a.post("/admin/seasons.php", {"action": act, "season_id": S2, "name": "HACKED", "drop_weeks": 9}, "/admin/invites.php")
check("admin cannot activate, rename, hide, delete or change a league 2 season", sql(f"SELECT CONCAT(name,'|',is_active,'|',is_hidden,'|',drop_weeks) FROM seasons WHERE id={S2}") == snap)
for act in ["toggle_admin", "toggle_active", "remove", "delete", "issue_reset"]:
    a.post("/admin/users.php", {"action": act, "user_id": BEA}, "/admin/invites.php")
check("admin cannot manage a league 2 member", sql(f"SELECT CONCAT(is_admin,is_active) FROM users WHERE id={BEA}") == "01" and count(f"SELECT COUNT(*) FROM league_members WHERE user_id={BEA} AND status='active'") == 1 and count(f"SELECT COUNT(*) FROM password_resets WHERE user_id={BEA}") == 0)
for act in ["toggle_active", "delete", "toggle_admin"]:
    a.post("/admin/users.php", {"action": act, "user_id": CARL}, "/admin/invites.php")
check("account shared with another league cannot be disabled, deleted or promoted from here", sql(f"SELECT CONCAT(is_admin,is_active) FROM users WHERE id={CARL}") == "01")
a.post("/admin/users.php", {"action": "remove", "user_id": CARL}, "/admin/invites.php")
check("admin can remove a shared member from THIS league only", sql(f"SELECT status FROM league_members WHERE user_id={CARL} AND league_id={L1}") == "removed" and sql(f"SELECT status FROM league_members WHERE user_id={CARL} AND league_id={L2}") == "active")
sql(f"UPDATE league_members SET status='active' WHERE user_id={CARL}")
a.post("/admin/users.php", {"action": "issue_reset", "user_id": SAM}, "/admin/invites.php")
check("admin can issue a reset to their own member", count(f"SELECT COUNT(*) FROM password_resets WHERE user_id={SAM}") == 1)
a.post("/admin/invites.php", {"action": "create", "label": "t", "max_uses": 3, "expires_days": 5}, "/admin/invites.php")
check("new invite belongs to the current league", count(f"SELECT COUNT(*) FROM invites WHERE label='t' AND league_id={L1}") == 1)
a.post("/admin/seasons.php", {"action": "add", "name": "North Season"}, "/admin/invites.php")
check("season names only need to be unique inside a league", count(f"SELECT COUNT(*) FROM seasons WHERE name='North Season'") == 2)
sql(f"DELETE FROM seasons WHERE league_id={L1} AND name='North Season'")

print("league 2 admin works inside league 2")
a2 = Client(); a2.login("admin2@example.com")
check("league 2 admin reaches admin pages and sees league 2", a2.req("/admin/teams.php")[0] == 200 and "Zebra Rink" in a2.req("/admin/teams.php")[1])
check("league 2 admin cannot see league 1 teams", "Anderson" not in a2.req("/admin/teams.php")[1])
check("league 2 admin cannot open a league 1 week", a2.req(f"/admin/week.php?id={W1[2]}")[0] == 404)
a2.post("/admin/seasons.php", {"action": "add", "name": "Winter 2"}, "/admin/invites.php")
new = int(sql(f"SELECT id FROM seasons WHERE name='Winter 2' AND league_id={L2}"))
a2.post("/admin/seasons.php", {"action": "activate", "season_id": new}, "/admin/invites.php")
check("activating a season in league 2 leaves league 1's active season alone", sql(f"SELECT is_active FROM seasons WHERE id={S1}") == "1" and sql(f"SELECT is_active FROM seasons WHERE id={S2}") == "0" and sql(f"SELECT is_active FROM seasons WHERE id={new}") == "1")
a2.post("/admin/seasons.php", {"action": "activate", "season_id": S2}, "/admin/invites.php")
a2.post("/admin/seasons.php", {"action": "delete", "season_id": new}, "/admin/invites.php")

# ---------------------------------------------------------------- invites
print("invites: one invite = one league")
anon = Client()
s, html, _ = anon.req("/signup.php?code=b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2")
check("invite page names the league and club", s == 200 and "Northern League" in html and "North Club" in html and "Already have an account" in html)
tok = anon.csrf("/signup.php?code=b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2")
anon.req("/signup.php", {"_csrf": tok, "code": "b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2", "name": "New Person", "email": "new@example.com", "password": "newpass123", "password_confirm": "newpass123"})
nid = sql("SELECT id FROM users WHERE email='new@example.com'")
check("new signup becomes a member of the invite's league only", nid != "" and sql(f"SELECT GROUP_CONCAT(league_id) FROM league_members WHERE user_id={nid}") == str(L2))
check("  and lands inside that league", "Zebra Rink" in anon.req("/index.php")[1] and "Anderson" not in anon.req("/index.php")[1])
check("invite use was counted once", sql(f"SELECT used_count FROM invites WHERE id={INV2}") == "1")
# existing account joins a second league
d2 = Client(); d2.login("dana@example.com")
s, html, _ = d2.req("/signup.php?code=b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2")
check("a signed-in member is asked to confirm joining", s == 200 and "Join" in html and "Northern League" in html and "Create account" not in html)
check("  and is not added just by looking", count(f"SELECT COUNT(*) FROM league_members WHERE user_id={DANA} AND league_id={L2}") == 0)
d2.post("/signup.php", {"code": "b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2"}, "/signup.php?code=b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2")
check("confirming adds the existing account to the league", count(f"SELECT COUNT(*) FROM league_members WHERE user_id={DANA} AND league_id={L2} AND status='active'") == 1)
check("  keeps their league 1 membership", count(f"SELECT COUNT(*) FROM league_members WHERE user_id={DANA} AND league_id={L1} AND status='active'") == 1)
check("  and now shows the switcher", "league-switch" in d2.req("/index.php")[1])
check("  and used up the invite", sql(f"SELECT used_count FROM invites WHERE id={INV2}") == "2")
d2.post("/signup.php", {"code": "b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2"}, "/signup.php?code=b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2")
check("invite that is used up no longer works", sql(f"SELECT used_count FROM invites WHERE id={INV2}") == "2" and "invalid, expired, or already used" in Client().req("/signup.php?code=b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2")[1])
# already a member: no double use
e = Client(); e.login("dana@example.com")
e.post("/signup.php", {"code": "a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1"}, "/signup.php?code=a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1")
check("an existing member using their own league's invite spends nothing", sql(f"SELECT used_count FROM invites WHERE id={INV1}") == "0")
# login-then-join
f = Client(); f.req("/login.php?invite=a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1")
s, _, h = f.login("bea@example.com")
check("signing in from an invite link goes on to the join page", "signup.php?code=a1a1" in h.get("Location", ""), h.get("Location"))
f.post("/signup.php", {"code": "a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1"}, "/signup.php?code=a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1")
check("  and joins the league", count(f"SELECT COUNT(*) FROM league_members WHERE user_id={BEA} AND league_id={L1} AND status='active'") == 1)
sql(f"UPDATE league_members SET status='removed' WHERE user_id={BEA} AND league_id={L1}")
sql(f"UPDATE invites SET used_count=0 WHERE id={INV1}")
g = Client(); g.login("bea@example.com"); g.post("/signup.php", {"code": "a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1"}, "/signup.php?code=a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1")
check("rejoining restores the membership", sql(f"SELECT status FROM league_members WHERE user_id={BEA} AND league_id={L1}") == "active")
sql(f"UPDATE league_members SET status='removed' WHERE user_id={BEA} AND league_id={L1}")
sql(f"UPDATE leagues SET status='archived' WHERE id={L1}")
check("an invite to an archived league is refused", "invalid, expired, or already used" in Client().req("/signup.php?code=a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1")[1])
sql(f"UPDATE leagues SET status='active' WHERE id={L1}")

# ---------------------------------------------------------------- history, time zones, caps
print("history and per-league time zones")
sql(f"UPDATE league_members SET status='removed' WHERE user_id={DANA} AND league_id={L1}")
l = Client(); l.login("admin@example.com")
check("a member who left keeps their place in that season's results", "Dana Curler" in l.req("/leaderboard.php")[1])
sql(f"UPDATE league_members SET status='active' WHERE user_id={DANA} AND league_id={L1}")
sql(f"UPDATE leagues SET timezone='America/New_York' WHERE id={L2}")
sql(f"UPDATE clubs SET time_format='24' WHERE id={CB}")
cc = Client(); cc.login("carl@example.com")
html2 = None
cc.post("/switch.php", {"league_id": L2, "back": "/index.php"}, "/index.php")
s, html2, _ = cc.req(f"/index.php?week={W2B}")
check("league 2 shows its own zone (ET) and its club's 24-hour clock", re.search(r"Open until [A-Za-z]{3} [A-Za-z]{3} \d+, \d\d:\d\d ET", html2) is not None, re.findall(r"Open until[^<]*", html2))
cc.post("/switch.php", {"league_id": L1, "back": "/index.php"}, "/index.php")
s, html1, _ = cc.req(f"/index.php?week={W1[2]}")
check("league 1 still shows Central and a 12-hour clock", re.search(r"Open until [A-Za-z]{3} [A-Za-z]{3} \d+, \d+:\d\d [AP]M CT", html1) is not None, re.findall(r"Open until[^<]*", html1))
check("footer says Curl Pick", "Curl Pick" in html1)
sql(f"UPDATE leagues SET default_lock_time='19:15' WHERE id={L2}")
cc.post("/switch.php", {"league_id": L2, "back": "/index.php"}, "/index.php")
fo2 = re.findall(r"<footer[^>]*>(.*?)</footer>", cc.req("/index.php")[1], re.S)[0]
cc.post("/switch.php", {"league_id": L1, "back": "/index.php"}, "/index.php")
fo1 = re.findall(r"<footer[^>]*>(.*?)</footer>", cc.req("/index.php")[1], re.S)[0]
check("footer follows the league: its own lock time and zone", "19:15" in fo2 and "America/New_York (ET)" in fo2 and "8:45 PM" in fo1 and "America/Chicago (CT)" in fo1, (fo1, fo2))
a_=Client(); a_.login("admin2@example.com")
a_.post("/admin/settings.php", {"timezone": "America/Denver", "time_format": "12", "default_lock_time": "18:30", "games_per_week": "6"}, "/admin/invites.php")
check("the league admin can change a league's lock time and zone from Settings", sql(f"SELECT CONCAT(timezone,default_lock_time,games_per_week) FROM leagues WHERE id={L2}") == "America/Denver18:306" and sql(f"SELECT default_lock_time FROM leagues WHERE id={L1}") == "20:45")

print("league limit per club")
p = Client(); p.login("admin@example.com")
sql(f"INSERT INTO leagues (club_id, name, slug) VALUES ({CB},'Second North','second')")
p.post("/admin/leagues.php", {"action": "league", "club_id": CB, "name": "Third North"}, "/admin/invites.php")
check("a club cannot go over its league limit", count(f"SELECT COUNT(*) FROM leagues WHERE club_id={CB}") == 2)
sql(f"UPDATE leagues SET status='archived' WHERE slug='second'")
p.post("/admin/leagues.php", {"action": "league", "club_id": CB, "name": "Third North"}, "/admin/invites.php")
check("archived leagues do not count toward the limit", count(f"SELECT COUNT(*) FROM leagues WHERE club_id={CB} AND name='Third North'") == 1)
p.post("/admin/leagues.php", {"action": "restore", "league_id": sql("SELECT id FROM leagues WHERE slug='second'")}, "/admin/invites.php")
check("an archived league cannot be restored past the limit", sql("SELECT status FROM leagues WHERE slug='second'") == "archived")
check("the new-club form offers a zone dropdown", '<select name="timezone">' in p.req("/admin/leagues.php")[1] and 'value="America/New_York"' in p.req("/admin/leagues.php")[1])
p.post("/admin/leagues.php", {"action": "club", "name": "Hobbiton Test", "timezone": "America/New_York", "league_cap": 3}, "/admin/invites.php")
check("a club can be created in the New York zone", sql("SELECT default_timezone FROM clubs WHERE slug='hobbiton-test'") == "America/New_York")
p.post("/admin/leagues.php", {"action": "club", "name": "Bad Zone Club", "timezone": "New York", "league_cap": 3}, "/admin/invites.php")
check("a made-up zone name is still refused", count("SELECT COUNT(*) FROM clubs WHERE slug='bad-zone-club'") == 0)
check("a plain member cannot open league management", d.req("/admin/leagues.php")[0] == 403)
check("a league admin cannot open league management", a.req("/admin/leagues.php")[0] == 403)

print(f"\n{PASS} passed, {FAIL} failed")
sys.exit(1 if FAIL else 0)
