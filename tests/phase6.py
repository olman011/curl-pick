"""Phase 6 tests: rate limiting, privacy notice, data export, account deletion, retention, health, system and onboarding pages.
Run through tests/run.sh."""
import http.cookiejar, json, os, re, subprocess, sys, urllib.error, urllib.parse, urllib.request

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
            r = self.op.open(rq, timeout=20)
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
def count(q): return int(sql(q))

BAD = re.compile(r"(Warning|Notice|Fatal error|Deprecated|Parse error)</b>|\b(Warning|Notice|Fatal error): ")

pw = sql("SELECT password_hash FROM users WHERE email='admin@example.com'")
def mk(email, name):
    sql(f"INSERT INTO users (email,name,password_hash) VALUES ('{email}','{name}','{pw}')"); return int(sql(f"SELECT id FROM users WHERE email='{email}'"))
def club(name, slug, tz="America/Chicago"):
    sql(f"INSERT INTO clubs (name,slug,league_cap,default_timezone) VALUES ('{name}','{slug}',5,'{tz}')"); return int(sql(f"SELECT id FROM clubs WHERE slug='{slug}'"))
def league(c, name, slug, tz="America/Chicago"):
    sql(f"INSERT INTO leagues (club_id,name,slug,timezone) VALUES ({c},'{name}','{slug}','{tz}')"); return int(sql(f"SELECT id FROM leagues WHERE club_id={c} AND slug='{slug}'"))
def member(u, l): sql(f"INSERT INTO league_members (user_id,league_id) VALUES ({u},{l})")
def role(u, r, scope): sql(f"INSERT INTO admin_roles (user_id,role,scope_id) VALUES ({u},'{r}',{scope})")
def login(email, ip=None):
    c = Client(ip); c.login(email); return c
def season(lid, name, created, active=0, closed=0, saved=0, users=()):
    sql(f"INSERT INTO seasons (league_id,name,is_active,closed_at,created_at) VALUES ({lid},'{name}',{active},{'NOW()' if closed else 'NULL'},'{created}')")
    sid = int(sql(f"SELECT id FROM seasons WHERE league_id={lid} AND name='{name}'"))
    sql(f"INSERT INTO teams (season_id,name) VALUES ({sid},'Home {sid}'),({sid},'Away {sid}')")
    h, a = (int(x) for x in sql(f"SELECT GROUP_CONCAT(id ORDER BY id) FROM teams WHERE season_id={sid}").split(","))
    sql(f"INSERT INTO weeks (season_id,week_number,game_date,lock_at) VALUES ({sid},1,'2026-01-10','2026-01-10 02:00:00')")
    wid = int(sql(f"SELECT id FROM weeks WHERE season_id={sid}"))
    sql(f"INSERT INTO games (week_id,slot,home_team_id,away_team_id,home_score,away_score,status) VALUES ({wid},1,{h},{a},10,5,'final')")
    gid = int(sql(f"SELECT id FROM games WHERE week_id={wid}"))
    for i, u in enumerate(users):
        sql(f"INSERT INTO picks (user_id,game_id,picked_team_id) VALUES ({u},{gid},{h})")
        if saved:
            sql(f"INSERT INTO season_results (season_id,user_id,member_name,position,rank_no,correct,weeks_counted,perfect_weeks,medal) "
                f"SELECT {sid},id,name,{i+1},{i+1},1,1,1,0 FROM users WHERE id={u}")
    return sid
