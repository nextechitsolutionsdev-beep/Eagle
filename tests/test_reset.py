# API test for admin email recovery. Run against a throwaway local DB + fake SMTP only.
import json, re, sys, time, urllib.request, subprocess, os

BASE = "http://127.0.0.1:5511/api.php?a="
MAILS = sys.argv[1]
ok = fail = 0

def call(a, body=None, tok=None, ip=None):
    h = {"Content-Type": "application/json"}
    if tok: h["X-Eagle-Token"] = tok
    if ip: h["X-Forwarded-For"] = ip  # php -S sees 127.0.0.1 (private) so the API trusts this
    req = urllib.request.Request(BASE + a, data=json.dumps(body or {}).encode(), headers=h, method="POST")
    try:
        with urllib.request.urlopen(req) as r: return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e: return e.code, json.loads(e.read() or b"{}")

def check(name, cond, extra=""):
    global ok, fail
    if cond: ok += 1; print("PASS", name)
    else: fail += 1; print("FAIL", name, extra)

def mails():
    if not os.path.exists(MAILS): return []
    return [json.loads(l) for l in open(MAILS, encoding="utf-8")]

def last_code():
    m = mails()[-1]; return re.search(r"\b(\d{6})\b", m["body"]).group(1), m

PW1, PW2, PW3 = "OwnerPw1!", "NewPw22!", "CliPw333"
s, r = call("setup", {"name": "المالك", "username": "owner", "password": PW1}); tok = r["data"]["token"]
check("setup owner", s == 200)
s, r = call("me", tok=tok); check("me has email null", s == 200 and r["data"]["email"] is None, r)

# forgot before an email is linked: same reply, no mail
n0 = len(mails())
s, r = call("forgot", {"login": "owner"}, ip="10.0.0.1"); check("forgot w/o email → ok, no mail", s == 200 and len(mails()) == n0, r)

# link email
s, r = call("email_start", {"email": "Owner@Example.com", "password": "wrong"}, tok=tok); check("email_start wrong pw", s == 403 and r["error"] == "wrong_password", r)
s, r = call("email_start", {"email": "not-an-email", "password": PW1}, tok=tok); check("email_start bad email", r.get("error") == "bad_email", r)
s, r = call("email_start", {"email": "Owner@Example.com", "password": PW1}, tok=tok); check("email_start sends", s == 200 and r["data"] == "sent", r)
code, m = last_code(); check("confirm mail to right address", "owner@example.com" in m["rcpt"] and "تأكيد" in m["subject"], m)
check("smtp auth used", m["auth_user"] == "sender@example.com", m)
s, r = call("email_start", {"email": "owner@example.com", "password": PW1}, tok=tok); check("email_start too soon", r.get("error") == "too_soon", r)
s, r = call("email_confirm", {"code": "000000" if code != "000000" else "111111"}, tok=tok); check("email_confirm wrong code", r.get("error") == "bad_code", r)
s, r = call("email_confirm", {"code": code}, tok=tok); check("email_confirm ok", s == 200 and r["data"] == "owner@example.com", r)
s, r = call("me", tok=tok); check("me shows email", r["data"]["email"] == "owner@example.com", r)

# a normal user can't use recovery / email endpoints
s, r = call("user_create", {"name": "عامل", "username": "worker", "password": "Worker11", "pages": ["cutting"]}, tok=tok)
s, r = call("login", {"username": "worker", "password": "Worker11"}); wtok = r["data"]["token"]
s, r = call("email_start", {"email": "w@example.com", "password": "Worker11"}, tok=wtok); check("non-admin email_start forbidden", s == 403, r)
n0 = len(mails()); s, r = call("forgot", {"login": "worker"}, ip="10.0.0.2"); check("forgot for non-admin → ok, no mail", s == 200 and len(mails()) == n0, r)

# forgot flow (by email address, upper case)
n0 = len(mails()); s, r = call("forgot", {"login": "OWNER@example.com"}, ip="10.0.0.3"); check("forgot sends mail", s == 200 and len(mails()) == n0 + 1, r)
code, m = last_code(); check("reset mail subject", "تغيير الباسورد" in m["subject"], m)
n1 = len(mails()); s, r = call("forgot", {"login": "owner"}, ip="10.0.0.3"); check("resend within 60s: no new mail", s == 200 and len(mails()) == n1, r)
bad = "000000" if code != "000000" else "111111"
s, r = call("forgot_reset", {"login": "owner", "code": bad, "password": PW2}, ip="10.0.0.4"); check("forgot_reset wrong code", r.get("error") == "bad_code", r)
s, r = call("forgot_reset", {"login": "owner", "code": code, "password": "123"}, ip="10.0.0.4"); check("forgot_reset short pw", r.get("error") == "short_password", r)
s, r = call("forgot_reset", {"login": "owner", "code": code, "password": PW2}, ip="10.0.0.4"); check("forgot_reset ok", s == 200 and "token" in r["data"], r)
ntok = r["data"]["token"]
s, r = call("me", tok=tok); check("old session signed out", s == 401, r)
s, r = call("me", tok=ntok); check("new session works", s == 200, r)
s, r = call("forgot_reset", {"login": "owner", "code": code, "password": "Again123"}, ip="10.0.0.4"); check("code can't be reused", r.get("error") == "bad_code", r)
s, r = call("login", {"username": "owner", "password": PW1}, ip="10.0.0.5"); check("old password rejected", s == 401, r)
s, r = call("login", {"username": "owner", "password": PW2}, ip="10.0.0.5"); check("new password works", s == 200, r)

# brute force: code dies after 5 wrong tries even with the right code
call("forgot", {"login": "owner"}, ip="10.0.0.6")
time.sleep(61)  # wait out the 60s resend guard from the previous code
n0 = len(mails()); call("forgot", {"login": "owner"}, ip="10.0.0.6"); check("new code after 60s", len(mails()) == n0 + 1)
code, _ = last_code()
for i in range(5): call("forgot_reset", {"login": "owner", "code": bad, "password": "Brute111"}, ip="10.0.0.%d" % (20 + i))
s, r = call("forgot_reset", {"login": "owner", "code": code, "password": "Brute111"}, ip="10.0.0.30"); check("code dead after 5 wrong tries", r.get("error") == "bad_code", r)

# per-IP lock on sends: 5 per 15 min
codes = [call("forgot", {"login": "nobody"}, ip="10.0.0.40")[0] for _ in range(6)]
check("6th forgot from same IP locked", codes[:5] == [200] * 5 and codes[5] == 429, codes)

# remove email
s, r = call("email_start", {"email": "", "password": PW2}, tok=ntok); check("remove email", r.get("data") == "removed", r)
n0 = len(mails()); s, r = call("forgot", {"login": "owner"}, ip="10.0.0.50"); check("forgot after removal: no mail", len(mails()) == n0, r)

# CLI last-resort reset
env = dict(os.environ)
php, ini = env["PHP"], env["INI"]
out = subprocess.run([php, "-c", ini, "api.php", "reset-password", "owner", PW3], capture_output=True, text=True, cwd=env["APPDIR"])
check("cli reset-password", out.returncode == 0 and "ok" in out.stdout, out.stdout + out.stderr)
s, r = call("login", {"username": "owner", "password": PW3}, ip="10.0.0.60"); check("login with cli password", s == 200, r)

print(f"\n{ok} passed, {fail} failed"); sys.exit(1 if fail else 0)
