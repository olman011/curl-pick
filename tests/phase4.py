"""Phase 4 tests: closed seasons, exports, club management, deleting, club admin invitations. Run through tests/run.sh."""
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

# ---------------------------------------------------------------- fixture
pw = sql("SELECT password_hash FROM users WHERE email='admin@example.com'")
def mk(email, name):
    sql(f"INSERT INTO users (email,name,password_hash) VALUES ('{email}','{name}','{pw}')")
    return int(sql(f"SELECT id FROM users WHERE email='{email}'"))
def club(name, slug):
    sql(f"INSERT INTO clubs (name,slug,league_cap) VALUES ('{name}','{slug}',5)"); return int(sql(f"SELECT id FROM clubs WHERE slug='{slug}'"))
def league(c, name, slug):
    sql(f"INSERT INTO leagues (club_id,name,slug) VALUES ({c},'{name}','{slug}')"); return int(sql(f"SELECT id FROM leagues WHERE club_id={c} AND slug='{slug}'"))
def login(email):
    c = Client(); c.login(email); return c

C1 = club("Four Club", "four"); C2 = club("Other Club", "other")
L1 = league(C1, "Four One", "one"); L2 = league(C1, "Four Two", "two"); L3 = league(C2, "Other One", "o1")
PLAT = mk("plat4@example.com", "Plat Four"); CA = mk("ca4@example.com", "Club Admin Four"); LA1 = mk("la1@example.com", "League One Admin")
LA2 = mk("la2@example.com", "League Two Admin")
M1 = mk("m1@example.com", "Member One"); M2 = mk("m2@example.com", "Member Two"); M3 = mk("m3@example.com", "Member Three"); M4 = mk("m4@example.com", "Member Four")
for u, l in ((LA1, L1), (M1, L1), (M2, L1), (M3, L1), (LA2, L2), (M4, L2)):
    sql(f"INSERT INTO league_members (user_id,league_id) VALUES ({u},{l})")
sql(f"INSERT INTO admin_roles (user_id,role,scope_id) VALUES ({PLAT},'platform',0),({CA},'club',{C1}),({LA1},'league',{L1}),({LA2},'league',{L2})")
sql(f"UPDATE users SET is_admin=1 WHERE id IN ({PLAT},{CA},{LA1},{LA2})")

def season(l, name):
    sql(f"INSERT INTO seasons (league_id,name,is_active) VALUES ({l},'{name}',1)"); s = int(sql(f"SELECT id FROM seasons WHERE league_id={l} AND name='{name}'"))
    sql(f"INSERT INTO teams (season_id,name) VALUES ({s},'Team One {s}'),({s},'Team Two {s}')"); return s
S1 = season(L1, "Four Season"); S2 = season(L2, "Two Season")
t1, t2 = (int(x) for x in sql(f"SELECT id FROM teams WHERE season_id={S1} ORDER BY id").split())
sql(f"INSERT INTO weeks (season_id,week_number,game_date,lock_at) VALUES ({S1},1,CURDATE(),DATE_SUB(NOW(),INTERVAL 2 DAY)),({S1},2,CURDATE(),DATE_ADD(NOW(),INTERVAL 2 DAY))")
w1, w2 = (int(x) for x in sql(f"SELECT id FROM weeks WHERE season_id={S1} ORDER BY week_number").split())
sql(f"INSERT INTO games (week_id,slot,home_team_id,away_team_id,home_score,away_score,status) VALUES ({w1},1,{t1},{t2},5,3,'final'),({w1},2,{t2},{t1},6,2,'final'),({w2},1,{t1},{t2},NULL,NULL,'scheduled')")
g1, g2 = (int(x) for x in sql(f"SELECT id FROM games WHERE week_id={w1} ORDER BY slot").split())
# winners: g1 -> t1, g2 -> t2.  Member One 2 right, Member Two 1 right, Member Three 0 right.
for u, a, b in ((M1, t1, t2), (M2, t1, t1), (M3, t2, t1)):
    sql(f"INSERT INTO picks (user_id,game_id,picked_team_id) VALUES ({u},{g1},{a}),({u},{g2},{b})")
plat, ca, la1, la2, m1 = (login(e) for e in ["plat4@example.com", "ca4@example.com", "la1@example.com", "la2@example.com", "m1@example.com"])
board = lambda c: c.req(f"/leaderboard.php?season={S1}")[1]
def row_has(html, name, correct): return re.search(re.escape(name) + r".*?<td class=\"num\">" + str(correct) + r"</td>", html, re.S) is not None
def order_ok(html, *names):
    pos = [html.find(n) for n in names]; return all(p >= 0 for p in pos) and pos == sorted(pos)

