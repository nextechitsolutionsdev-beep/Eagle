# Minimal fake SMTP server for local tests: plain TCP on 127.0.0.1:2525, accepts AUTH LOGIN,
# appends each received message (headers + decoded body) as one JSON line to mails.jsonl
import socketserver, base64, json, sys, email
from email import policy

OUT = sys.argv[1]

class H(socketserver.StreamRequestHandler):
    def send(self, s): self.wfile.write((s + "\r\n").encode())
    def handle(self):
        self.send("220 fake ready")
        frm = rcpt = None; auth = []
        while True:
            line = self.rfile.readline()
            if not line: return
            l = line.decode().rstrip("\r\n"); u = l.upper()
            if auth is None or (isinstance(auth, list) and 0 < len(auth) < 3):
                auth.append(l)
                self.send("334 next" if len(auth) < 3 else "235 ok"); continue
            if u.startswith("EHLO"): self.wfile.write(b"250-fake\r\n250 AUTH LOGIN\r\n")
            elif u.startswith("AUTH LOGIN"): auth = ["AUTH"]; self.send("334 VXNlcm5hbWU6")
            elif u.startswith("MAIL FROM"): frm = l; self.send("250 ok")
            elif u.startswith("RCPT TO"): rcpt = l; self.send("250 ok")
            elif u == "DATA":
                self.send("354 go"); data = b""
                while True:
                    d = self.rfile.readline()
                    if d in (b".\r\n", b".\n"): break
                    data += d
                m = email.message_from_bytes(data, policy=policy.default)
                body = m.get_content()
                user = base64.b64decode(auth[1]).decode() if len(auth) > 1 else ""
                with open(OUT, "a", encoding="utf-8") as f:
                    f.write(json.dumps({"from": frm, "rcpt": rcpt, "subject": str(m["subject"]), "to": str(m["to"]), "body": body, "auth_user": user}, ensure_ascii=False) + "\n")
                self.send("250 queued")
            elif u == "QUIT": self.send("221 bye"); return
            else: self.send("250 ok")

socketserver.ThreadingTCPServer.allow_reuse_address = True
with socketserver.ThreadingTCPServer(("127.0.0.1", 2525), H) as s:
    print("fake smtp on 2525", flush=True); s.serve_forever()
