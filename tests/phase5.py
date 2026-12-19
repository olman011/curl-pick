"""Phase 5 tests: logos, brand colours, themes at three levels. Run through tests/run.sh."""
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

import struct, zlib, uuid
APP = os.environ.get("TEST_APP", "")

def png(w=120, h=60, color=(180, 30, 40), text=None, pad=0):
    raw = b"".join(b"\x00" + bytes(color) * w for _ in range(h))
    def chunk(t, d): c = t + d; return struct.pack(">I", len(d)) + c + struct.pack(">I", zlib.crc32(c) & 0xffffffff)
    out = b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", w, h, 8, 2, 0, 0, 0))
    if text: out += chunk(b"tEXt", b"Comment\x00" + text)
    out += chunk(b"IDAT", zlib.compress(raw)) + chunk(b"IEND", b"")
    return out + (b"\x00" * pad)
def gd(kind, w=200, h=100):
    code = f'$i=imagecreatetruecolor({w},{h}); imagefill($i,0,0,imagecolorallocate($i,20,120,60)); image{kind}($i);'
    return subprocess.run(["php", "-r", code], capture_output=True, check=True).stdout

def upload(c, path, field, filename, data, extra=None, token_page="/admin/branding.php"):
    b = "----" + uuid.uuid4().hex
    parts = []
    for k, v in {"_csrf": c.csrf(token_page), **(extra or {})}.items():
        parts.append(f'--{b}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
    parts.append(f'--{b}\r\nContent-Disposition: form-data; name="{field}"; filename="{filename}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + data + b"\r\n")
    parts.append(f"--{b}--\r\n".encode())
    r = urllib.request.Request(BASE + path, data=b"".join(parts), headers={"Content-Type": "multipart/form-data; boundary=" + b})
    try: resp = c.op.open(r, timeout=30)
    except urllib.error.HTTPError as e: resp = e
    return resp.status if hasattr(resp, "status") else resp.code

def lum(h):
    f = lambda v: (v/255)/12.92 if v/255 <= 0.03928 else (((v/255)+0.055)/1.055)**2.4
    r, g, b = (int(h[i:i+2], 16) for i in (1, 3, 5)); return 0.2126*f(r)+0.7152*f(g)+0.0722*f(b)
def contrast(a, b): x, y = lum(a), lum(b); return (max(x, y)+0.05)/(min(x, y)+0.05)

# ---------------------------------------------------------------- fixture
pw = sql("SELECT password_hash FROM users WHERE email='admin@example.com'")
def mk(email, name):
    sql(f"INSERT INTO users (email,name,password_hash) VALUES ('{email}','{name}','{pw}')"); return int(sql(f"SELECT id FROM users WHERE email='{email}'"))
def club(name, slug):
    sql(f"INSERT INTO clubs (name,slug,league_cap) VALUES ('{name}','{slug}',5)"); return int(sql(f"SELECT id FROM clubs WHERE slug='{slug}'"))
def league(c, name, slug):
    sql(f"INSERT INTO leagues (club_id,name,slug) VALUES ({c},'{name}','{slug}')"); return int(sql(f"SELECT id FROM leagues WHERE club_id={c} AND slug='{slug}'"))
def login(email):
    c = Client(); c.login(email); return c
def setting(scope, sid, name):
    return sql(f"SELECT value FROM settings WHERE scope_type='{scope}' AND scope_id={sid} AND name='{name}'")

K1 = club("Paint Club", "paint"); K2 = club("Plain Club", "plain")
LA = league(K1, "Paint A", "a"); LB = league(K1, "Paint B", "b"); LP = league(K2, "Plain P", "p")
PLAT = mk("plat5@example.com", "Plat Five"); KA = mk("ka5@example.com", "Paint Club Admin"); LAA = mk("laa5@example.com", "Paint A Admin")
MA = mk("ma5@example.com", "Member A"); MB = mk("mb5@example.com", "Member B"); MP = mk("mp5@example.com", "Member P"); KP = mk("kp5@example.com", "Plain Club Admin")
for u, l in ((LAA, LA), (MA, LA), (MB, LB), (MP, LP)):
    sql(f"INSERT INTO league_members (user_id,league_id) VALUES ({u},{l})")
sql(f"INSERT INTO admin_roles (user_id,role,scope_id) VALUES ({PLAT},'platform',0),({KA},'club',{K1}),({KP},'club',{K2}),({LAA},'league',{LA})")
sql(f"UPDATE users SET is_admin=1 WHERE id IN ({PLAT},{KA},{KP},{LAA})")
plat, ka, kp, laa, ma, mb, mp = (login(e) for e in ["plat5@example.com", "ka5@example.com", "kp5@example.com", "laa5@example.com", "ma5@example.com", "mb5@example.com", "mp5@example.com"])
theme_of = lambda c, path="/index.php": (re.search(r'<html[^>]*data-theme="([a-z]+)"', c.req(path)[1]) or [None, None])[1]
page = lambda c, path="/index.php": c.req(path)[1]
def navy(c):
    m = re.search(r"<style>:root\{[^}]*--navy:(#[0-9a-f]{6})", page(c)); return m.group(1) if m else None

print("the default look")
check("a club with no branding uses the platform default (Classic)", theme_of(ma) == "classic" and "/assets/rock.svg" in page(ma) and navy(ma) is None)
plat.post("/admin/theme.php", {"action": "platform_theme", "theme": "christmas"})
check("the platform default applies to every club", theme_of(ma) == "christmas" and theme_of(mp) == "christmas")
check("and to the sign-in page", theme_of(Client(), "/login.php") == "christmas")

print("brand colour")
ka.post("/admin/branding.php", {"action": "color", "brand_color": "#ffee00"})
saved = setting("club", K1, "brand_color")
check("a too-light colour is darkened before it is saved", saved != "" and saved != "#ffee00" and contrast(saved, "#ffffff") >= 4.5, saved)
check("the club's pages use the brand palette on the Classic base, beating the platform theme", theme_of(ma) == "classic" and navy(ma) == saved)
check("both leagues of the club get it", navy(mb) == saved)
check("another club is untouched", theme_of(mp) == "christmas" and navy(mp) is None)
check("the header on every page meets 4.5:1", all(contrast(navy(c), "#ffffff") >= 4.5 for c in (ma, mb)))
ka.post("/admin/branding.php", {"action": "color", "brand_color": "#1857a4"})
check("a colour that already passes is saved as asked", setting("club", K1, "brand_color") == "#1857a4")
for evil in ("red", "#12", "#12345g", "#123456;}body{display:none", "url(x)", ""):
    ka.post("/admin/branding.php", {"action": "color", "brand_color": evil})
check("anything that is not #rrggbb is refused", setting("club", K1, "brand_color") == "#1857a4")
html = page(ma)
check("the page carries only a validated colour block, nothing typed by an admin", re.search(r"<style>:root\{(--[a-z-]+:#[0-9a-f]{6};)+\}</style>", html) is not None and "display:none" not in html)
laa.post("/admin/branding.php", {"action": "color", "brand_color": "#000000"})
check("a league admin cannot change the club colour", setting("club", K1, "brand_color") == "#1857a4" and laa.req("/admin/branding.php")[0] == 403)
kp.post("/admin/branding.php?club=" + str(K1), {"action": "color", "brand_color": "#000000"})
check("a club admin cannot touch another club", setting("club", K1, "brand_color") == "#1857a4" and kp.req(f"/admin/branding.php?club={K1}")[0] == 403)
check("a member cannot open the branding page", ma.req("/admin/branding.php")[0] == 403)

print("logo upload")
check("no logo before upload", "/logo.php" not in page(ma))
s = upload(ka, "/admin/branding.php", "logo", "club.png", png(300, 100, text=b"SECRET-METADATA-1234"), {"action": "logo"})
name = setting("club", K1, "logo")
check("a PNG logo is accepted and stored under a random name", re.fullmatch(r"[0-9a-f]{32}\.png", name) is not None, name)
html = page(ma)
check("the header shows the logo instead of the stone", f"/logo.php?c={K1}" in html and 'class="brand-icon"' not in html)
check("members of the other club still see the stone", "/logo.php" not in page(mp))
s, body, h = Client().req(f"/logo.php?c={K1}")
check("logo.php serves a PNG with safe headers", s == 200 and body.encode("latin-1", "replace")[:4] == b"\x89PNG" or (s == 200 and h.get("Content-Type") == "image/png"), (s, h.get("Content-Type")))
check("  with nosniff and a locked-down policy", h.get("X-Content-Type-Options") == "nosniff" and "default-src 'none'" in h.get("Content-Security-Policy", ""))
check("the image was re-encoded: metadata from the upload is gone", "SECRET-METADATA" not in body)
check("another club has no logo to fetch", Client().req(f"/logo.php?c={K2}")[0] == 404 and Client().req("/logo.php?c=abc")[0] == 404 and Client().req("/logo.php?c=0")[0] == 404 and Client().req("/logo.php")[0] == 404)
check("only one file is on disk", not APP or len(os.listdir(os.path.join(APP, "storage", "logos"))) == 1 + (1 if os.path.exists(os.path.join(APP, "storage", "logos", ".gitkeep")) else 0))
jpg = gd("jpeg"); webp = gd("webp")
upload(ka, "/admin/branding.php", "logo", "a.jpg", jpg, {"action": "logo"}); n2 = setting("club", K1, "logo")
check("a JPEG is accepted and replaces the logo", n2 != name and re.fullmatch(r"[0-9a-f]{32}\.png", n2) is not None)
upload(ka, "/admin/branding.php", "logo", "a.webp", webp, {"action": "logo"}); n3 = setting("club", K1, "logo")
check("a WebP is accepted", n3 != n2)
if APP:
    files = [f for f in os.listdir(os.path.join(APP, "storage", "logos")) if f.endswith(".png")]
    check("replaced logos are deleted from disk", files == [n3], files)
big = png(200, 100, pad=1100000)
bad = {
    "an SVG": ("x.svg", b'<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
    "a PHP file renamed .png": ("x.png", b"<?php echo 'owned'; ?>" + b"A" * 100),
    "a PHP file hidden after a real image": ("x.php.png", b"<?php system($_GET['c']); ?>"),
    "a text file": ("x.txt", b"hello world"),
    "a GIF": ("x.gif", b"GIF89a\x40\x00\x40\x00\x00\x00\x00;"),
    "an image over 1 MB": ("big.png", big),
    "an image under 32 pixels": ("tiny.png", png(10, 10)),
    "an image wider than 4000 pixels": ("wide.png", png(4001, 40)),
    "an empty file": ("e.png", b""),
}
for label, (fn, data) in bad.items():
    upload(ka, "/admin/branding.php", "logo", fn, data, {"action": "logo"})
    check(f"{label} is refused and the logo is unchanged", setting("club", K1, "logo") == n3)
laa.req("/admin/branding.php"); upload(laa, "/admin/branding.php", "logo", "x.png", png(), {"action": "logo"}, token_page="/admin/theme.php")
check("a league admin cannot upload a logo", setting("club", K1, "logo") == n3)
upload(kp, "/admin/branding.php?club=%d" % K1, "logo", "x.png", png(), {"action": "logo"}, token_page="/admin/branding.php")
check("a club admin cannot upload for another club", setting("club", K1, "logo") == n3)
upload(plat, "/admin/branding.php?club=%d" % K2, "logo", "p.png", png(200, 80, (10, 90, 30)), {"action": "logo"}, token_page="/admin/branding.php")
check("a platform admin can upload for any club", setting("club", K2, "logo") != "" and f"/logo.php?c={K2}" in page(mp))
plat.post(f"/admin/branding.php?club={K2}", {"action": "logo_remove"})
check("and remove it", setting("club", K2, "logo") == "" and "/logo.php" not in page(mp))
ka.post("/admin/branding.php", {"action": "logo_remove"})
check("removing the logo brings the stone back and deletes the file", setting("club", K1, "logo") == "" and 'class="brand-icon"' in page(ma) and Client().req(f"/logo.php?c={K1}")[0] == 404 and (not APP or not [f for f in os.listdir(os.path.join(APP, "storage", "logos")) if f.endswith(".png")]))

upload(ka, "/admin/branding.php", "logo", "again.png", png(300, 100, (10, 10, 10)), {"action": "logo"})
check("a logo sits on the header colour by default (no white chip)", 'class="brand-logo"' in page(ma) and 'class="brand-logo chip"' not in page(ma))
ka.post("/admin/branding.php", {"action": "logo_chip", "logo_chip": "1"})
check("a club can put it on a white background", 'class="brand-logo chip"' in page(ma))
ka.post("/admin/branding.php", {"action": "logo_chip"})
check("and turn that off again", 'class="brand-logo"' in page(ma))
laa.post("/admin/branding.php", {"action": "logo_chip", "logo_chip": "1"})
check("a league admin cannot change it", 'class="brand-logo"' in page(ma))
ka.post("/admin/branding.php", {"action": "logo_remove"})

print("themes at three levels")
ka.post("/admin/theme.php", {"action": "club_theme", "theme": "hanukkah"})
check("a club theme replaces the brand colour", theme_of(ma) == "hanukkah" and navy(ma) is None and theme_of(mb) == "hanukkah")
check("another club keeps its own look", theme_of(mp) == "christmas")
laa.post("/admin/theme.php", {"action": "league_theme", "theme": "winter"})
check("a league admin cannot choose a theme while the club has not allowed it", setting("league", LA, "theme") == "" and theme_of(ma) == "hanukkah")
check("the page tells them why", "has not allowed" in laa.req("/admin/theme.php")[1])
laa.post("/admin/theme.php", {"action": "club_policy", "league_theme_allowed": "1"})
check("a league admin cannot switch the permission on", setting("club", K1, "league_theme_allowed") == "")
ka.post("/admin/theme.php", {"action": "club_policy", "league_theme_allowed": "1"})
check("a club admin can allow league themes", setting("club", K1, "league_theme_allowed") == "1")
laa.post("/admin/theme.php", {"action": "league_theme", "theme": "winter"})
check("then the league admin's choice applies to their league only", theme_of(ma) == "winter" and theme_of(mb) == "hanukkah")
laa.post("/admin/theme.php", {"action": "league_theme", "theme": "no-such-theme"})
check("an unknown theme is refused", setting("league", LA, "theme") == "winter")
ka.post("/admin/theme.php", {"action": "club_policy"})
check("turning the permission off puts the league back on the club look", theme_of(ma) == "hanukkah" and theme_of(mb) == "hanukkah")
ka.post("/admin/theme.php", {"action": "club_policy", "league_theme_allowed": "1"})
check("(the league's choice was kept, so it returns when allowed again)", theme_of(ma) == "winter")
laa.post("/admin/theme.php", {"action": "league_theme", "theme": ""})
check("choosing 'use the club look' clears the league theme", setting("league", LA, "theme") == "" and theme_of(ma) == "hanukkah")
laa.post("/admin/theme.php", {"action": "club_theme", "theme": "dark"})
check("a league admin cannot set the club theme", setting("club", K1, "theme") == "hanukkah")
kp.post("/admin/theme.php?club=%d" % K1, {"action": "club_theme", "theme": "dark"})
check("nor can another club's admin", setting("club", K1, "theme") == "hanukkah")
ka.post("/admin/theme.php", {"action": "platform_theme", "theme": "dark"})
check("a club admin cannot change the platform default", setting("platform", 0, "theme") == "christmas")

print("the platform limits the themes")
laa.post("/admin/theme.php", {"action": "league_theme", "theme": "winter"})
plat.post("/admin/theme.php", {"action": "offered", "offer[]": ["classic", "dark", "hanukkah"]})
check("the platform admin can limit the themes offered", setting("platform", 0, "themes_offered") == "classic,dark,hanukkah", setting("platform", 0, "themes_offered"))
check("a league theme that is no longer offered stops applying", theme_of(ma) == "hanukkah")
laa.post("/admin/theme.php", {"action": "league_theme", "theme": "christmas"})
check("and cannot be chosen", setting("league", LA, "theme") == "winter")
plat.post("/admin/theme.php", {"action": "offered", "offer[]": ["classic", "dark"]})
check("a club theme that is no longer offered falls back to the brand colour", theme_of(ma) == "classic" and navy(ma) == "#1857a4")
check("Classic is always offered", "classic" in setting("platform", 0, "themes_offered").split(","))
plat.post("/admin/theme.php", {"action": "offered", "offer[]": list(("classic dark thanksgiving hanukkah christmas newyear winter valentines stpatricks easter oktoberfest mardigras").split())})
check("offering everything stores nothing special", setting("platform", 0, "themes_offered") == "" and theme_of(ma) == "winter", (setting("platform", 0, "themes_offered"), theme_of(ma)))
laa.post("/admin/theme.php", {"action": "league_theme", "theme": ""}); ka.post("/admin/theme.php", {"action": "club_theme", "theme": ""})
check("clearing the club theme returns to the brand colour, then the platform default", navy(ma) == "#1857a4")
ka.post("/admin/branding.php", {"action": "color_remove"})
check("with no colour either, the platform default is back", theme_of(ma) == "christmas" and navy(ma) is None)

print("preview")
check("a league admin can preview a theme", "Previewing the Winter theme" in laa.req("/index.php?theme_preview=winter")[1] and theme_of(laa) == "winter")
check("it shows only to them", theme_of(ma) == "christmas")
laa.req("/index.php?theme_preview=off")
check("a plain member cannot preview", "Previewing" not in ma.req("/index.php?theme_preview=winter")[1] and theme_of(ma) == "christmas")
plat.post("/admin/theme.php", {"action": "platform_theme", "theme": "classic"})

print("the audit log")
for act in ("branding.logo", "branding.color", "theme.change", "theme.policy", "theme.offered"):
    check(f"{act} was recorded", count(f"SELECT COUNT(*) FROM audit_log WHERE action='{act}'") >= 1)
check("a colour change records what was asked and what was saved", count("SELECT COUNT(*) FROM audit_log WHERE action='branding.color' AND details LIKE '%#ffee00%' AND details LIKE '%adjusted%'") == 1)

print("deleting a club removes its logo")
upload(kp, "/admin/branding.php", "logo", "k.png", png(), {"action": "logo"}); lf = setting("club", K2, "logo")
check("the other club has a logo", re.fullmatch(r"[0-9a-f]{32}\.png", lf) is not None)
sql(f"UPDATE leagues SET status='archived' WHERE club_id={K2}")
plat.post("/admin/leagues.php", {"action": "club_disable", "club_id": K2})
plat.post("/admin/leagues.php", {"action": "delete_club", "club_id": K2, "confirm_name": "Plain Club"})
check("the club is gone, and so is its logo file and setting", count(f"SELECT COUNT(*) FROM clubs WHERE id={K2}") == 0 and count(f"SELECT COUNT(*) FROM settings WHERE scope_type='club' AND scope_id={K2}") == 0 and (not APP or not os.path.exists(os.path.join(APP, "storage", "logos", lf))))

print(f"\n{PASS} passed, {FAIL} failed")
sys.exit(1 if FAIL else 0)