print("before closing")
html = board(m1)
check("the live leaderboard ranks Member One 2, Member Two 1, Member Three 0", order_ok(html, "Member One", "Member Two", "Member Three") and row_has(html, "Member One", 2) and row_has(html, "Member Two", 1))
check("an unclosed season shows Close season on the Seasons page", "Close season" in la1.req("/admin/seasons.php")[1])

print("closing a season")
m1.post("/admin/seasons.php", {"action": "close", "season_id": S1})
check("a plain member cannot close a season", sql(f"SELECT closed_at IS NULL FROM seasons WHERE id={S1}") == "1")
la1.post("/admin/seasons.php", {"action": "close", "season_id": S1})
check("a game with no score blocks closing", sql(f"SELECT closed_at IS NULL FROM seasons WHERE id={S1}") == "1")
la1.post("/admin/seasons.php", {"action": "close", "season_id": S2})
check("a league admin cannot close another league's season", sql(f"SELECT closed_at IS NULL FROM seasons WHERE id={S2}") == "1")
la1.post("/admin/seasons.php", {"action": "close", "season_id": S1, "force": "1"})
check("closing anyway works", sql(f"SELECT closed_at IS NOT NULL FROM seasons WHERE id={S1}") == "1")
check("the final leaderboard was saved", sql(f"SELECT GROUP_CONCAT(CONCAT(member_name,':',correct,':',rank_no) ORDER BY position) FROM season_results WHERE season_id={S1}") == "Member One:2:1,Member Two:1:2,League One Admin:0:3,Member Three:0:3")
check("so were the team standings", count(f"SELECT COUNT(*) FROM season_team_results WHERE season_id={S1}") == 2)
check("closing is in the audit log", count("SELECT COUNT(*) FROM audit_log WHERE action='season.close'") == 1)
html = board(m1)
check("the leaderboard shows the same numbers after closing", order_ok(html, "Member One", "Member Two", "Member Three") and row_has(html, "Member One", 2) and row_has(html, "Member Two", 1))
la1.post("/admin/teams.php", {"action": "add", "name": "Sneaky Team"})
check("a closed season's teams can no longer be changed", count("SELECT COUNT(*) FROM teams WHERE name='Sneaky Team'") == 0)
la1.post(f"/admin/week.php?id={w1}", {"week_id": w1, "game_date": "2027-01-01", "lock_time": "20:45"})
check("nor its weeks", sql(f"SELECT game_date <> '2027-01-01' FROM weeks WHERE id={w1}") == "1")

print("reopening")
la1.post("/admin/seasons.php", {"action": "reopen", "season_id": S1})
check("a league admin cannot reopen a season", sql(f"SELECT closed_at IS NOT NULL FROM seasons WHERE id={S1}") == "1")
ca.post("/admin/seasons.php", {"action": "reopen", "season_id": S1})
check("a club admin can", sql(f"SELECT closed_at IS NULL FROM seasons WHERE id={S1}") == "1" and count(f"SELECT COUNT(*) FROM season_results WHERE season_id={S1}") == 0)
check("and it is recorded", count("SELECT COUNT(*) FROM audit_log WHERE action='season.reopen'") == 1)
la1.post("/admin/seasons.php", {"action": "close", "season_id": S1, "force": "1"})
check("it can be closed again", count(f"SELECT COUNT(*) FROM season_results WHERE season_id={S1}") == 4)

print("exports")
s, csv, h = la1.req(f"/admin/export.php?season={S1}&what=results")
check("the results CSV lists the frozen ranking", s == 200 and "text/csv" in h.get("Content-Type", "") and order_ok(csv, "Member One", "Member Two", "Member Three"))
s, csv, _ = la1.req(f"/admin/export.php?season={S1}&what=picks")
check("the picks CSV has every pick", s == 200 and csv.count("Member One") == 2 and csv.count("Member Three") == 2 and "@" not in csv)
check("another league's admin gets nothing", la2.req(f"/admin/export.php?season={S1}&what=results")[0] == 404)
check("a member cannot export", m1.req(f"/admin/export.php?season={S1}&what=results")[0] == 403)
check("exports are recorded", count("SELECT COUNT(*) FROM audit_log WHERE action='season.export'") == 2)

print("the record survives trimming the picks")
sql("DELETE FROM picks")
html = board(m1)
check("the closed leaderboard is unchanged with every pick gone", order_ok(html, "Member One", "Member Two", "Member Three") and row_has(html, "Member One", 2) and row_has(html, "Member Two", 1))
html = m1.req(f"/standings.php?season={S1}")[1]
check("so is the team standings page", has(html, f"Team One {S1}", f"Team Two {S1}"))
sql(f"DELETE FROM users WHERE id={M3}")
html = board(m1)
check("a deleted account shows as Former member, and keeps its place", "Former member" in html and "Member Three" not in html and row_has(html, "Former member", 0))
s, csv, _ = la1.req(f"/admin/export.php?season={S1}&what=results")
check("and in the export", "Former member" in csv and "Member Three" not in csv)

