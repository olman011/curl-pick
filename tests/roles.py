"""Phase 3 role, delegation, email-visibility and audit-log tests. Run through tests/run.sh."""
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
def count(q): return int(sql(q))
def has(html, *names): return all(n in html for n in names)
def none(html, *names): return not any(n in html for n in names)

# ---------------------------------------------------------------- fixture: two clubs, three leagues, one of each role
pw = sql("SELECT password_hash FROM users WHERE email='admin@example.com'")
def mk(email, name):
    sql(f"INSERT INTO users (email,name,password_hash) VALUES ('{email}','{name}','{pw}')")
    return int(sql(f"SELECT id FROM users WHERE email='{email}'"))
def club(name, slug, cap=5):
    sql(f"INSERT INTO clubs (name,slug,league_cap) VALUES ('{name}','{slug}',{cap})"); return int(sql(f"SELECT id FROM clubs WHERE slug='{slug}'"))
def league(c, name, slug):
    sql(f"INSERT INTO leagues (club_id,name,slug) VALUES ({c},'{name}','{slug}')"); return int(sql(f"SELECT id FROM leagues WHERE club_id={c} AND slug='{slug}'"))
def season_with_team(l, team):
    sql(f"INSERT INTO seasons (league_id,name,is_active) VALUES ({l},'Season {team}',1)")
    s = int(sql(f"SELECT id FROM seasons WHERE league_id={l} AND is_active=1"))
    sql(f"INSERT INTO teams (season_id,name) VALUES ({s},'{team}')"); return s

R1 = club("Rink Alpha Club", "ralpha"); R2 = club("Rink Beta Club", "rbeta")
LA = league(R1, "Alpha League A", "a"); LB = league(R1, "Alpha League B", "b"); LC = league(R2, "Beta League C", "c")
for l, t in ((LA, "Teamofa"), (LB, "Teamofb"), (LC, "Teamofc")): season_with_team(l, t)
PLAT = mk("plat@example.com", "Plat Admin"); CADM = mk("cadm@example.com", "Club Alpha Admin")
LAA = mk("laa@example.com", "League A Admin"); LAB = mk("lab@example.com", "League B Admin")
MA = mk("ma@example.com", "Member Aaa"); MB = mk("mb@example.com", "Member Bbb"); MC = mk("mc@example.com", "Member Ccc")
BOTH = mk("both@example.com", "Member Both"); LONE = mk("lone@example.com", "Member Lone")
for u, l in ((LAA, LA), (LAB, LB), (MA, LA), (MB, LB), (MC, LC), (BOTH, LA), (BOTH, LC)):
    sql(f"INSERT INTO league_members (user_id,league_id) VALUES ({u},{l})")
sql(f"INSERT INTO admin_roles (user_id,role,scope_id) VALUES ({PLAT},'platform',0),({CADM},'club',{R1}),({LAA},'league',{LA}),({LAB},'league',{LB})")
sql("UPDATE users SET is_admin=1 WHERE id IN (%d,%d,%d,%d)" % (PLAT, CADM, LAA, LAB))
def login(email):
    c = Client(); c.login(email); return c
plat, cadm, laa, lab, ma, lone = (login(e) for e in ["plat@example.com", "cadm@example.com", "laa@example.com", "lab@example.com", "ma@example.com", "lone@example.com"])
role_rows = lambda u: sql(f"SELECT GROUP_CONCAT(CONCAT(role,':',scope_id) ORDER BY role,scope_id) FROM admin_roles WHERE user_id={u}")

print("who can open what")
for who, c in (("platform admin", plat), ("club admin", cadm), ("league admin", laa)):
    s, html, _ = c.req("/admin/index.php"); check(f"{who} opens the admin dashboard", s == 200 and not BAD.search(html), s)
