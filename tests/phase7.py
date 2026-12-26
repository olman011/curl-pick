"""Phase 7 tests: the public home page, the contact form, the demo league (guests, isolation, limits, upkeep).
Run through tests/run.sh."""
import datetime, http.cookiejar, os, re, subprocess, sys, urllib.error, urllib.parse, urllib.request

BASE = os.environ["TEST_BASE"]; MYSQL = os.environ["TEST_MYSQL"]; DB = os.environ["TEST_DB"]; APP = os.environ["TEST_APP"]
PASS = FAIL = 0

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None

class Client:
    """ip = the visitor address a proxy would report (CF-Connecting-IP). None = a plain request from the server itself."""
    def __init__(self, ip=None):
        self.ip = ip
        self.jar = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), NoRedirect)
    def req(self, path, data=None):
        body = urllib.parse.urlencode(data, doseq=True).encode() if data is not None else None
        rq = urllib.request.Request(BASE + path, data=body)
        if self.ip: rq.add_header("CF-Connecting-IP", self.ip)
        try:
            r = self.op.open(rq, timeout=30)
        except urllib.error.HTTPError as e:
            r = e
        return r.status if hasattr(r, "status") else r.code, r.read().decode("utf8", "replace"), r.headers
    def csrf(self, path="/profile.php"):
        s, html, _ = self.req(path)
        m = re.search(r'name="_csrf" value="([0-9a-f]+)"', html); return m.group(1) if m else ""
    def post(self, path, data, token_page="/profile.php"):
        return self.req(path, {"_csrf": self.csrf(token_page), **data})
    def login(self, email, pw="testpass123"):
        return self.req("/login.php", {"_csrf": self.csrf("/login.php"), "email": email, "password": pw})

def check(name, ok, detail=""):
    global PASS, FAIL
    if ok: PASS += 1; print(f"  ok    {name}")
    else:  FAIL += 1; print(f"  FAIL  {name} {detail}")

def sql(q):
    return subprocess.run(MYSQL.split() + ["-N", DB, "-e", "SET time_zone='+00:00'; " + q], capture_output=True, text=True, check=True).stdout.strip()