def picks_of(sid): return count(f"SELECT COUNT(*) FROM picks p JOIN games g ON g.id=p.game_id JOIN weeks w ON w.id=g.week_id WHERE w.season_id={sid}")
def retention(*args):
    r = subprocess.run(["php", os.path.join(APP, "bin", "retention.php"), *args], capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr

# =========================================================== rate limiting
print("sign-in throttling")
KT = club("Throttle Club", "throttle"); LT = league(KT, "Throttle L", "tl")
VIC = mk("victim6@example.com", "Vic Tim"); member(VIC, LT)
OTH = mk("other6@example.com", "Oth Er"); member(OTH, LT)

def try_login(ip, email, pw="testpass123"):
    c = Client(ip); s, _, h = c.login(email, pw)
    ok = "login.php" not in (h.get("Location") or "")
    return ok, ("" if ok else c.req("/login.php")[1])

for i in range(6):
    ok, html = try_login("198.51.100.10", "victim6@example.com", "wrong-password")
check("wrong passwords just say so", not ok and "incorrect" in html)
ok, html = try_login("198.51.100.10", "victim6@example.com")
check("after 6 misses even the right password is refused for a while", not ok and "Too many unsuccessful sign-in attempts" in html)
check("the wait is stated in minutes", re.search(r"about (a minute|\d+ minutes)", html) is not None)
ok, html = try_login("198.51.100.11", "victim6@example.com")
check("the real owner on another connection is not locked out", ok)
ok, html = try_login("198.51.100.10", "other6@example.com")
check("the same address can still sign in to a different account", ok)
ok, html = try_login("198.51.100.10", "victim6@example.com", "wrong-password")
check("a blocked attempt gets the same wording whether or not the account exists", "Too many" in html)
ok2, html2 = try_login("198.51.100.10", "nobody6@example.com", "x")
check("an unknown email gets an ordinary failure, not a tell", not ok2 and "incorrect" in html2)

for i in range(6):
    try_login("198.51.100.12", "nobody-a@example.com", "x")
ok, html = try_login("198.51.100.12", "nobody-a@example.com", "x")
check("unknown emails are throttled exactly like real ones", "Too many" in html)

for i in range(5): try_login("198.51.100.13", "victim6@example.com", "wrong-password")
ok, _ = try_login("198.51.100.13", "victim6@example.com")
check("a good sign-in works while under the limit", ok)
for i in range(5): try_login("198.51.100.13", "victim6@example.com", "wrong-password")
ok, _ = try_login("198.51.100.13", "victim6@example.com")
check("a good sign-in resets that connection's count for that email", ok)

for i in range(30): try_login("198.51.100.20", f"spray{i}@example.com", "x")
ok, html = try_login("198.51.100.20", "victim6@example.com")
check("one address trying many emails is stopped as a whole", not ok and "Too many" in html)
ok, _ = try_login("198.51.100.21", "victim6@example.com")
check("other addresses are unaffected by it", ok)

print("the server's own requests are not throttled")
rows_before = count("SELECT COUNT(*) FROM rate_limits")
for i in range(10): try_login(None, "victim6@example.com", "wrong-password")
ok, _ = try_login(None, "victim6@example.com")
check("10 misses with no visitor address, then a good sign-in works", ok)
check("nothing was counted for them", count("SELECT COUNT(*) FROM rate_limits") == rows_before)

print("one account cannot be locked out from everywhere cheaply")
sql("DELETE FROM rate_limits")
for n in range(7):
    for k in range(6):
        try_login(f"198.51.101.{n+1}", "victim6@example.com", "wrong-password")
ok, html = try_login("198.51.101.200", "victim6@example.com")
check("42 misses from 7 addresses trips the per-account limit (spread-out guessing)", not ok and "Too many" in html)
sql("DELETE FROM rate_limits")

print("counters stored safely and expire")
for i in range(3): try_login("198.51.100.30", "victim6@example.com", "wrong-password")
check("counters exist", count("SELECT COUNT(*) FROM rate_limits") >= 1)
check("no email or address is stored in the clear", count("SELECT COUNT(*) FROM rate_limits WHERE key_hash LIKE '%@%' OR key_hash LIKE '%198.51%' OR CHAR_LENGTH(key_hash)<>64") == 0)
for i in range(3): try_login("198.51.100.30", "victim6@example.com", "wrong-password")
ok, html = try_login("198.51.100.30", "victim6@example.com")
check("6 misses block", not ok)
sql("UPDATE rate_limits SET window_start = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR)")
ok, _ = try_login("198.51.100.30", "victim6@example.com")
check("after the window passes the block lifts", ok)

print("password-reset throttling")
sql("DELETE FROM rate_limits")
def reset_req(ip, email):
    c = Client(ip); s, _, h = c.post("/forgot.php", {"email": email}, "/forgot.php")
    return s, c.req("/login.php")[1]
before = count(f"SELECT COUNT(*) FROM password_resets WHERE user_id={VIC}")
msgs = []
for i in range(5):
    s, html = reset_req("198.51.100.40", "victim6@example.com"); msgs.append(re.search(r'class="flash[^"]*">([^<]*)<', html).group(1) if 'class="flash' in html else "")
made = count(f"SELECT COUNT(*) FROM password_resets WHERE user_id={VIC}") - before
check("only the first 3 requests for one email in an hour create a reset", made == 3, f"made {made}")
check("every request got the identical answer", len(set(msgs)) == 1 and msgs[0] != "", str(set(msgs)))
s, html = reset_req("198.51.100.41", "nobody-here@example.com")
m = re.search(r'class="flash[^"]*">([^<]*)<', html)
check("an unknown email gets that same answer too", m is not None and m.group(1) == msgs[0])
for i in range(10): reset_req("198.51.100.42", f"x{i}@example.com")
before = count(f"SELECT COUNT(*) FROM password_resets WHERE user_id={OTH}")
reset_req("198.51.100.42", "other6@example.com")
check("one address asking for many accounts is capped too", count(f"SELECT COUNT(*) FROM password_resets WHERE user_id={OTH}") == before)
before = count(f"SELECT COUNT(*) FROM password_resets WHERE user_id={OTH}")
reset_req(None, "other6@example.com")
check("a request from the server itself is not capped", count(f"SELECT COUNT(*) FROM password_resets WHERE user_id={OTH}") == before + 1)

print("sign-up throttling")
code = "ab" * 16
sql(f"INSERT INTO invites (league_id,code,max_uses) VALUES ({LT},'{code}',50)")
last = ""
for i in range(13):
    c = Client("198.51.100.50"); c.post("/signup.php", {"code": code, "name": "X", "email": "not-an-email", "password": "x", "password_confirm": "x"}, f"/signup.php?code={code}")
    last = c.req(f"/signup.php?code={code}")[1]
check("the 13th sign-up attempt from one address in an hour is refused", "Too many sign-up attempts" in last)
c = Client("198.51.100.51"); c.post("/signup.php", {"code": code, "name": "X", "email": "not-an-email", "password": "x", "password_confirm": "x"}, f"/signup.php?code={code}")
check("another address can still try", "Too many sign-up" not in c.req(f"/signup.php?code={code}")[1])
check("the invite was not used up by refused attempts", count(f"SELECT used_count FROM invites WHERE code='{code}'") == 0)

print("password re-checks (change password, download, delete)")
sql("DELETE FROM rate_limits")
rc = login("victim6@example.com", "198.51.100.60")
h0 = sql(f"SELECT password_hash FROM users WHERE id={VIC}")
for i in range(8): rc.post("/profile.php", {"action": "password", "current_password": "nope", "password": "newpass1234", "password_confirm": "newpass1234"})
rc.post("/profile.php", {"action": "password", "current_password": "testpass123", "password": "newpass1234", "password_confirm": "newpass1234"})
page = rc.req("/profile.php")[1]
check("after 8 wrong entries the right current password is refused for a while", "Too many wrong passwords" in page and sql(f"SELECT password_hash FROM users WHERE id={VIC}") == h0)
sql("DELETE FROM rate_limits")
rc.post("/profile.php", {"action": "password", "current_password": "testpass123", "password": "newpass1234", "password_confirm": "newpass1234"})
check("once clear, changing the password works", sql(f"SELECT password_hash FROM users WHERE id={VIC}") != h0)
sql(f"UPDATE users SET password_hash='{pw}' WHERE id={VIC}")

# =========================================================== privacy notice
print("privacy notice")
anon = Client()
s, html, _ = anon.req("/privacy.php")
check("the notice is public", s == 200 and "Privacy notice" in html and not BAD.search(html))
check("it says what is kept and the Former member rule", all(t in html for t in ("Your picks", "Former member", "one-way", "United States")))
check("signed-out visitors see no admin box", "Only you can see this box" not in html)
check("with no contact set it points to the league admin", "your league admin" in html)
check("the sign-in page links to it", "/privacy.php" in anon.req("/login.php")[1])
check("sign-up form links to it", "/privacy.php" in anon.req(f"/signup.php?code={code}")[1])
plat = login("admin@example.com")
check("the platform admin sees the to-do box", "Only you can see this box" in plat.req("/privacy.php")[1])
check("the member's page links to it too", "/privacy.php" in plat.req("/profile.php")[1])

print("privacy & retention settings")
s, html, _ = plat.req("/admin/privacy.php")
check("platform admin can open it", s == 200 and "Prior seasons to keep" in html and not BAD.search(html))
plat.post("/admin/privacy.php", {"privacy_contact": "not-an-email", "privacy_reviewed_on": "", "retention_prior_seasons": "1"}, "/admin/privacy.php")
check("a bad contact address is refused", count("SELECT COUNT(*) FROM settings WHERE scope_type='platform' AND name='privacy_contact' AND value<>''") == 0)
plat.post("/admin/privacy.php", {"privacy_contact": "privacy@example.com", "privacy_reviewed_on": "2027-13-45", "retention_prior_seasons": "1"}, "/admin/privacy.php")
check("a bad review date is refused", count("SELECT COUNT(*) FROM settings WHERE scope_type='platform' AND name='privacy_reviewed_on' AND value<>''") == 0)
plat.post("/admin/privacy.php", {"privacy_contact": "privacy@example.com", "privacy_reviewed_on": "", "retention_prior_seasons": "11"}, "/admin/privacy.php")
check("11 prior seasons is refused", count("SELECT COUNT(*) FROM settings WHERE scope_type='platform' AND name='privacy_contact' AND value<>''") == 0)
plat.post("/admin/privacy.php", {"privacy_contact": "privacy@example.com", "privacy_reviewed_on": "", "retention_prior_seasons": "1"}, "/admin/privacy.php")
check("good values are saved", sql("SELECT value FROM settings WHERE scope_type='platform' AND name='privacy_contact'") == "privacy@example.com")
check("trimming stays off unless ticked", sql("SELECT value FROM settings WHERE scope_type='platform' AND name='retention_enabled'") == "0")
check("the change is in the audit log", count("SELECT COUNT(*) FROM audit_log WHERE action='privacy.settings'") >= 1)
s, html, _ = anon.req("/privacy.php")
check("the notice now shows the contact", "privacy@example.com" in html and "mailto:" in html)
check("with trimming off the notice does not promise a window", "kept for as long as your account exists" in html)
KA = mk("ka6@example.com", "Club Admin Six"); LA = mk("la6@example.com", "League Admin Six")
role(KA, "club", KT); role(LA, "league", LT)
for who, ip in (("ka6@example.com", None), ("la6@example.com", None), ("victim6@example.com", None)):
    c = login(who)
    check(f"{who.split('@')[0]} cannot open privacy settings or the system check",
          c.req("/admin/privacy.php")[0] in (302, 403) and c.req("/admin/system.php")[0] in (302, 403))
c = login("ka6@example.com"); c.post("/admin/privacy.php", {"privacy_contact": "evil@example.com", "retention_prior_seasons": "9", "retention_enabled": "1"}, "/admin/index.php")
check("and cannot change them", sql("SELECT value FROM settings WHERE scope_type='platform' AND name='privacy_contact'") == "privacy@example.com")

# =========================================================== data export
print("download my data")
KE = club("Export Club", "export"); LE1 = league(KE, "Export One", "e1"); LE2 = league(KT, "Throttle Two", "t2")
EX = mk("export6@example.com", "Exa Port"); EO = mk("exother6@example.com", "Someone Else")
member(EX, LE1); member(EX, LE2); member(EO, LE1)
sE1 = season(LE1, "Winter", "2026-01-01 00:00:00", active=1, users=[EX, EO])
sE2 = season(LE2, "Spring", "2026-02-01 00:00:00", active=1, users=[EX])
sql(f"INSERT INTO seasons (league_id,name,is_active,closed_at,created_at) VALUES ({LE1},'Old',0,NOW(),'2025-01-01 00:00:00')")
sOld = int(sql(f"SELECT id FROM seasons WHERE league_id={LE1} AND name='Old'"))
sql(f"INSERT INTO season_results (season_id,user_id,member_name,position,rank_no,correct,weeks_counted,perfect_weeks,medal) VALUES ({sOld},{EX},'Exa Port',1,1,7,8,1,1),({sOld},{EO},'Someone Else',2,2,5,8,0,0)")
ex = login("export6@example.com")
s, html, _ = ex.req("/profile.php")
check("My account has a download and a delete section", "Download my data" in html and "Delete my account" in html and not BAD.search(html))
ex.post("/export_me.php", {"current_password": "wrong"})
s, body, h = ex.req("/export_me.php")
check("a GET never returns data", s == 302)
s, body, h = ex.post("/export_me.php", {"current_password": "wrong"})
check("a wrong password returns no data", s == 302 and "exa-port" not in body.lower() and not body.startswith("{"))
s, body, h = ex.post("/export_me.php", {"current_password": "testpass123"})
check("the right password returns a JSON download", s == 200 and "application/json" in (h.get("Content-Type") or "") and "attachment" in (h.get("Content-Disposition") or ""))
check("it is not cacheable", "no-store" in (h.get("Cache-Control") or ""))
d = json.loads(body)
check("it holds the account details", d["account"]["email"] == "export6@example.com" and d["account"]["name"] == "Exa Port")
check("it lists both leagues across two clubs", sorted(x["league"] for x in d["leagues"]) == ["Export One", "Throttle Two"])
check("it holds all of their picks and only theirs", len(d["picks"]) == 2 and count(f"SELECT COUNT(*) FROM picks WHERE user_id={EX}") == 2)
check("each pick names the game and the choice", all(p["your_pick"] and " vs " in p["game"] for p in d["picks"]))
check("it holds their saved season result", len(d["season_results"]) == 1 and d["season_results"][0]["correct_picks"] == 7)
check("times are ISO UTC", d["account"]["created_at"].endswith("Z") and "T" in d["account"]["created_at"])
check("nothing of anyone else is in it", "exother6" not in body and "Someone Else" not in body)
check("no password hash is in it", pw not in body and "$2y$" not in body and "$argon" not in body)
check("the download was recorded", count("SELECT COUNT(*) FROM audit_log WHERE action='account.export'") >= 1)
s, body, h = Client().req("/export_me.php")
check("signed-out visitors get nothing", s == 302 and "Location" in h and "login" in h["Location"])
other = login("exother6@example.com"); s, body, h = other.post("/export_me.php", {"current_password": "testpass123"})
check("another member's export holds only their own picks", len(json.loads(body)["picks"]) == 1)

# =========================================================== account deletion
print("delete my account")
KD = club("Delete Club", "delete"); LD = league(KD, "Delete L", "dl")
DEL = mk("delete6@example.com", "Dee Delete"); PAL = mk("pal6@example.com", "Pal Remains"); member(DEL, LD); member(PAL, LD)
ADM = mk("adm6@example.com", "Delete Admin"); role(ADM, "league", LD)
sD = season(LD, "Done", "2025-06-01 00:00:00", closed=1, saved=1, users=[DEL, PAL])
season(LD, "Now", "2026-06-01 00:00:00", active=1, users=[DEL])
sql(f"INSERT INTO club_admin_invites (club_id,email,token_hash,expires_at) VALUES ({KD},'delete6@example.com',REPEAT('a',64),DATE_ADD(NOW(),INTERVAL 5 DAY))")
adm = login("adm6@example.com")
adm.post("/admin/users.php", {"action": "remove", "user_id": DEL}, "/admin/users.php")      # writes an audit row with the name in it
sql(f"UPDATE league_members SET status='active' WHERE user_id={DEL}")
check("an audit row about them carries their name beforehand", count(f"SELECT COUNT(*) FROM audit_log WHERE target_type='user' AND target_id={DEL} AND details LIKE '%Dee Delete%'") >= 1)
sql(f"INSERT INTO audit_log (actor_user_id,actor_name,action,scope_type,scope_id) VALUES ({DEL},'Dee Delete','test.action','league',{LD})")
dl = login("delete6@example.com")
dl.post("/profile.php", {"action": "delete_account", "current_password": "wrong", "confirm_word": "DELETE"})
check("a wrong password does not delete", count(f"SELECT COUNT(*) FROM users WHERE id={DEL}") == 1)
dl.post("/profile.php", {"action": "delete_account", "current_password": "testpass123", "confirm_word": "delete"})
check("the wrong confirmation word does not delete", count(f"SELECT COUNT(*) FROM users WHERE id={DEL}") == 1)
dl.post("/profile.php", {"action": "delete_account", "current_password": "testpass123", "confirm_word": ""})
check("no confirmation does not delete", count(f"SELECT COUNT(*) FROM users WHERE id={DEL}") == 1)
s, body, h = dl.post("/profile.php", {"action": "delete_account", "current_password": "testpass123", "confirm_word": "DELETE"})
check("the right password and DELETE removes the account and signs out", s == 302 and "deleted=1" in (h.get("Location") or "") and count(f"SELECT COUNT(*) FROM users WHERE id={DEL}") == 0)
check("the sign-in page says it is done", "Your account has been deleted" in dl.req("/login.php?deleted=1")[1])
check("the old session no longer works", dl.req("/index.php")[0] == 302)
check("they cannot sign in again", not try_login("198.51.101.250", "delete6@example.com")[0])
check("their picks are gone", count(f"SELECT COUNT(*) FROM picks WHERE user_id={DEL}") == 0)
check("their memberships are gone", count(f"SELECT COUNT(*) FROM league_members WHERE user_id={DEL}") == 0)
check("the saved result row stays, now unnamed", count(f"SELECT COUNT(*) FROM season_results WHERE season_id={sD} AND user_id IS NULL AND member_name='Former member' AND correct=1") == 1)
check("their name is nowhere in saved results", count("SELECT COUNT(*) FROM season_results WHERE member_name LIKE '%Dee Delete%'") == 0)
check("their name is gone from the audit log, as actor", count("SELECT COUNT(*) FROM audit_log WHERE actor_name='Dee Delete'") == 0)
check("their name is gone from entries about them", count("SELECT COUNT(*) FROM audit_log WHERE details LIKE '%Dee Delete%'") == 0)
check("the log still shows what happened", count(f"SELECT COUNT(*) FROM audit_log WHERE action='member.remove' AND target_id={DEL}") == 1 and count("SELECT COUNT(*) FROM audit_log WHERE action='account.delete_self'") == 1)
check("a pending club-admin invitation to their email was removed", count("SELECT COUNT(*) FROM club_admin_invites WHERE email='delete6@example.com'") == 0)
pal = login("pal6@example.com")
lb = pal.req(f"/leaderboard.php?season={sD}")[1]
check("the closed season's leaderboard shows Former member and no name", "Former member" in lb and "Dee Delete" not in lb and "Pal Remains" in lb, "" if "Former member" in lb else lb[:300])
check("the other member's rank did not move", count(f"SELECT rank_no FROM season_results WHERE season_id={sD} AND member_name='Pal Remains'") == 2)

print("admins hold their role until it is handed over")
for email in ("adm6@example.com", "ka6@example.com", "admin@example.com"):
    c = login(email)
    s, html, _ = c.req("/profile.php")
    check(f"{email.split('@')[0]}: no delete form while holding a role", "You cannot delete your account yet" in html and 'name="confirm_word"' not in html)
    c.post("/profile.php", {"action": "delete_account", "current_password": "testpass123", "confirm_word": "DELETE"})
    check(f"{email.split('@')[0]}: a forced request does not delete", count(f"SELECT COUNT(*) FROM users WHERE email='{email}'") == 1)

print("an admin deleting a member scrubs the same way")
GONE = mk("gone6@example.com", "Gone Person"); member(GONE, LD)
sql(f"INSERT INTO season_results (season_id,user_id,member_name,position,rank_no,correct,weeks_counted,perfect_weeks,medal) VALUES ({sD},{GONE},'Gone Person',3,3,0,1,0,0)")
adm.post("/admin/users.php", {"action": "delete", "user_id": GONE}, "/admin/users.php")
check("the account is deleted", count(f"SELECT COUNT(*) FROM users WHERE id={GONE}") == 0)
check("their name is gone from results and the log", count("SELECT COUNT(*) FROM season_results WHERE member_name='Gone Person'") == 0 and count("SELECT COUNT(*) FROM audit_log WHERE details LIKE '%Gone Person%' OR actor_name='Gone Person'") == 0)
check("the deletion is logged without the name", count(f"SELECT COUNT(*) FROM audit_log WHERE action='account.delete' AND target_id={GONE}") == 1)

# =========================================================== retention
print("retention: what is trimmed")
KR = club("Retain Club", "retain"); LR = league(KR, "Retain L", "rl")
R1 = mk("r1@example.com", "Ret One"); R2 = mk("r2@example.com", "Ret Two"); member(R1, LR); member(R2, LR)
s1 = season(LR, "S1 oldest", "2023-01-01 00:00:00", closed=1, saved=1, users=[R1, R2])
s2 = season(LR, "S2 old", "2024-01-01 00:00:00", closed=1, saved=1, users=[R1, R2])
s3 = season(LR, "S3 previous", "2025-01-01 00:00:00", closed=1, saved=1, users=[R1, R2])
s4 = season(LR, "S4 current", "2026-01-01 00:00:00", active=1, users=[R1, R2])
KR2 = club("Retain Two", "retain2"); LR2 = league(KR2, "Retain L2", "rl2")
# an old season that was never closed, one closed without saved results, and an active season that is the oldest
u1 = season(LR2, "U1 never closed", "2023-01-01 00:00:00", users=[R1])
u2 = season(LR2, "U2 closed no results", "2023-06-01 00:00:00", closed=1, saved=0, users=[R1])
u3 = season(LR2, "U3 previous", "2024-06-01 00:00:00", closed=1, saved=1, users=[R1])
u4 = season(LR2, "U4 current", "2025-06-01 00:00:00", active=1, users=[R1])
KR3 = club("Retain Three", "retain3"); LR3 = league(KR3, "Retain L3", "rl3")
a1 = season(LR3, "A1 active but oldest", "2020-01-01 00:00:00", active=1, users=[R1])
a2 = season(LR3, "A2 newer closed", "2024-01-01 00:00:00", closed=1, saved=1, users=[R1])
a3 = season(LR3, "A3 newest closed", "2025-01-01 00:00:00", closed=1, saved=1, users=[R1])
sql("INSERT INTO password_resets (user_id,token_hash,expires_at,used_at) VALUES (%d,REPEAT('b',64),DATE_SUB(NOW(),INTERVAL 40 DAY),DATE_SUB(NOW(),INTERVAL 41 DAY))" % R1)
sql("INSERT INTO password_resets (user_id,token_hash,expires_at) VALUES (%d,REPEAT('c',64),DATE_ADD(NOW(),INTERVAL 1 DAY))" % R1)
sql("INSERT INTO rate_limits (bucket,key_hash,window_start,hits) VALUES ('old',REPEAT('d',64),DATE_SUB(UTC_TIMESTAMP(),INTERVAL 3 DAY),1)")
sql("DELETE FROM settings WHERE scope_type='platform' AND name IN ('retention_enabled','retention_prior_seasons','retention_last_run')")
before = {k: picks_of(k) for k in (s1, s2, s3, s4, u1, u2, u3, u4, a1, a2, a3)}

rc_, out = retention()
check("a dry run says what it would do", rc_ == 0 and "would trim" in out and "S1 oldest" in out and "S2 old" in out and "Dry run: nothing changed" in out, out)
check("the keep window is stated (current + 1 prior)", "current season plus 1 prior season." in out)
check("current and previous seasons are not listed", "S3 previous" not in out and "S4 current" not in out)
check("a dry run deletes nothing", all(picks_of(k) == v for k, v in before.items()))
check("an unclosed old season is reported, not touched", "U1 never closed" in out and "not closed" in out)
check("a closed season with no saved results is reported, not touched", "U2 closed no results" in out and "no saved final leaderboard" in out)
check("the active season is never listed even when it is the oldest", "A1 active but oldest" not in out)

rc_, out = retention("--apply")
check("with trimming switched off, --apply deletes no picks", rc_ == 0 and all(picks_of(k) == v for k, v in before.items()) and "switched off" in out, out)
check("it still sweeps old reset links and counters", count(f"SELECT COUNT(*) FROM password_resets WHERE token_hash=REPEAT('b',64)") == 0 and count("SELECT COUNT(*) FROM rate_limits WHERE bucket='old'") == 0)
check("it leaves a live reset link alone", count("SELECT COUNT(*) FROM password_resets WHERE token_hash=REPEAT('c',64)") == 1)
check("it records that it ran", sql("SELECT COUNT(*) FROM settings WHERE scope_type='platform' AND name='retention_last_run'") == "1")

sql("REPLACE INTO settings (scope_type,scope_id,name,value) VALUES ('platform',0,'retention_enabled','1')")
rc_, out = retention("--apply")
check("switched on, the two oldest closed seasons lose their picks", picks_of(s1) == 0 and picks_of(s2) == 0, out)
check("the previous and current seasons keep theirs", picks_of(s3) == before[s3] and picks_of(s4) == before[s4])
check("the oldest league's other seasons: only the closed saved one went", picks_of(u3) == before[u3] and picks_of(u1) == before[u1] and picks_of(u2) == before[u2] and picks_of(u4) == before[u4])
check("third league: nothing trimmed (the active season is exempt, two newer ones are in the window)", all(picks_of(k) == before[k] for k in (a1, a2, a3)))
check("trimmed seasons are marked", count(f"SELECT COUNT(*) FROM seasons WHERE id IN ({s1},{s2}) AND picks_trimmed_at IS NOT NULL") == 2 and count(f"SELECT COUNT(*) FROM seasons WHERE id IN ({s3},{s4}) AND picks_trimmed_at IS NOT NULL") == 0)
check("saved results survive the trim", count(f"SELECT COUNT(*) FROM season_results WHERE season_id IN ({s1},{s2})") == 4)
check("the audit log shows each trim, with a count", count("SELECT COUNT(*) FROM audit_log WHERE action='season.trim' AND details LIKE '%picks_deleted%'") == 2 and count("SELECT COUNT(*) FROM audit_log WHERE action='season.trim' AND actor_name='system'") == 2)
check("the last-run note says what happened", "trimmed 2 season(s), 4 pick(s)" in sql("SELECT value FROM settings WHERE scope_type='platform' AND name='retention_last_summary'"))
rc_, out = retention("--apply")
check("running again finds nothing to do", "nothing to trim" in out and picks_of(s3) == before[s3])

print("retention: what members and admins see afterwards")
r1 = login("r1@example.com")
res = r1.req(f"/results.php?season={s1}")[1]
check("the results page for a trimmed season explains, and shows no 'Your pick'", "pick detail for this season has been removed" in res and "Your pick:" not in res and not BAD.search(res))
lb = r1.req(f"/leaderboard.php?season={s1}")[1]
check("its leaderboard is intact from the saved results", "Ret One" in lb and "Ret Two" in lb and not BAD.search(lb))
check("a kept season still shows picks", "Your pick:" in r1.req(f"/results.php?season={s3}")[1])
kr_adm = mk("kradm6@example.com", "Retain Admin"); role(kr_adm, "club", KR); kr = login("kradm6@example.com")
page = kr.req("/admin/seasons.php")[1]
check("the Seasons page says the detail was removed and drops the picks download for it", "Weekly pick detail was removed" in page and f"season={s1}&amp;what=picks" not in page and f"season={s3}&amp;what=picks" in page and not BAD.search(page))
kr.post("/admin/seasons.php", {"action": "reopen", "season_id": s1}, "/admin/seasons.php")
check("a trimmed season cannot be reopened (the results could not be rebuilt)", count(f"SELECT COUNT(*) FROM seasons WHERE id={s1} AND closed_at IS NOT NULL") == 1 and count(f"SELECT COUNT(*) FROM season_results WHERE season_id={s1}") == 2)
kr.post("/admin/seasons.php", {"action": "reopen", "season_id": s3}, "/admin/seasons.php")
check("an untrimmed closed season still can be", count(f"SELECT COUNT(*) FROM seasons WHERE id={s3} AND closed_at IS NULL") == 1)
sql(f"UPDATE seasons SET closed_at=NOW() WHERE id={s3}")       # put it back as it was, results included
for i, u in enumerate((R1, R2)):
    sql(f"INSERT INTO season_results (season_id,user_id,member_name,position,rank_no,correct,weeks_counted,perfect_weeks,medal) "
        f"SELECT {s3},id,name,{i+1},{i+1},1,1,1,0 FROM users WHERE id={u}")

print("retention: window and batching")
sql("REPLACE INTO settings (scope_type,scope_id,name,value) VALUES ('platform',0,'retention_prior_seasons','0')")
rc_, out = retention()
check("with 0 prior seasons the previous season becomes eligible", "S3 previous" in out and "current season plus 0 prior seasons." in out)
rc_, out = retention("--apply")
check("and is trimmed", picks_of(s3) == 0 and picks_of(s4) == before[s4])
check("the current season still is not", count(f"SELECT COUNT(*) FROM seasons WHERE id={s4} AND picks_trimmed_at IS NOT NULL") == 0)
# a bigger season, trimmed in small batches
bx = mk("batch6@example.com", "Batch") ; member(bx, LR)
big = season(LR, "Batch season", "2022-01-01 00:00:00", closed=1, saved=1, users=[])
w = int(sql(f"SELECT id FROM weeks WHERE season_id={big}"))                  # the helper made one week, one game (slot 1)
th, ta = (int(x) for x in sql(f"SELECT GROUP_CONCAT(id ORDER BY id) FROM teams WHERE season_id={big}").split(","))
for slot in range(2, 9): sql(f"INSERT INTO games (week_id,slot,home_team_id,away_team_id,status) VALUES ({w},{slot},{th},{ta},'scheduled')")
sql(f"INSERT INTO picks (user_id,game_id,picked_team_id) SELECT {bx},id,{th} FROM games WHERE week_id={w}")
sql(f"INSERT INTO season_results (season_id,user_id,member_name,position,rank_no) VALUES ({big},{bx},'Batch',1,1)")
check("fixture: 8 picks", picks_of(big) == 8)
r = subprocess.run(["php", "-r", f'require "{APP}/src/bootstrap.php"; echo retention_trim_season({big}, 3);'], capture_output=True, text=True)
check("trimming in batches of 3 removes all 8", r.stdout.strip() == "8" and picks_of(big) == 0, r.stdout + r.stderr)

# =========================================================== health, system and onboarding
print("health endpoint")
s, body, h = Client().req("/health.php")
check("health answers 200 ok", s == 200 and json.loads(body) == {"status": "ok"})
check("it sets no cookie and is not cached", "Set-Cookie" not in h and "no-store" in (h.get("Cache-Control") or ""))
check("it reveals nothing else", len(body) < 40)

print("system check")
pc = login("admin@example.com", "203.0.113.77")
s, html, _ = pc.req("/admin/system.php")
check("platform admin can read it", s == 200 and "System check" in html and not BAD.search(html))
check("it shows the migration is in place", "Rate-limit table" in html and "present" in html)
check("it sees the visitor address through the proxy header", "203.0.113.77" in html and "Cloudflare header" in html)
check("it flags a request from the server itself", "not throttled" in login("admin@example.com").req("/admin/system.php")[1])
check("it reports the retention job state", "Nightly retention job" in html)
check("it reports privacy contact and review", "privacy@example.com" in html and "Privacy notice legally reviewed" in html)

print("onboarding checklist")
KC = club("Maple Club", "maple", "America/Toronto"); LC = league(KC, "Maple L", "ml", "America/Toronto")
MA = mk("maple6@example.com", "Maple Admin"); role(MA, "club", KC)
ma = login("maple6@example.com")
s, html, _ = ma.req("/admin/onboarding.php")
check("a club admin sees their club's checklist", s == 200 and "Maple Club" in html and "Onboarding checklist" in html and not BAD.search(html))
check("it reads the data: no season, no members yet", "No active season" in html and "0 members" in html)
check("a Canadian club is blocked until the privacy review is recorded", "DO NOT GO LIVE" in html and "Not ready" in html)
check("they do not see other clubs", "Throttle Club" not in html and ma.req(f"/admin/onboarding.php?club={KT}")[0] == 403)
plat.post("/admin/privacy.php", {"privacy_contact": "privacy@example.com", "privacy_reviewed_on": "2027-01-15", "retention_prior_seasons": "1", "retention_enabled": "1"}, "/admin/privacy.php")
html = ma.req("/admin/onboarding.php")[1]
check("recording the review lifts the block", "DO NOT GO LIVE" not in html and "Reviewed 2027-01-15" in html)
check("the notice shows it was reviewed (no to-do box for others)", "Only you can see this box" not in plat.req("/privacy.php")[1])
mem = mk("maplemem6@example.com", "Maple Member"); member(mem, LC)
season(LC, "Maple Season", "2026-03-01 00:00:00", active=1, users=[mem])
html = ma.req("/admin/onboarding.php")[1]
check("it updates as things get done", "1 member" in html and "No active season" not in html and "Maple Season" in html)
html = plat.req(f"/admin/onboarding.php?club={KC}")[1]
check("the platform admin can look at any club", "Maple Club" in html)
check("a plain member cannot open it", login("maplemem6@example.com").req("/admin/onboarding.php")[0] in (302, 403))
html = plat.req("/admin/index.php")[1]
check("the admin home links to the new pages", all(t in html for t in ("/admin/privacy.php", "/admin/system.php", "/admin/onboarding.php")))
check("a club admin's home links to onboarding but not platform pages", "/admin/onboarding.php" in ma.req("/admin/index.php")[1] and "/admin/system.php" not in ma.req("/admin/index.php")[1])

print("no PHP warnings on the new pages")
bad = [p for p in ("/privacy.php", "/login.php", "/profile.php", "/admin/index.php", "/admin/privacy.php", "/admin/system.php", "/admin/onboarding.php", "/admin/seasons.php", "/admin/audit.php")
       if BAD.search(plat.req(p)[1])]
check("clean", not bad, str(bad))

print(f"\n{PASS} passed, {FAIL} failed")
sys.exit(1 if FAIL else 0)