check("a plain member cannot open the dashboard", ma.req("/admin/index.php")[0] == 403)
check("a member with no admin role sees no Admin link", "/admin/index.php" not in ma.req("/index.php")[1])
check("an admin sees the Admin link", "/admin/index.php" in laa.req("/index.php")[1])
check("league admin: dashboard shows their league only", has(laa.req("/admin/index.php")[1], "Alpha League A") and none(laa.req("/admin/index.php")[1], "Alpha League B", "Beta League C", "Rink Beta Club"))
html = cadm.req("/admin/index.php")[1]; check("club admin: sees every league in their club, no other club", has(html, "Alpha League A", "Alpha League B") and none(html, "Beta League C", "Rink Beta Club"))
html = plat.req("/admin/index.php")[1]; check("platform admin: sees everything", has(html, "Alpha League A", "Beta League C", "Rink Beta Club"))
check("league management: platform yes, club yes, league no", (plat.req("/admin/leagues.php")[0], cadm.req("/admin/leagues.php")[0], laa.req("/admin/leagues.php")[0]) == (200, 200, 403))
check("the themes page opens for every admin, but only the platform admin sees the platform default", all(c.req("/admin/theme.php")[0] == 200 for c in (plat, cadm, laa)) and "Platform default" in plat.req("/admin/theme.php")[1] and "Platform default" not in laa.req("/admin/theme.php")[1] and ma.req("/admin/theme.php")[0] == 403)
check("audit log and admins pages open to every admin, closed to members", all(c.req(p)[0] == 200 for c in (plat, cadm, laa) for p in ("/admin/audit.php", "/admin/admins.php")) and ma.req("/admin/audit.php")[0] == 403 and ma.req("/admin/admins.php")[0] == 403)
check("the club admin sees only their club on the club page", has(cadm.req("/admin/leagues.php")[1], "Rink Alpha Club") and none(cadm.req("/admin/leagues.php")[1], "Rink Beta Club"))

print("clubs and leagues")
cadm.post("/admin/leagues.php", {"action": "club", "name": "Sneaky Club", "timezone": "America/Chicago", "league_cap": 5})
check("a club admin cannot create a club", count("SELECT COUNT(*) FROM clubs WHERE slug='sneaky-club'") == 0)
cadm.post("/admin/leagues.php", {"action": "cap", "club_id": R1, "league_cap": 50})
check("a club admin cannot change the league limit", sql(f"SELECT league_cap FROM clubs WHERE id={R1}") == "5")
plat.post("/admin/leagues.php", {"action": "cap", "club_id": R1, "league_cap": 6})
check("a platform admin can", sql(f"SELECT league_cap FROM clubs WHERE id={R1}") == "6")
plat.post("/admin/leagues.php", {"action": "club", "name": "Gamma Club", "timezone": "America/Toronto", "league_cap": 3})
check("a platform admin can create a club", count("SELECT COUNT(*) FROM clubs WHERE slug='gamma-club'") == 1)
cadm.post("/admin/leagues.php", {"action": "league", "club_id": R1, "name": "Alpha League D"})
check("a club admin can create a league in their club", count(f"SELECT COUNT(*) FROM leagues WHERE club_id={R1} AND name='Alpha League D'") == 1)
cadm.post("/admin/leagues.php", {"action": "league", "club_id": R2, "name": "Intruder League"})
check("  but not in another club", count("SELECT COUNT(*) FROM leagues WHERE name='Intruder League'") == 0)
LD = int(sql(f"SELECT id FROM leagues WHERE name='Alpha League D'"))
cadm.post("/admin/leagues.php", {"action": "archive", "league_id": LD})
check("a club admin can archive a league in their club", sql(f"SELECT status FROM leagues WHERE id={LD}") == "archived")
cadm.post("/admin/leagues.php", {"action": "archive", "league_id": LC})
check("  but not another club's", sql(f"SELECT status FROM leagues WHERE id={LC}") == "active")
laa.post("/admin/leagues.php", {"action": "archive", "league_id": LA})
check("a league admin cannot archive their league", sql(f"SELECT status FROM leagues WHERE id={LA}") == "active")