print("archive and delete")
ca.post("/admin/leagues.php", {"action": "archive", "league_id": L2})
check("a league with an open season cannot be archived", sql(f"SELECT status FROM leagues WHERE id={L2}") == "active")
la2.post("/admin/seasons.php", {"action": "close", "season_id": S2, "force": "1"})
ca.post("/admin/leagues.php", {"action": "archive", "league_id": L2})
check("once its seasons are closed it can", sql(f"SELECT status FROM leagues WHERE id={L2}") == "archived")
ca.post("/admin/leagues.php", {"action": "delete_league", "league_id": L2, "confirm_name": "Four Two"})
check("a club admin cannot delete a league", count(f"SELECT COUNT(*) FROM leagues WHERE id={L2}") == 1)
plat.post("/admin/leagues.php", {"action": "delete_league", "league_id": L1, "confirm_name": "Four One"})
check("an active league cannot be deleted", count(f"SELECT COUNT(*) FROM leagues WHERE id={L1}") == 1)
plat.post("/admin/leagues.php", {"action": "delete_league", "league_id": L2, "confirm_name": "wrong"})
check("a wrong confirmation name deletes nothing", count(f"SELECT COUNT(*) FROM leagues WHERE id={L2}") == 1)
plat.post("/admin/leagues.php", {"action": "delete_league", "league_id": L2, "confirm_name": "Four Two"})
check("a platform admin can delete an archived league", count(f"SELECT COUNT(*) FROM leagues WHERE id={L2}") == 0 and count(f"SELECT COUNT(*) FROM seasons WHERE league_id={L2}") == 0 and count(f"SELECT COUNT(*) FROM season_results WHERE season_id={S2}") == 0)
check("its admin role went with it", count(f"SELECT COUNT(*) FROM admin_roles WHERE role='league' AND scope_id={L2}") == 0)
check("the deletion is in the audit log", count("SELECT COUNT(*) FROM audit_log WHERE action='league.delete'") == 1)
check("the other league is untouched", count(f"SELECT COUNT(*) FROM season_results WHERE season_id={S1}") == 4)

print("club settings, disable, delete")
ca.post("/admin/leagues.php", {"action": "club_settings", "club_id": C1, "name": "Four Club Renamed", "timezone": "America/Denver", "time_format": "24"})
check("a club admin changes their club's name, zone and clock", sql(f"SELECT CONCAT(name,'|',default_timezone,'|',time_format) FROM clubs WHERE id={C1}") == "Four Club Renamed|America/Denver|24")
ca.post("/admin/leagues.php", {"action": "club_settings", "club_id": C2, "name": "Hijack", "timezone": "America/Denver", "time_format": "24"})
check("not another club's", sql(f"SELECT name FROM clubs WHERE id={C2}") == "Other Club")
la1.post("/admin/leagues.php", {"action": "club_settings", "club_id": C1, "name": "Nope", "timezone": "America/Denver", "time_format": "12"})
check("a league admin cannot reach club settings", sql(f"SELECT name FROM clubs WHERE id={C1}") == "Four Club Renamed")
ca.post("/admin/leagues.php", {"action": "club_settings", "club_id": C1, "name": "Four Club", "timezone": "Not/AZone", "time_format": "12"})
check("a made-up zone is refused", sql(f"SELECT default_timezone FROM clubs WHERE id={C1}") == "America/Denver")
ca.post("/admin/leagues.php", {"action": "club_disable", "club_id": C1})
check("a club admin cannot disable their club", sql(f"SELECT status FROM clubs WHERE id={C1}") == "active")
plat.post("/admin/leagues.php", {"action": "club_disable", "club_id": C1})
check("a platform admin can", sql(f"SELECT status FROM clubs WHERE id={C1}") == "disabled")
check("its members are shut out", "Four One" not in m1.req("/index.php")[1] or "not in a league" in m1.req("/index.php")[1])
ca.post("/admin/leagues.php", {"action": "league", "club_id": C1, "name": "Late League"})
check("a disabled club's admin cannot add leagues", count("SELECT COUNT(*) FROM leagues WHERE name='Late League'") == 0)
plat.post("/admin/leagues.php", {"action": "club_enable", "club_id": C1})
check("enabling brings it back", sql(f"SELECT status FROM clubs WHERE id={C1}") == "active" and "not in a league" not in m1.req("/index.php")[1])
plat.post("/admin/leagues.php", {"action": "delete_club", "club_id": C2, "confirm_name": "Other Club"})
check("an enabled club cannot be deleted", count(f"SELECT COUNT(*) FROM clubs WHERE id={C2}") == 1)
plat.post("/admin/leagues.php", {"action": "club_disable", "club_id": C2})
plat.post("/admin/leagues.php", {"action": "delete_club", "club_id": C2, "confirm_name": "Other Club"})
check("a club with an active league cannot be deleted", count(f"SELECT COUNT(*) FROM clubs WHERE id={C2}") == 1)
plat.post("/admin/leagues.php", {"action": "archive", "league_id": L3})
ca.post("/admin/leagues.php", {"action": "delete_club", "club_id": C2, "confirm_name": "Other Club"})
check("a club admin cannot delete a club", count(f"SELECT COUNT(*) FROM clubs WHERE id={C2}") == 1)
plat.post("/admin/leagues.php", {"action": "delete_club", "club_id": C2, "confirm_name": "Other"})
check("a wrong name deletes nothing", count(f"SELECT COUNT(*) FROM clubs WHERE id={C2}") == 1)
plat.post("/admin/leagues.php", {"action": "delete_club", "club_id": C2, "confirm_name": "Other Club"})
check("a platform admin can delete a disabled, empty club", count(f"SELECT COUNT(*) FROM clubs WHERE id={C2}") == 0 and count(f"SELECT COUNT(*) FROM leagues WHERE club_id={C2}") == 0)
check("that is recorded", count("SELECT COUNT(*) FROM audit_log WHERE action='club.delete'") == 1)

