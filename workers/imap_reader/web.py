"""Small authenticated HTTP API and browser UI for the standalone IMAP reader.

Run behind HTTPS/reverse-proxy authentication in production. The bearer token is
required for every API route; do not expose this development-grade server directly
on an untrusted network.
"""
from __future__ import annotations

import base64
import json
import os
import threading
from dataclasses import asdict
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlparse

from .reader import ImapConfig, ImapReader


PAGE = r'''<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IMAP reader</title>
<style>body{font:16px system-ui;max-width:1000px;margin:2rem auto;padding:0 1rem;color:#172033}input,button{font:inherit;padding:.65rem;margin:.25rem}table{border-collapse:collapse;width:100%}td,th{padding:.6rem;border-bottom:1px solid #ddd;text-align:left}pre{white-space:pre-wrap;overflow-wrap:anywhere}.muted{color:#64748b}</style>
<h1>IMAP reader</h1><p class="muted">Укажите API-токен. Интерфейс только показывает импортированные письма и запускает чтение.</p>
<label>API token <input id="token" type="password" autocomplete="off"></label><button onclick="loadMessages()">Загрузить</button><button onclick="pollNow()">Прочитать новые письма</button><p id="status" role="status"></p><section id="content"></section>
<script>
const token=document.querySelector('#token'), status=document.querySelector('#status'), content=document.querySelector('#content');
function headers(){return {'Authorization':'Bearer '+token.value,'Content-Type':'application/json'}}
async function api(path,opts={}){const r=await fetch('/api/v1'+path,{...opts,headers:{...headers(),...(opts.headers||{})}});const d=await r.json();if(!r.ok)throw Error(d.error||r.status);return d}
async function loadMessages(){try{const d=await api('/messages');status.textContent=d.count+' писем';content.innerHTML='<table><thead><tr><th>Дата</th><th>Отправитель</th><th>Тема</th><th>Вложения</th></tr></thead><tbody>'+d.items.map(x=>`<tr><td>${esc(x.date)}</td><td>${esc(x.sender_email)}</td><td><a href="#" data-key="${esc(x.key)}">${esc(x.subject||'(без темы)')}</a></td><td>${x.attachments.length}</td></tr>`).join('')+'</tbody></table>';content.querySelectorAll('a[data-key]').forEach(a=>a.onclick=e=>{e.preventDefault();showMessage(a.dataset.key)})}catch(e){status.textContent='Ошибка: '+e.message}}
async function showMessage(key){try{const d=await api('/messages/'+encodeURIComponent(key));content.innerHTML='<button onclick="loadMessages()">← Назад</button><h2>'+esc(d.subject)+'</h2><p>'+esc(d.date)+' · '+esc(d.sender_email)+'</p><pre>'+esc(d.text)+'</pre><h3>Вложения</h3><ul>'+d.attachments.map(a=>'<li>'+esc(a.filename)+' ('+a.size+' bytes, SHA-256 '+esc(a.sha256)+')</li>').join('')+'</ul>'}catch(e){status.textContent='Ошибка: '+e.message}}
async function pollNow(){status.textContent='Читаю почту…';try{const d=await api('/poll',{method:'POST',body:JSON.stringify({limit:20})});status.textContent='Обработано: '+d.processed;loadMessages()}catch(e){status.textContent='Ошибка: '+e.message}}
function esc(s){return String(s||'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]))}
</script></html>'''