print("delegation")
laa.post("/admin/admins.php", {"action": "appoint_league", "user_id": MA, "league_id": LA})
check("a league admin cannot appoint anyone", role_rows(MA) == "NULL")
laa.post("/admin/admins.php", {"action": "appoint_club", "club_id": R1, "email": "ma@example.com"})
laa.post("/admin/admins.php", {"action": "appoint_platform", "email": "ma@example.com"})
check("  nor a club or platform admin", role_rows(MA) == "NULL")
cadm.post("/admin/admins.php", {"action": "appoint_league", "user_id": MA, "league_id": LB})
check("a club admin can appoint a member of the club as admin of one of its leagues", role_rows(MA) == f"league:{LB}")
check("  and the old admin flag follows", sql(f"SELECT is_admin FROM users WHERE id={MA}") == "1")
cadm.post("/admin/admins.php", {"action": "appoint_league", "user_id": MA, "league_id": LA})
check("  one person can administer several leagues of the club", role_rows(MA) == f"league:{LA},league:{LB}")
cadm.post("/admin/admins.php", {"action": "appoint_league", "user_id": LONE, "league_id": LA})
check("a club admin cannot appoint someone who is not in the club", role_rows(LONE) == "NULL")
cadm.post("/admin/admins.php", {"action": "appoint_league", "user_id": MC, "league_id": LA})
check("  nor a member of another club", role_rows(MC) == "NULL")
cadm.post("/admin/admins.php", {"action": "appoint_league", "user_id": MC, "league_id": LC})
check("a club admin cannot appoint into another club's league", role_rows(MC) == "NULL")
cadm.post("/admin/admins.php", {"action": "appoint_club", "club_id": R1, "email": "mb@example.com"})
cadm.post("/admin/admins.php", {"action": "appoint_platform", "email": "mb@example.com"})
check("a club admin cannot appoint club or platform admins", role_rows(MB) == "NULL")
plat.post("/admin/admins.php", {"action": "appoint_club", "club_id": R1, "email": "mb@example.com"})
check("a platform admin can appoint a club admin", role_rows(MB) == f"club:{R1}")
check("  and not for a club that does not exist", (plat.post("/admin/admins.php", {"action": "appoint_club", "club_id": 99999, "email": "mc@example.com"}), role_rows(MC))[1] == "NULL")
plat.post("/admin/admins.php", {"action": "appoint_club", "club_id": R1, "email": "nobody@example.com"})
check("  an unknown email appoints nobody", count("SELECT COUNT(*) FROM users WHERE email='nobody@example.com'") == 0)
mbc = login("mb@example.com")
check("the new club admin reaches the club page", mbc.req("/admin/leagues.php")[0] == 200)
sql(f"DELETE FROM admin_roles WHERE user_id={MB}"); sql(f"UPDATE users SET is_admin=0 WHERE id={MB}")

print("revoking")
laa.post("/admin/admins.php", {"action": "revoke", "user_id": LAA, "role": "league", "scope_id": LA})
check("nobody can remove their own role", role_rows(LAA) == f"league:{LA}")
laa.post("/admin/admins.php", {"action": "revoke", "user_id": CADM, "role": "club", "scope_id": R1})
check("a league admin cannot remove a club admin", role_rows(CADM) == f"club:{R1}")
laa.post("/admin/admins.php", {"action": "revoke", "user_id": PLAT, "role": "platform", "scope_id": 0})
check("  nor a platform admin", role_rows(PLAT) == "platform:0")
cadm.post("/admin/admins.php", {"action": "revoke", "user_id": PLAT, "role": "platform", "scope_id": 0})
check("a club admin cannot remove a platform admin", role_rows(PLAT) == "platform:0")
lab.post("/admin/admins.php", {"action": "revoke", "user_id": MA, "role": "league", "scope_id": LB})
check("anyone with scope at that node can remove a role there (league admin of the same league)", role_rows(MA) == f"league:{LA}")
lab.post("/admin/admins.php", {"action": "revoke", "user_id": MA, "role": "league", "scope_id": LA})
check("  but not in a league they do not cover", role_rows(MA) == f"league:{LA}")
cadm.post("/admin/admins.php", {"action": "revoke", "user_id": MA, "role": "league", "scope_id": LA})
check("a club admin can remove league admins in their club", role_rows(MA) == "NULL" and sql(f"SELECT is_admin FROM users WHERE id={MA}") == "0")
plat.post("/admin/admins.php", {"action": "revoke", "user_id": PLAT, "role": "platform", "scope_id": 0})
check("the last platform admin cannot be removed", role_rows(PLAT) == "platform:0")

print("administering a league you do not play in")
check("a club admin who plays nowhere is told so on the play pages", "not in a league" in cadm.req("/index.php")[1] and "/admin/index.php" in cadm.req("/index.php")[1])
html = cadm.req("/admin/teams.php")[1]
check("  but administers their club's leagues (acting league defaults to the first)", has(html, "Teamofa") and none(html, "Teamofc"))
s, _, h = cadm.post("/switch.php", {"admin": "1", "league_id": LB, "back": "/admin/teams.php"})
html = cadm.req("/admin/teams.php")[1]
check("switching what they administer changes the admin pages", has(html, "Teamofb") and none(html, "Teamofa", "Teamofc") and "Administering" in html)
cadm.post("/switch.php", {"admin": "1", "league_id": LC, "back": "/admin/teams.php"})
check("they cannot switch to a league in another club", "Teamofc" not in cadm.req("/admin/teams.php")[1])
laa.post("/switch.php", {"admin": "1", "league_id": LB, "back": "/admin/teams.php"})
check("a league admin cannot switch to a league they do not cover", has(laa.req("/admin/teams.php")[1], "Teamofa") and "Teamofb" not in laa.req("/admin/teams.php")[1])
s, _, h = cadm.post("/switch.php", {"admin": "1", "league_id": LA, "back": "/index.php"})
check("an admin switch never lands on a play page", h.get("Location", "") == "/admin/index.php", h.get("Location"))
# admin work on a league you do not play in: a season, an invite
cadm.post("/switch.php", {"admin": "1", "league_id": LA, "back": "/admin/index.php"})
cadm.post("/admin/invites.php", {"action": "create", "label": "from club admin", "max_uses": 2, "expires_days": 3}, "/admin/invites.php")
check("a club admin can create an invite for a league they administer", count(f"SELECT COUNT(*) FROM invites WHERE label='from club admin' AND league_id={LA}") == 1)
check("a platform admin sees every league's teams one at a time", has(plat.req("/admin/teams.php")[1], "Team"))