print("inviting the first admin of a club by email")
inv0 = count("SELECT COUNT(*) FROM club_admin_invites")
ca.post("/admin/admins.php", {"action": "appoint_club", "club_id": C1, "email": "new1@example.com"})
check("a club admin cannot invite club admins", count("SELECT COUNT(*) FROM club_admin_invites") == inv0)
plat.post("/admin/admins.php", {"action": "appoint_club", "club_id": C1, "email": "new1@example.com"})
check("a platform admin can invite a new email", count("SELECT COUNT(*) FROM club_admin_invites WHERE email='new1@example.com'") == 1)
html = plat.req("/admin/admins.php")[1]
m = re.search(r"/claim\.php\?token=([0-9a-f]{48})", html)
check("the link is shown once", m is not None and "/claim.php?token=" not in plat.req("/admin/admins.php")[1])
tok = m.group(1) if m else ""
check("the token is stored only as a hash", count(f"SELECT COUNT(*) FROM club_admin_invites WHERE token_hash='{tok}'") == 0)
anon = Client()
s, html, _ = anon.req(f"/claim.php?token={tok}")
check("the link shows a sign-up form for that address", s == 200 and "new1@example.com" in html and 'name="password"' in html)
s, html, _ = m1.req(f"/claim.php?token={tok}")
check("someone signed in as another person is told it is not theirs", "different email" in html)
anon.post(f"/claim.php", {"token": tok, "name": "Brand New", "password": "x", "password_confirm": "y"}, f"/claim.php?token={tok}")
check("a bad password is refused", count("SELECT COUNT(*) FROM users WHERE email='new1@example.com'") == 0)
anon.post(f"/claim.php", {"token": tok, "name": "Brand New", "password": "longenough1", "password_confirm": "longenough1"}, f"/claim.php?token={tok}")
check("the account is created with the club role", sql(f"SELECT GROUP_CONCAT(r.role,':',r.scope_id) FROM admin_roles r JOIN users u ON u.id=r.user_id WHERE u.email='new1@example.com'") == f"club:{C1}")
check("and they are signed in and can open the club page", anon.req("/admin/leagues.php")[0] == 200)
check("the invitation is single use", "invalid, expired, or already used" in Client().req(f"/claim.php?token={tok}")[1])
check("the grant is audited", count("SELECT COUNT(*) FROM audit_log WHERE action='role.grant' AND details LIKE '%invitation%'") == 1)
plat.post("/admin/admins.php", {"action": "appoint_club", "club_id": C1, "email": "new2@example.com"})
tok2 = re.search(r"/claim\.php\?token=([0-9a-f]{48})", plat.req("/admin/admins.php")[1]).group(1)
check("a second invitation works before it expires", "new2@example.com" in Client().req(f"/claim.php?token={tok2}")[1])
sql("UPDATE club_admin_invites SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE email='new2@example.com'")
check("an expired invitation does not work", "invalid, expired" in Client().req(f"/claim.php?token={tok2}")[1])
check("a made-up token does not work", "invalid, expired" in Client().req("/claim.php?token=" + "0" * 48)[1])

print(f"\n{PASS} passed, {FAIL} failed")
sys.exit(1 if FAIL else 0)