class ImapWebServer:
    def __init__(self, host: str, port: int, token: str, output: str, config: ImapConfig):
        if len(token) < 32:
            raise ValueError("IMAP_API_TOKEN must contain at least 32 characters")
        self.token = token.encode()
        self.output = Path(output).resolve()
        self.output.mkdir(parents=True, exist_ok=True)
        self.reader = ImapReader(config, self.output / "checkpoint.sqlite3")
        self.poll_lock = threading.Lock()
        owner = self

        class Handler(BaseHTTPRequestHandler):
            server_version = "ImapReader/1"
            def log_message(self, fmt, *args):
                # Avoid logging request headers, message content, or credentials.
                print("imap-reader http", self.command, self.path.split("?", 1)[0], args[1] if len(args) > 1 else "")
            def send_json(self, status, value):
                body = json.dumps(value, ensure_ascii=False).encode()
                self.send_response(status); self.send_header("Content-Type", "application/json; charset=utf-8")
                self.send_header("Cache-Control", "no-store"); self.send_header("Content-Length", str(len(body))); self.end_headers(); self.wfile.write(body)
            def authorized(self):
                supplied = self.headers.get("Authorization", "")
                expected = b"Bearer " + owner.token
                import hmac
                return hmac.compare_digest(supplied.encode(), expected)
            def do_GET(self):
                path = urlparse(self.path).path
                if path == "/":
                    body = PAGE.encode()
                    self.send_response(200); self.send_header("Content-Type", "text/html; charset=utf-8"); self.send_header("Cache-Control", "no-store"); self.send_header("Content-Length", str(len(body))); self.end_headers(); self.wfile.write(body); return
                if not path.startswith("/api/v1/"):
                    self.send_json(404, {"error":"not_found"}); return
                if not self.authorized():
                    self.send_json(401, {"error":"unauthorized"}); return
                if path == "/api/v1/health":
                    self.send_json(200, {"ok": True, "service":"imap-reader"}); return
                if path == "/api/v1/messages":
                    items=[]
                    for file in sorted(owner.output.glob("*/message.json"), key=lambda p:p.stat().st_mtime, reverse=True)[:100]:
                        try:
                            d=json.loads(file.read_text(encoding="utf-8")); items.append({"key":file.parent.name,"uid":d.get("uid"),"date":d.get("date"),"sender_email":d.get("sender_email"),"subject":d.get("subject"),"attachments":d.get("attachments",[])})
                        except (OSError, ValueError):
                            continue
                    self.send_json(200,{"count":len(items),"items":items}); return
                prefix="/api/v1/messages/"
                if path.startswith(prefix):
                    key=path[len(prefix):]
                    if not re_full_key(key): self.send_json(404,{"error":"not_found"}); return
                    try: d=json.loads((owner.output/key/"message.json").read_text(encoding="utf-8"))
                    except (OSError,ValueError): self.send_json(404,{"error":"not_found"}); return
                    # Never expose the raw EML via this endpoint by default.
                    d.pop("raw_eml_base64",None); self.send_json(200,d); return
                self.send_json(404,{"error":"not_found"})
            def do_POST(self):
                if urlparse(self.path).path != "/api/v1/poll": self.send_json(404,{"error":"not_found"}); return
                if not self.authorized(): self.send_json(401,{"error":"unauthorized"}); return
                try:
                    length=int(self.headers.get("Content-Length","0"))
                    if length > 1024: raise ValueError("request_too_large")
                    data=json.loads(self.rfile.read(length) or b"{}")
                    limit=data.get("limit",20)
                    if isinstance(limit,bool) or not isinstance(limit,int) or not 1<=limit<=100: raise ValueError("invalid_limit")
                    if not owner.poll_lock.acquire(blocking=False): self.send_json(409,{"error":"poll_in_progress"}); return
                    try:
                        processed=owner.reader.poll(lambda m: archive(owner.output,m),limit=limit)
                    finally: owner.poll_lock.release()
                    self.send_json(200,{"processed":processed})
                except (ValueError, json.JSONDecodeError) as e: self.send_json(400,{"error":str(e)})
                except Exception as e:
                    # Keep exception details out of public responses; service logs only class.
                    print("imap-reader poll error",type(e).__name__); self.send_json(503,{"error":"poll_failed"})
        import re
        self.server = ThreadingHTTPServer((host, port), Handler)

    def serve_forever(self):
        self.server.serve_forever()


def re_full_key(value: str) -> bool:
    import re
    return bool(re.fullmatch(r"[a-f0-9]{64}", value))


def archive(output: Path, message) -> None:
    """Persist a normalized message before the reader commits its checkpoint."""
    import tempfile
    target=output/message.idempotency_key
    target.mkdir(exist_ok=True)
    attachments=[]
    for i,a in enumerate(message.attachments):
        filename=f"attachment-{i:02d}"
        temp=target/(filename+".tmp"); temp.write_bytes(a.content); temp.replace(target/filename)
        attachments.append({"filename":a.filename,"content_type":a.content_type,"size":a.size,"sha256":a.sha256,"stored_as":filename})
    item={"mailbox":message.mailbox,"uidvalidity":message.uidvalidity,"uid":message.uid,"message_id":message.message_id,"date":message.date,"sender_name":message.sender_name,"sender_email":message.sender_email,"to":message.to,"subject":message.subject,"text":message.text,"attachments":attachments,"raw_eml_base64":base64.b64encode(message.raw).decode("ascii")}
    temp=target/"message.json.tmp"; temp.write_text(json.dumps(item,ensure_ascii=False,indent=2),encoding="utf-8"); temp.replace(target/"message.json")


def main():
    config=ImapConfig(host=os.environ["IMAP_HOST"],username=os.environ["IMAP_USER"],password_env=os.environ.get("IMAP_PASSWORD_ENV","IMAP_PASSWORD"),folder=os.environ.get("IMAP_FOLDER","INBOX"),port=int(os.environ.get("IMAP_PORT","993")))
    server=ImapWebServer(os.environ.get("IMAP_WEB_HOST","127.0.0.1"),int(os.environ.get("IMAP_WEB_PORT","8765")),os.environ["IMAP_API_TOKEN"],os.environ.get("IMAP_OUTPUT","imap-output"),config)
    print(f"IMAP reader UI/API listening on {server.server.server_address[0]}:{server.server.server_address[1]}")
    server.serve_forever()


if __name__ == "__main__": main()