print("who may touch whose account")
sql(f"INSERT INTO league_members (user_id,league_id) VALUES ({CADM},{LA}),({PLAT},{LA}) ON DUPLICATE KEY UPDATE status='active'")
before = count("SELECT COUNT(*) FROM password_resets")
for target in (CADM, PLAT):
    for act in ("issue_reset", "remove", "toggle_active", "delete"):
        laa.post("/admin/users.php", {"action": act, "user_id": target})
check("a league admin cannot reset, remove, disable or delete an admin above them", count("SELECT COUNT(*) FROM password_resets") == before and count(f"SELECT COUNT(*) FROM league_members WHERE user_id IN ({CADM},{PLAT}) AND league_id={LA} AND status='active'") == 2 and sql(f"SELECT COUNT(*) FROM users WHERE id IN ({CADM},{PLAT}) AND is_active=1") == "2")
cadm.post("/switch.php", {"admin": "1", "league_id": LA, "back": "/admin/index.php"})
cadm.post("/admin/users.php", {"action": "issue_reset", "user_id": PLAT})
check("a club admin cannot reset a platform admin", count("SELECT COUNT(*) FROM password_resets") == before)
cadm.post("/admin/users.php", {"action": "issue_reset", "user_id": MA})
check("a club admin can reset an ordinary member", count("SELECT COUNT(*) FROM password_resets") == before + 1)
laa.post("/admin/users.php", {"action": "remove", "user_id": MA})
check("a league admin can remove an ordinary member", sql(f"SELECT status FROM league_members WHERE user_id={MA} AND league_id={LA}") == "removed")
sql(f"UPDATE league_members SET status='active' WHERE user_id={MA}")
laa.post("/admin/users.php", {"action": "toggle_active", "user_id": BOTH})
check("a league admin cannot disable an account that is also in another league", sql(f"SELECT is_active FROM users WHERE id={BOTH}") == "1")
plat.post("/switch.php", {"admin": "1", "league_id": LA, "back": "/admin/index.php"})
plat.post("/admin/users.php", {"action": "toggle_active", "user_id": BOTH})
check("a platform admin can", sql(f"SELECT is_active FROM users WHERE id={BOTH}") == "0")
sql(f"UPDATE users SET is_active=1 WHERE id={BOTH}")
sql(f"DELETE FROM league_members WHERE user_id IN ({CADM},{PLAT}) AND league_id={LA}")

print("email addresses")
html = laa.req("/admin/users.php")[1]
check("a league admin sees emails of their own league's members", has(html, "ma@example.com", "both@example.com"))
check("  and no one else's", none(html, "mb@example.com", "mc@example.com", "lab@example.com"))
n0 = count("SELECT COUNT(*) FROM audit_log WHERE action='email.view'")
laa.req("/admin/users.php")
check("every view of the member list is recorded", count("SELECT COUNT(*) FROM audit_log WHERE action='email.view'") == n0 + 1 and sql(f"SELECT CONCAT(scope_type,':',scope_id) FROM audit_log WHERE action='email.view' ORDER BY id DESC LIMIT 1") == f"league:{LA}")
s, csv, h = laa.req("/admin/users.php?export=csv")
check("an export has this league's people only", s == 200 and "text/csv" in h.get("Content-Type", "") and has(csv, "ma@example.com", "both@example.com") and none(csv, "mb@example.com", "mc@example.com"))
check("  and is recorded", count(f"SELECT COUNT(*) FROM audit_log WHERE action='email.export' AND scope_id={LA}") == 1)
check("a plain member cannot export", ma.req("/admin/users.php?export=csv")[0] == 403)
sql(f"UPDATE users SET name='=HYPERLINK(1)' WHERE id={MB}")
s, csv, _ = lab.req("/admin/users.php?export=csv")
check("spreadsheet formulas in names are neutralised in the export", "'=HYPERLINK(1)" in csv and "\n=HYPERLINK" not in csv)
sql(f"UPDATE users SET name='Member Bbb' WHERE id={MB}")
html = plat.req("/profile.php")[1]; check("members' emails are not shown to other members (profile shows only your own)", "mb@example.com" not in ma.req("/leaderboard.php")[1] + ma.req("/results.php")[1])