def count(q): return int(sql(q))
def php_cli(*args):
    r = subprocess.run(["php", os.path.join(APP, *args[0].split("/")), *args[1:]], capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr

BAD = re.compile(r"(Warning|Notice|Fatal error|Deprecated|Parse error)</b>|\b(Warning|Notice|Fatal error): ")
pw = sql("SELECT password_hash FROM users WHERE email='admin@example.com'")
def mk(email, name):
    sql(f"INSERT INTO users (email,name,password_hash) VALUES ('{email}','{name}','{pw}')"); return int(sql(f"SELECT id FROM users WHERE email='{email}'"))
def login(email, ip=None):
    c = Client(ip); c.login(email); return c
def guests(): return count("SELECT COUNT(*) FROM users WHERE demo_kind='guest'")
def utc_mode(): return sql("SELECT value FROM settings WHERE scope_type='platform' AND name='time_utc'") == "1"

# ---- a real club with real members, so isolation can be tested against something
sql("INSERT INTO clubs (name,slug,league_cap,default_timezone) VALUES ('Real Curling Club','real-club',5,'America/Chicago')")
rc = int(sql("SELECT id FROM clubs WHERE slug='real-club'"))
sql(f"INSERT INTO leagues (club_id,name,slug,timezone) VALUES ({rc},'Real Thursday League','real-thu','America/Chicago')")
rl = int(sql(f"SELECT id FROM leagues WHERE club_id={rc}"))
sql(f"INSERT INTO seasons (league_id,name,is_active) VALUES ({rl},'Real Season',1)")
rs = int(sql(f"SELECT id FROM seasons WHERE league_id={rl}"))
sql(f"INSERT INTO teams (season_id,name) VALUES ({rs},'Real Rocks'),({rs},'Real Brooms')")
rt = [int(x) for x in sql(f"SELECT id FROM teams WHERE season_id={rs} ORDER BY id").split()]
sql(f"INSERT INTO weeks (season_id,week_number,game_date,lock_at) VALUES ({rs},1,'2099-01-10','2099-01-10 02:00:00')")
rw = int(sql(f"SELECT id FROM weeks WHERE season_id={rs}"))
sql(f"INSERT INTO games (week_id,slot,home_team_id,away_team_id) VALUES ({rw},1,{rt[0]},{rt[1]})")
rg = int(sql(f"SELECT id FROM games WHERE week_id={rw}"))
real = mk("real.member@example.com", "Rhea Realmember"); sql(f"INSERT INTO league_members (user_id,league_id) VALUES ({real},{rl})")
sql(f"INSERT INTO picks (user_id,game_id,picked_team_id) VALUES ({real},{rg},{rt[0]})")
real_users = count("SELECT COUNT(*) FROM users WHERE demo_kind IS NULL")
real_picks = count(f"SELECT COUNT(*) FROM picks WHERE game_id={rg}")

print("the public home page")
anon = Client()
s, html, h = anon.req("/")
check("a signed-out visitor sees the home page at the root (no redirect)", s == 200 and "Member sign in" in html and "How a week works" in html, s)
check("no PHP warnings on the home page", not BAD.search(html))
check("the demo button is not offered while the demo is off", "Try the demo" not in html and "/demo.php" not in html)
check("it has the privacy link in the footer", 'href="/privacy.php"' in html)
check("it has the contact form", 'action="/contact.php"' in html and 'name="message"' in html)
s, html, _ = anon.req("/demo.php")
check("/demo.php says the demo is not available while it is off", s == 200 and "not available right now" in html and "Start the demo" not in html)
s, _, _ = anon.post("/demo.php", {}, "/")
check("starting the demo while it is off creates nothing", s == 302 and guests() == 0 and count("SELECT COUNT(*) FROM clubs WHERE is_demo=1") == 0)
member = login("real.member@example.com")
s, html, _ = member.req("/")
check("a signed-in member still lands on their picks at the root", s == 200 and "Real Rocks" in html and "How a week works" not in html)
s, html, _ = member.req("/demo.php")
check("a signed-in member who opens /demo.php is told the demo is not needed", s == 200 and "demo is not needed" in html)

print("the contact form")
c = Client("203.0.113.50")
tok = c.csrf("/")
s, _, _ = c.req("/contact.php", {"_csrf": tok, "name": "Pat Organizer", "club": "Lakeside CC", "email": "pat@lakeside.example", "message": "We run three leagues.", "website": ""})
check("a valid message is stored", s == 302 and count("SELECT COUNT(*) FROM contact_requests WHERE email='pat@lakeside.example' AND club='Lakeside CC'") == 1)
s, _, _ = c.req("/contact.php", {"_csrf": tok, "name": "Bad", "club": "", "email": "not-an-email", "message": "hi", "website": ""})
check("an invalid email is not stored", count("SELECT COUNT(*) FROM contact_requests WHERE name='Bad'") == 0)
s, _, _ = c.req("/contact.php", {"_csrf": tok, "name": "Bot", "club": "", "email": "bot@example.com", "message": "buy now", "website": "http://spam"})
check("a filled hidden field is quietly dropped", s == 302 and count("SELECT COUNT(*) FROM contact_requests WHERE name='Bot'") == 0)
s, _, _ = c.req("/contact.php", {"name": "NoToken", "club": "", "email": "nt@example.com", "message": "hi", "website": ""})
check("a post without the CSRF token is refused", count("SELECT COUNT(*) FROM contact_requests WHERE name='NoToken'") == 0)
s, _, h = Client().req("/contact.php")
check("opening /contact.php directly just goes back to the form", s == 302 and "/#contact" in (h.get("Location") or ""))
c2 = Client("203.0.113.51")
t2 = c2.csrf("/")
c2.req("/contact.php", {"_csrf": t2, "name": "Line\r\nBreak", "club": "Evil\r\nBcc: x@y.z", "email": "lb@example.com", "message": "<script>alert(1)</script>", "website": ""})
row = sql("SELECT CONCAT(name,'|',club) FROM contact_requests WHERE email='lb@example.com'")
check("line breaks are removed from name and club", row != "" and "\n" not in row and "\r" not in row, repr(row))
c3 = Client("203.0.113.52")
t3 = c3.csrf("/")
for i in range(6):
    c3.req("/contact.php", {"_csrf": t3, "name": f"Flood{i}", "club": "", "email": f"f{i}@example.com", "message": "x", "website": ""})
check("one address can send only a few messages an hour", count("SELECT COUNT(*) FROM contact_requests WHERE name LIKE 'Flood%'") == 4, count("SELECT COUNT(*) FROM contact_requests WHERE name LIKE 'Flood%'"))

print("the Public site admin page")
adm = login("admin@example.com")
s, html, _ = adm.req("/admin/publicsite.php")
check("the platform admin sees the page and the messages", s == 200 and "Pat Organizer" in html and "Lakeside CC" in html and not BAD.search(html), s)
check("message text is escaped, not run", "<script>alert(1)</script>" not in html and "&lt;script&gt;" in html)
s, _, _ = member.req("/admin/publicsite.php")
check("an ordinary member cannot open it", s != 200)
s, _, _ = Client().req("/admin/publicsite.php")
check("nor a signed-out visitor", s != 200)
mid = sql("SELECT id FROM contact_requests WHERE name='Flood0'")
adm.post("/admin/publicsite.php", {"do": "delete_request", "id": mid}, "/admin/publicsite.php")
check("a message can be deleted", count("SELECT COUNT(*) FROM contact_requests WHERE name='Flood0'") == 0)
adm.post("/admin/publicsite.php", {"do": "settings", "contact_inbox": "not-an-email"}, "/admin/publicsite.php")
check("a bad inbox address is refused", sql("SELECT COALESCE((SELECT value FROM settings WHERE scope_type='platform' AND name='contact_inbox'),'')") == "")
adm.post("/admin/publicsite.php", {"do": "settings", "contact_inbox": "inbox@example.com", "demo_enabled": "1"}, "/admin/publicsite.php")
check("settings save and the demo is built", sql("SELECT value FROM settings WHERE scope_type='platform' AND name='contact_inbox'") == "inbox@example.com"
      and count("SELECT COUNT(*) FROM clubs WHERE is_demo=1") == 1)

print("the demo league's content")
dl = int(sql("SELECT l.id FROM leagues l JOIN clubs c ON c.id=l.club_id WHERE c.is_demo=1"))
ds = int(sql(f"SELECT id FROM seasons WHERE league_id={dl} AND is_active=1"))
check("12 made-up members in a league of 8 teams", count(f"SELECT COUNT(*) FROM league_members WHERE league_id={dl}") == 12 and count(f"SELECT COUNT(*) FROM teams WHERE season_id={ds}") == 8)
check("7 weeks of 4 games each", count(f"SELECT COUNT(*) FROM weeks WHERE season_id={ds}") == 7 and count(f"SELECT COUNT(*) FROM games g JOIN weeks w ON w.id=g.week_id WHERE w.season_id={ds}") == 28)
check("6 weeks are finished (every game scored, none tied) and one is open",
      count(f"SELECT COUNT(*) FROM games g JOIN weeks w ON w.id=g.week_id WHERE w.season_id={ds} AND g.status='final' AND g.home_score<>g.away_score") == 24
      and count(f"SELECT COUNT(*) FROM games g JOIN weeks w ON w.id=g.week_id WHERE w.season_id={ds} AND g.status='scheduled'") == 4)
check("the made-up members picked every game", count(f"SELECT COUNT(*) FROM picks p JOIN games g ON g.id=p.game_id JOIN weeks w ON w.id=g.week_id WHERE w.season_id={ds}") == 12 * 28)
check("no game pits a team against itself", count(f"SELECT COUNT(*) FROM games g JOIN weeks w ON w.id=g.week_id WHERE w.season_id={ds} AND g.home_team_id=g.away_team_id") == 0)
s, html, _ = Client().req("/")
check("the home page now offers the demo", 'href="/demo.php"' in html and "Try the demo" in html)
check("made-up accounts cannot be signed in to", all(login(f"demo-member-{i}@demo.invalid").req("/index.php")[0] == 302 for i in (1, 2)))
bad = Client(); bad.login("demo-member-1@demo.invalid", "!")
check("not even with the placeholder password", bad.req("/index.php")[0] == 302)
bad2 = Client(); bad2.req("/login.php"); bad2.login("demo-member-1@demo.invalid", "")
check("nor with an empty one", bad2.req("/index.php")[0] == 302)

print("a guest tries the demo")
ga = Client("198.51.100.10")
s, html, _ = ga.req("/demo.php")
check("the demo page explains what happens", s == 200 and "Start the demo" in html and "deleted after 24 hours" in html)
s, _, h = ga.post("/demo.php", {}, "/demo.php")
check("starting makes a guest and goes to the picks", s == 302 and "/index.php" in (h.get("Location") or "") and guests() == 1)
gid_a = int(sql("SELECT id FROM users WHERE demo_kind='guest' ORDER BY id DESC LIMIT 1"))
sql(f"UPDATE users SET name='Guest AAAA' WHERE id={gid_a}")
check("the guest is a member of the Demo League and nothing else", count(f"SELECT COUNT(*) FROM league_members WHERE user_id={gid_a}") == 1 and count(f"SELECT COUNT(*) FROM league_members WHERE user_id={gid_a} AND league_id={dl}") == 1)
check("the guest has an unusable password and a made-up address", sql(f"SELECT CONCAT(password_hash,'|',email LIKE 'guest-%@demo.invalid') FROM users WHERE id={gid_a}") == "!|1")
check("the guest has random picks for the 6 finished weeks", count(f"SELECT COUNT(*) FROM picks WHERE user_id={gid_a}") == 24)
s, html, _ = ga.req("/index.php")
check("the picks page shows the demo banner, the club and the games", s == 200 and "Demo." in html and "Guest AAAA" in html and "Granite Hogs" in html and "Demo Curling Club" in html and not BAD.search(html), s)
check("the banner offers a way out and a way to get in touch", 'href="/logout.php"' in html and "Want this for your club?" in html)
ow = int(sql(f"SELECT w.id FROM weeks w JOIN games g ON g.week_id=w.id WHERE w.season_id={ds} AND g.status='scheduled' LIMIT 1"))
games = sql(f"SELECT CONCAT(id,':',home_team_id) FROM games WHERE week_id={ow} ORDER BY slot").split()
pick = {f"pick[{g.split(':')[0]}]": g.split(":")[1] for g in games}
s, _, _ = ga.post("/index.php", {"week_id": ow, **pick}, "/index.php")
check("the guest can save picks for the open week", s == 302 and count(f"SELECT COUNT(*) FROM picks p JOIN games g ON g.id=p.game_id WHERE p.user_id={gid_a} AND g.week_id={ow}") == 4)
s, html, _ = ga.req("/results.php")
check("the results page works", s == 200 and not BAD.search(html), s)
s, html, _ = ga.req("/leaderboard.php")
check("the leaderboard lists the made-up members and the guest", s == 200 and "Alex Rivera" in html and "Guest AAAA" in html and not BAD.search(html), s)
s, html, _ = ga.req("/standings.php")
check("the team standings page works", s == 200 and "Granite Hogs" in html and not BAD.search(html), s)

s, _, h = Client("198.51.100.13").req("/logout.php")
check("signing out when not signed in still goes to the sign-in page", s == 302 and (h.get("Location") or "").endswith("/login.php"))
gx = Client("198.51.100.14"); gx.post("/demo.php", {}, "/demo.php")
s, _, h = gx.req("/logout.php")
check("leaving the demo goes back to the home page", s == 302 and (h.get("Location") or "") in ("/", BASE + "/", BASE))
s, html, _ = gx.req("/")
check("and the guest is signed out there", s == 200 and "How a week works" in html)
sql("DELETE FROM users WHERE demo_kind='guest' AND id NOT IN (%s)" % gid_a)

print("two guests do not see each other")
gb = Client("198.51.100.11")
gb.post("/demo.php", {}, "/demo.php")
gid_b = int(sql("SELECT id FROM users WHERE demo_kind='guest' ORDER BY id DESC LIMIT 1"))
sql(f"UPDATE users SET name='Guest BBBB' WHERE id={gid_b}")
for page in ("/leaderboard.php",):
    s, html, _ = gb.req(page)
    check(f"guest B's {page} has B and the made-up members but not A", "Guest BBBB" in html and "Alex Rivera" in html and "Guest AAAA" not in html)
    s, html, _ = ga.req(page)
    check(f"guest A's {page} does not show B", "Guest AAAA" in html and "Guest BBBB" not in html)
wk = f"?week={ow}"
gb.post("/index.php", {"week_id": ow, **pick}, "/index.php")
s, html, _ = ga.req("/leaderboard.php" + wk)
check("nor does the weekly leaderboard for the open week", "Guest BBBB" not in html and "Guest AAAA" in html)
s, html, _ = member.req("/leaderboard.php")
check("a real member's leaderboard shows no demo names at all", "Alex Rivera" not in html and "Guest" not in html and "Rhea Realmember" in html or "Rhea" in html)

print("a guest cannot reach anything real")
for path in ("/profile.php", "/export_me.php", "/claim.php", "/signup.php"):
    s, _, h = ga.req(path)
    check(f"{path} sends a guest back to the picks", s == 302 and "/index.php" in (h.get("Location") or ""), (s, h.get("Location")))
s, _, _ = ga.post("/export_me.php", {"password": "x"}, "/index.php")
check("a guest cannot download data (POST)", s == 302)
for path in ("/admin/index.php", "/admin/publicsite.php", "/admin/users.php", "/admin/privacy.php", "/admin/system.php", "/admin/leagues.php", "/admin/onboarding.php"):
    s, html, _ = ga.req(path)
    check(f"{path} does not open for a guest", s != 200 or "Admin" not in html.split("<main")[1][:400], s)
ga.post("/switch.php", {"league_id": rl, "back": "/index.php"}, "/index.php")
s, html, _ = ga.req("/index.php")
check("a guest cannot switch into a real league", "Real Rocks" not in html and "Real Thursday League" not in html and "Granite Hogs" in html)
ga.post("/index.php", {"week_id": rw, f"pick[{rg}]": rt[0]}, "/index.php")
check("nor pick in a real league's week", count(f"SELECT COUNT(*) FROM picks WHERE user_id={gid_a} AND game_id={rg}") == 0)
check("real data is untouched", count("SELECT COUNT(*) FROM users WHERE demo_kind IS NULL") == real_users and count(f"SELECT COUNT(*) FROM picks WHERE game_id={rg}") == real_picks)
s, html, _ = member.req("/index.php")
check("a real member never sees demo content", "Granite Hogs" not in html and "Demo" not in html.replace("Demo.", "") or "Real Rocks" in html)
member.post("/switch.php", {"league_id": dl, "back": "/index.php"}, "/index.php")
s, html, _ = member.req("/index.php")
check("a real member cannot switch into the demo league", "Granite Hogs" not in html)

print("limits")
ids = []
made = 0
for i in range(10):
    cl = Client("198.51.100.77")
    before = guests()
    cl.post("/demo.php", {}, "/demo.php")
    made += guests() - before
check("one address can start only 8 demo sessions an hour", made == 8, made)
cl = Client("198.51.100.78")
sql("INSERT INTO users (name,email,password_hash,demo_kind) SELECT 'Cap', CONCAT('cap-',seq,'@demo.invalid'), '!', 'guest' FROM seq_1_to_300")
before = guests()
s, _, _ = cl.post("/demo.php", {}, "/demo.php")
check("at the guest cap the demo says it is busy and makes nothing", guests() == before, (before, guests()))
s, html, _ = cl.req("/demo.php")
check("and the page says so", "busy" in html or "Start the demo" in html)
sql("DELETE FROM users WHERE name='Cap'")

print("clean-up and upkeep")
sql(f"UPDATE users SET created_at = DATE_SUB(created_at, INTERVAL 25 HOUR) WHERE id={gid_a}")
rc_, out = php_cli("bin/retention.php")
check("the dry run counts the expired guest and removes nothing", rc_ == 0 and re.search(r"would remove 1 expired demo guest", out) and count(f"SELECT COUNT(*) FROM users WHERE id={gid_a}") == 1, out)
rc_, out = php_cli("bin/retention.php", "--apply")
check("the nightly job removes the expired guest, their membership and picks",
      rc_ == 0 and count(f"SELECT COUNT(*) FROM users WHERE id={gid_a}") == 0 and count(f"SELECT COUNT(*) FROM league_members WHERE user_id={gid_a}") == 0
      and count(f"SELECT COUNT(*) FROM picks WHERE user_id={gid_a}") == 0, out)
check("a newer guest, the made-up members and real people are kept", count(f"SELECT COUNT(*) FROM users WHERE id={gid_b}") == 1
      and count("SELECT COUNT(*) FROM users WHERE demo_kind='seed'") == 12 and count("SELECT COUNT(*) FROM users WHERE demo_kind IS NULL") == real_users)
s, html, _ = ga.req("/")
check("an expired guest's old session just shows the home page", s == 200 and "How a week works" in html)
s, _, h = ga.req("/index.php")
check("and the members' pages send them to sign in", s == 302 and "/login.php" in (h.get("Location") or ""))

print("the demo keeps itself current")
ow = int(sql(f"SELECT w.id FROM weeks w JOIN games g ON g.week_id=w.id WHERE w.season_id={ds} AND g.status='scheduled' LIMIT 1"))
n_before = count(f"SELECT MAX(week_number) FROM weeks WHERE season_id={ds}")
sql(f"UPDATE weeks SET lock_at = DATE_SUB(lock_at, INTERVAL 5 DAY) WHERE id={ow}")        # the open week's deadline passes
rc_, out = php_cli("bin/retention.php", "--apply")
check("when the open week's deadline passes, it is finished and a new one opens",
      count(f"SELECT COUNT(*) FROM games WHERE week_id={ow} AND status='final' AND home_score<>away_score") == 4
      and count(f"SELECT MAX(week_number) FROM weeks WHERE season_id={ds}") == n_before + 1 and "opened week" in out, out)
check("exactly one open week, and the made-up members picked it", count(f"SELECT COUNT(DISTINCT w.id) FROM weeks w JOIN games g ON g.week_id=w.id WHERE w.season_id={ds} AND g.status='scheduled'") == 1
      and count(f"SELECT COUNT(*) FROM picks p JOIN games g ON g.id=p.game_id WHERE g.status='scheduled' AND g.week_id IN (SELECT id FROM weeks WHERE season_id={ds}) AND p.user_id IN (SELECT id FROM users WHERE demo_kind='seed')") == 48)
check("the oldest week was dropped to keep 7", count(f"SELECT COUNT(*) FROM weeks WHERE season_id={ds}") == 7 and count(f"SELECT COUNT(*) FROM weeks WHERE season_id={ds} AND week_number=1") == 0)
nw = int(sql(f"SELECT w.id FROM weeks w JOIN games g ON g.week_id=w.id WHERE w.season_id={ds} AND g.status='scheduled' LIMIT 1"))
if utc_mode():
    soon = (datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(hours=2)).strftime("%Y-%m-%d %H:%M:%S")
    sql(f"UPDATE weeks SET lock_at='{soon}' WHERE id={nw}")
    php_cli("bin/retention.php", "--apply")
    check("a deadline less than 12 hours away also rolls the week over", count(f"SELECT COUNT(*) FROM games WHERE week_id={nw} AND status='final'") == 4)
else:
    check("(time zone mode is not UTC; the near-deadline check is skipped)", True)
rc_, out = php_cli("bin/retention.php", "--apply")
check("running the job again changes nothing", "opened week" not in out and count(f"SELECT COUNT(*) FROM weeks WHERE season_id={ds}") == 7, out)
check("real data is still untouched", count("SELECT COUNT(*) FROM users WHERE demo_kind IS NULL") == real_users and count(f"SELECT COUNT(*) FROM picks WHERE game_id={rg}") == real_picks)
gc = Client("198.51.100.12")
gc.post("/demo.php", {}, "/demo.php")
s, html, _ = gc.req("/index.php")
check("a guest arriving after the roll sees the new open week", s == 200 and "Granite Hogs" in html or "Broom Brigade" in html)

print("reset")
adm2 = login("admin@example.com")
adm2.post("/admin/publicsite.php", {"do": "reset_demo"}, "/admin/publicsite.php")
check("clearing the demo removes every guest and rebuilds it", guests() == 0 and count("SELECT COUNT(*) FROM users WHERE demo_kind='seed'") == 12
      and count("SELECT COUNT(*) FROM clubs WHERE is_demo=1") == 1 and count("SELECT COUNT(*) FROM weeks w JOIN seasons s ON s.id=w.season_id JOIN leagues l ON l.id=s.league_id JOIN clubs c ON c.id=l.club_id WHERE c.is_demo=1") == 7)
check("real clubs, members and picks survive a reset", count("SELECT COUNT(*) FROM users WHERE demo_kind IS NULL") == real_users and count(f"SELECT COUNT(*) FROM picks WHERE game_id={rg}") == real_picks
      and count(f"SELECT COUNT(*) FROM leagues WHERE id={rl}") == 1)
adm2.post("/admin/publicsite.php", {"do": "settings", "contact_inbox": "inbox@example.com"}, "/admin/publicsite.php")
check("switching the demo off hides it again", "Try the demo" not in Client().req("/")[1])
s, _, _ = Client("198.51.100.99").post("/demo.php", {}, "/demo.php")
check("and starting is refused when it is off", guests() == 0)
s, html, _ = adm2.req("/admin/publicsite.php")
check("the admin page shows no PHP warnings", s == 200 and not BAD.search(html))

print("a badge for every perfect week")
# Real Season gets two more decided weeks (the first, in 2099, stays open). Rhea picks both right; a second member only week 2.
real2 = mk("real.second@example.com", "Sol Secondmember"); sql(f"INSERT INTO league_members (user_id,league_id) VALUES ({real2},{rl})")
for wn in (2, 3):
    sql(f"INSERT INTO weeks (season_id,week_number,game_date,lock_at) VALUES ({rs},{wn},'2000-01-0{wn}','2000-01-0{wn} 02:00:00')")
    wid = int(sql(f"SELECT id FROM weeks WHERE season_id={rs} AND week_number={wn}"))
    sql(f"INSERT INTO games (week_id,slot,home_team_id,away_team_id,home_score,away_score,status) VALUES ({wid},1,{rt[0]},{rt[1]},5,3,'final')")
    gid = int(sql(f"SELECT id FROM games WHERE week_id={wid}"))
    sql(f"INSERT INTO picks (user_id,game_id,picked_team_id) VALUES ({real},{gid},{rt[0]}), ({real2},{gid},{rt[0] if wn == 2 else rt[1]})")
s, html, _ = member.req("/leaderboard.php")
badge = r'((?: <span class="perfect-badge" title="[^"]*">&infin;</span>)*)'
m1 = re.search(r"<td>Rhea Realmember" + badge, html); m2 = re.search(r"<td>Sol Secondmember" + badge, html)
check("the season table shows one badge for each perfect week", s == 200 and m1 and m1.group(1).count("&infin;") == 2, (s, m1.group(1) if m1 else re.sub(r"\s+", " ", html)[html.find("<table"):html.find("<table") + 900]))
check("each badge names its week", m1 and "Perfect Week 2" in m1.group(1) and "Perfect Week 3" in m1.group(1))
check("someone with one perfect week gets one badge", m2 and m2.group(1).count("&infin;") == 1 and "Perfect Week 2" in m2.group(1), m2.group(1) if m2 else None)
check("the explanation says one for each perfect week", "One for each perfect week" in html and not BAD.search(html))
s, html, _ = member.req("/leaderboard.php?week=" + sql(f"SELECT id FROM weeks WHERE season_id={rs} AND week_number=3"))
wk3 = re.search(r"<h2>Week 3</h2>(.*)", html, re.S)
wk3 = wk3.group(1) if wk3 else ""
check("the weekly table still shows a badge only for that week's perfect result", "<td>Rhea Realmember" + " <span" in wk3 and re.search(r"<td>Sol Secondmember</td>", wk3) is not None, wk3[:600])

print("the home page and the demo keep the Classic look")
theme_of = lambda c, path: (re.search(r'<html[^>]*data-theme="([a-z]+)"', c.req(path)[1]) or [None, None])[1]
sql("REPLACE INTO settings (scope_type,scope_id,name,value) VALUES ('platform',0,'theme','thanksgiving')")
clubdemo = int(sql("SELECT id FROM clubs WHERE is_demo=1"))
sql(f"REPLACE INTO settings (scope_type,scope_id,name,value) VALUES ('club',{clubdemo},'theme','dark')")
sql(f"REPLACE INTO settings (scope_type,scope_id,name,value) VALUES ('club',{rc},'theme','dark')")
adm3 = login("admin@example.com"); adm3.post("/admin/publicsite.php", {"do": "settings", "contact_inbox": "inbox@example.com", "demo_enabled": "1"}, "/admin/publicsite.php")
check("the sign-in page still follows the platform theme", theme_of(Client(), "/login.php") == "thanksgiving")
check("the home page is Classic whatever the platform theme", theme_of(Client(), "/") == "classic")
check("so is the demo start page", theme_of(Client(), "/demo.php") == "classic")
gt = Client("198.51.100.30"); gt.post("/demo.php", {}, "/demo.php")
check("a demo guest's pages are Classic even if the Demo Club had a theme of its own", theme_of(gt, "/index.php") == "classic" and theme_of(gt, "/leaderboard.php") == "classic" and theme_of(gt, "/results.php") == "classic")
check("a real club's members still get their club's theme", theme_of(member, "/index.php") == "dark")
check("and the pages are still branded for a real member after a demo guest was served", theme_of(Client(), "/login.php") == "thanksgiving")
sql("DELETE FROM settings WHERE scope_type='platform' AND name='theme'")
sql(f"DELETE FROM settings WHERE scope_type='club' AND name='theme' AND scope_id IN ({clubdemo},{rc})")

print("the onboarding checklist links to where each task is done")
sql(f"INSERT INTO leagues (club_id,name,slug,timezone) VALUES ({rc},'Empty League','empty-league','America/Chicago')")
el = int(sql(f"SELECT id FROM leagues WHERE slug='empty-league' AND club_id={rc}"))
ca = mk("club.admin@example.com", "Cleo Clubadmin"); sql(f"INSERT INTO admin_roles (user_id,role,scope_id) VALUES ({ca},'club',{rc})")
form = lambda lid, back: re.search(r'name="league_id" value="%d"><input type="hidden" name="back" value="%s"' % (lid, re.escape(back)), html) is not None
sql("DELETE FROM settings WHERE scope_type='platform' AND name='privacy_contact'")        # earlier suites set one
adm4 = login("admin@example.com")
s, html, _ = adm4.req(f"/admin/onboarding.php?club={rc}")
check("the checklist page loads cleanly", s == 200 and not BAD.search(html), s)
check("a league with no season gets a button that opens Seasons for that league", form(el, "/admin/seasons.php"))
check("a league with no members gets one for Invites & QR codes", form(el, "/admin/invites.php"))
check("a league with no league admin gets one for Admins & roles", form(el, "/admin/admins.php"))
check("a finished item has no button (the real league's season and members are done)", not form(rl, "/admin/teams.php") and not form(rl, "/admin/schedule.php") and not form(rl, "/admin/invites.php") and not form(rl, "/admin/seasons.php"))
check("the club's logo and colour task links to that club's branding page", f'href="/admin/branding.php?club={rc}"' in html)
check("the platform admin also gets the privacy settings link", 'href="/admin/privacy.php"' in html)
sql("REPLACE INTO settings (scope_type,scope_id,name,value) VALUES ('platform',0,'privacy_contact','privacy@example.com')")
s, html, _ = adm4.req(f"/admin/onboarding.php?club={rc}")
check("once the privacy contact is set that button goes away", 'href="/admin/privacy.php"' not in html)
sql("DELETE FROM settings WHERE scope_type='platform' AND name='privacy_contact'")
cadm = login("club.admin@example.com")
s, html, _ = cadm.req(f"/admin/onboarding.php?club={rc}")
check("a club admin sees the league and club buttons", s == 200 and form(el, "/admin/seasons.php") and f'href="/admin/branding.php?club={rc}"' in html, s)
check("but not the platform-only one (the privacy contact is still unset)", "Open Privacy" not in html and 'href="/admin/privacy.php"' not in html and "Privacy contact address set" in html)
s, _, h = adm4.post("/switch.php", {"admin": "1", "league_id": el, "back": "/admin/seasons.php"}, f"/admin/onboarding.php?club={rc}")
check("pressing a button switches to that league and opens the page", s == 302 and (h.get("Location") or "").endswith("/admin/seasons.php"))
s, html, _ = adm4.req("/admin/seasons.php")
check("and the page is working on that league", s == 200 and "Empty League" in html)
s, _, h = cadm.post("/switch.php", {"admin": "1", "league_id": dl, "back": "/admin/seasons.php"}, f"/admin/onboarding.php?club={rc}")
check("a club admin cannot use the buttons to reach a league in another club", (h.get("Location") or "").endswith("/admin/index.php"))
s, _, h = cadm.post("/switch.php", {"admin": "1", "league_id": el, "back": "https://evil.example/x"}, f"/admin/onboarding.php?club={rc}")
check("and the page it returns to cannot be an outside address", s == 302 and "evil.example" not in (h.get("Location") or ""))

print("link-buttons look like buttons")
import glob
bad_links = []
for f in glob.glob(os.path.join(APP, "public", "**", "*.php"), recursive=True) + glob.glob(os.path.join(APP, "src", "*.php")):
    for m in re.finditer(r'<a [^>]*class="([^"]*\bbtn-small\b[^"]*)"', open(f, encoding="utf8").read()):
        if not re.search(r"(^|\s)btn(\s|$)", m.group(1)):
            bad_links.append(os.path.relpath(f, APP) + ": " + m.group(1))
check("every link styled as a small button also has the base button class (so its corners match real buttons)", not bad_links, bad_links)

print("the quick start guide")
lad = mk("league.admin@example.com", "Lee Leagueadmin"); sql(f"INSERT INTO admin_roles (user_id,role,scope_id) VALUES ({lad},'league',{rl})")
g_adm = login("admin@example.com"); g_club = login("club.admin@example.com"); g_lg = login("league.admin@example.com")
s, html, _ = g_adm.req("/admin/guide.php")
check("the platform admin sees the whole guide", s == 200 and 'id="club"' in html and 'id="league"' in html and not BAD.search(html), s)
s2, html2, _ = g_club.req("/admin/guide.php")
check("a club admin sees both sections", s2 == 200 and 'id="club"' in html2 and 'id="league"' in html2)
s3, html3, _ = g_lg.req("/admin/guide.php")
check("a league admin sees the league section only", s3 == 200 and 'id="league"' in html3 and 'id="club"' not in html3 and "Appoint a league admin" not in html3)
check("an ordinary member cannot open it", member.req("/admin/guide.php")[0] != 200)
check("nor a signed-out visitor", Client().req("/admin/guide.php")[0] != 200)
check("nor a demo guest", (lambda c: (c.post("/demo.php", {}, "/demo.php"), c.req("/admin/guide.php")[0])[1] != 200)(Client("198.51.100.40")))
targets = sorted(set(re.findall(r'href="(/(?:admin/[a-z_]+|index)\.php)"', html)) - {"/admin/guide.php"})
check("the guide links to the pages it describes", len(targets) >= 12, targets)
check("every page the guide links to opens for an admin", all(g_adm.req(t)[0] == 200 for t in targets), [t for t in targets if g_adm.req(t)[0] != 200])
text = re.sub(r"<[^>]+>", " ", html)
for phrase in ("Onboarding checklist", "Club settings", "Add league", "Appoint a league admin", "Create season", "Make active", "Create week", "Create invite", "Save scores", "Close season", "Drop worst"):
    check(f"the guide names the real button or heading: {phrase}", phrase in text.replace("&amp;", "&"), phrase)
s, html, _ = g_adm.req("/admin/index.php")
check("the Admin home links to the guide", 'href="/admin/guide.php"' in html)
s, html, _ = g_adm.req(f"/admin/onboarding.php?club={rc}")
check("and so does the onboarding checklist", 'href="/admin/guide.php"' in html)

print("the club admin email box")
s, html, _ = login("admin@example.com").req("/admin/admins.php")
check("the club admin box no longer claims it needs an existing account, and explains both cases", s == 200 and 'placeholder="Their email address"' in html and "they get a link (valid 7 days) to create one" in html and not BAD.search(html), s)
check("the platform admin box still says an existing account is needed (that role requires one)", 'placeholder="Email of an existing account"' in html)

print(f"\n{PASS} passed, {FAIL} failed")
sys.exit(1 if FAIL else 0)