print("the audit log")
for act in ("role.grant", "role.revoke", "league.create", "league.archive", "club.create", "club.set_cap", "member.remove", "reset.issue"):
    check(f"{act} was recorded", count(f"SELECT COUNT(*) FROM audit_log WHERE action='{act}'") >= 1)
plat.post("/admin/theme.php", {"action": "platform_theme", "theme": "classic"})
check("a theme change is recorded", count("SELECT COUNT(*) FROM audit_log WHERE action='theme.change'") == 1)
check("the record names who, where and from which address", sql("SELECT CONCAT(actor_name,'|',scope_type,'|',ip) FROM audit_log WHERE action='club.create' ORDER BY id DESC LIMIT 1") == "Plat Admin|club|127.0.0.1")
check("no email address is ever written to the log", count("SELECT COUNT(*) FROM audit_log WHERE details LIKE '%@%'") == 0)
html = laa.req("/admin/audit.php")[1]
check("a league admin sees their league's entries only", "Alpha League A" in html and none(html, "Alpha League B", "Beta League C", "Sneaky"))
html = cadm.req("/admin/audit.php")[1]
check("a club admin sees their club and its leagues, not other clubs", has(html, "Rink Alpha Club") and none(html, "Beta League C"))
html = plat.req("/admin/audit.php")[1]
check("a platform admin sees all, with addresses", has(html, "Gamma Club") and "from 127.0.0.1" in html)
check("a league admin does not see addresses", "from 127.0.0.1" not in laa.req("/admin/audit.php")[1])
check("filtering by action works", "email.export" in laa.req("/admin/audit.php?action=email.export")[1] and "email.view" not in laa.req("/admin/audit.php?action=email.export")[1].split("<h1>")[1].split("</form>")[1])
check("a member cannot read it", ma.req("/admin/audit.php")[0] == 403)

print("settings by role")
laa.post("/admin/settings.php", {"timezone": "America/Denver", "time_format": "24", "default_lock_time": "19:00", "games_per_week": "5"})
check("a league admin changes their league's settings", sql(f"SELECT CONCAT(timezone,default_lock_time,games_per_week) FROM leagues WHERE id={LA}") == "America/Denver19:005")
check("  but not the club-wide clock", sql(f"SELECT time_format FROM clubs WHERE id={R1}") == "12")
cadm.post("/switch.php", {"admin": "1", "league_id": LA, "back": "/admin/index.php"})
cadm.post("/admin/settings.php", {"timezone": "America/Denver", "time_format": "24", "default_lock_time": "19:00", "games_per_week": "5"})
check("a club admin can change the club clock", sql(f"SELECT time_format FROM clubs WHERE id={R1}") == "24")
check("that is recorded", count("SELECT COUNT(*) FROM audit_log WHERE action IN ('club.time_format','league.settings')") >= 2)

print("a club with no leagues yet")
GC = int(sql("SELECT id FROM clubs WHERE slug='gamma-club'")); NEWADM = mk("gadm@example.com", "Gamma Admin")
plat.post("/admin/admins.php", {"action": "appoint_club", "club_id": GC, "email": "gadm@example.com"})
g = login("gadm@example.com")
check("its club admin reaches the dashboard and the club page", g.req("/admin/index.php")[0] == 200 and g.req("/admin/leagues.php")[0] == 200 and "Gamma Club" in g.req("/admin/leagues.php")[1])
check("  league pages wait until there is a league", g.req("/admin/teams.php")[0] == 403)
g.post("/admin/leagues.php", {"action": "league", "club_id": GC, "name": "Gamma First"}, "/admin/leagues.php")
check("  and they create the first league", count(f"SELECT COUNT(*) FROM leagues WHERE club_id={GC}") == 1 and g.req("/admin/teams.php")[0] != 403, (sql("SELECT COUNT(*) FROM leagues WHERE club_id=%d" % GC), g.req("/admin/teams.php")[0]))

print("losing a role")
sql(f"DELETE FROM admin_roles WHERE user_id={LAB}")
check("an admin whose role is removed loses access on the next request", lab.req("/admin/index.php")[0] == 403)
sql(f"INSERT INTO admin_roles (user_id,role,scope_id) VALUES ({LAB},'league',{LB})")

print(f"\n{PASS} passed, {FAIL} failed")
sys.exit(1 if FAIL else 0)
