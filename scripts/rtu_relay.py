#!/usr/bin/env python3
"""RTU relay: Digital Reach portal se live data laakar Solar app me push.

Live hosting (cPanel) outbound port 82 band hai, isliye ye script GitHub
Actions par har 5 minute chalti hai. Credentials sirf GitHub Secrets se
aate hain (RTU_KASHTBHANJAN_USERNAME / RTU_KASHTBHANJAN_PASSWORD),
code me kabhi nahi. Portal HTTP/1.1 chunked reply kaat deta hai,
HTTP/1.0 se pura khulta hai (verified 2026-12-21).
"""
import http.client
import json
import os
import re
import sys
import time
import urllib.parse
import urllib.request
import uuid
from http.cookiejar import CookieJar

PORTAL_HOST = "rtu.digireach.com"
PORTAL_PORT = 82
APP_BASE = "https://www.rns.snwebkarma.in"
PLANT_ID = os.environ.get("RTU_KASHTBHANJAN_PLANT_ID", "437")
MANUFACTURE_ID = os.environ.get("RTU_KASHTBHANJAN_MANUFACTURE_ID", "1")


def portal_request(method, path, cookies, body=None, content_type=None):
    conn = http.client.HTTPConnection(PORTAL_HOST, PORTAL_PORT, timeout=30)
    conn._http_vsn = 10
    conn._http_vsn_str = "HTTP/1.0"
    headers = {"X-Requested-With": "XMLHttpRequest"}
    if cookies:
        headers["Cookie"] = cookies
    if content_type:
        headers["Content-Type"] = content_type
    conn.request(method, path, body=body, headers=headers)
    resp = conn.getresponse()
    data = resp.read().decode("utf-8", "replace")
    set_cookies = resp.getheaders()
    conn.close()
    pairs = {}
    if cookies:
        for part in cookies.split(";"):
            if "=" in part:
                k, v = part.strip().split("=", 1)
                pairs[k] = v
    for name, value in set_cookies:
        if name.lower() == "set-cookie":
            first = value.split(";")[0]
            if "=" in first:
                k, v = first.split("=", 1)
                pairs[k.strip()] = v.strip()
    new_cookies = "; ".join(f"{k}={v}" for k, v in pairs.items())
    return resp.status, data, new_cookies


_session = {"cookies": ""}


def fetch_live(username, password):
    if _session["cookies"]:
        try:
            return _live_data(_session["cookies"])
        except Exception:
            _session["cookies"] = ""
    _, login_page, cookies = portal_request("GET", "/", "")
    m = re.search(r'name="_token" value="([^"]+)"', login_page)
    if not m:
        raise RuntimeError("RTU login page par token nahi mila")
    boundary = "----rtu" + uuid.uuid4().hex
    fields = {"_token": m.group(1), "username": username, "password": password}
    parts = []
    for k, v in fields.items():
        parts.append(
            f"--{boundary}\r\nContent-Disposition: form-data; name=\"{k}\"\r\n\r\n{v}\r\n"
        )
    body = ("".join(parts) + f"--{boundary}--\r\n").encode()
    _, login_resp, cookies = portal_request(
        "POST", "/login", cookies, body=body,
        content_type=f"multipart/form-data; boundary={boundary}",
    )
    if "Login successful" not in login_resp:
        try:
            ok = json.loads(login_resp).get("status")
        except Exception:
            ok = False
        if not ok:
            raise RuntimeError("RTU login fail")
    _session["cookies"] = cookies
    return _live_data(cookies)


_discovered = {"done": False}


def _discover(cookies, data):
    # Ek baar portal ke asal fields log karo (koi secret/cookie nahi),
    # taaki Export/Import/Hourly ke sahi naam pakke milein.
    if _discovered["done"]:
        return
    _discovered["done"] = True
    try:
        print("DISCOVER top keys:", sorted(data.keys()), flush=True)
        print("DISCOVER exp_emp:", json.dumps(data.get("exp_emp")), flush=True)
        for k, v in data.items():
            if k in ("data", "exp_emp"):
                continue
            print("DISCOVER field", k, ":", json.dumps(v)[:500], flush=True)
        print("DISCOVER data items:", json.dumps(data.get("data"))[:2000], flush=True)
        _, dash, _ = portal_request("GET", "/dashboard", cookies)
        print("DISCOVER dashboard bytes:", len(dash), flush=True)
        for needle in ("Energy Export", "Hourly Generation", "hourly", "export", "chart"):
            idx = dash.lower().find(needle.lower())
            if idx >= 0:
                print("DISCOVER dash around", needle, ":", dash[max(0, idx - 400):idx + 800].replace("\n", " ")[:1200], flush=True)
        for needle in ("energy/export", "energy/import", "hourly_consumption", "energy-export-compare"):
            for m in list(re.finditer(re.escape(needle), dash))[:3]:
                i = m.start()
                print("DISCOVER ctx", needle, ":", dash[max(0, i - 700):i + 700].replace("\n", " ")[:1400], flush=True)
        import datetime as _dt
        _today = _dt.datetime.now(_dt.timezone(_dt.timedelta(hours=5, minutes=30))).strftime("%Y-%m-%d")
        for _path in (
            f"/dashboard/energy/export?plantId={PLANT_ID}&manufactureId={MANUFACTURE_ID}",
            f"/dashboard/energy/export?plantId={PLANT_ID}&date={_today}",
            f"/dashboard/energy/export?plant_id={PLANT_ID}&date={_today}",
            f"/dashboard/energy/export?rtu_id={PLANT_ID}&date={_today}",
            f"/dashboard/energy/export?plantId={PLANT_ID}&manufactureId={MANUFACTURE_ID}&date={_today}",
        ):
            try:
                _st, _body, _ = portal_request("GET", _path, cookies)
                print("DISCOVER try", _path, _st, _body[:700].replace("\n", " "), flush=True)
            except Exception as _e:
                print("DISCOVER try", _path, "error", _e, flush=True)
        urls = sorted(set(re.findall(r'["\']((?:/|https?://)[^"\']*(?:hourly|chart|energy|export|import|generation)[^"\']*)["\']', dash, re.I)))
        print("DISCOVER dash urls:", json.dumps(urls[:60]), flush=True)
        scripts = sorted(set(re.findall(r'src="([^"]+\.js[^"]*)"', dash)))
        print("DISCOVER dash scripts:", json.dumps(scripts[:40]), flush=True)
    except Exception as e:
        print("DISCOVER error:", e, flush=True)


def _live_data(cookies):
    path = f"/dashboard/live/data?plantId={PLANT_ID}&manufactureId={MANUFACTURE_ID}"
    _, data_resp, _ = portal_request("GET", path, cookies)
    data = json.loads(data_resp)
    _discover(cookies, data)
    values = {}
    for item in data.get("data", []):
        if isinstance(item, dict) and "key" in item:
            values[item["key"]] = item.get("value")
    if "kw_total" not in values:
        raise RuntimeError("RTU live data me kw_total nahi mila")
    return {
        "power_mw": values.get("kw_total"),
        "today_generation_mwh": (data.get("exp_emp") or {}).get("energy_generation"),
        "voltage_kv": values.get("vr"),
        "frequency_hz": values.get("freq"),
        "current_a": values.get("ir"),
        "ghi": values.get("ghi"),
        "last_reading": data.get("pc_time"),
    }


def push_to_app(payload):
    jar = CookieJar()
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
    opener.addheaders = [
        ("User-Agent", "Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36"),
        ("Accept", "application/json"),
    ]
    with opener.open(f"{APP_BASE}/api/csrf-token", timeout=30) as r:
        token = json.loads(r.read().decode())["csrf_token"]
    body = json.dumps({
        "secret": os.environ["RTU_PUSH_SECRET"],
        "company": "kashtbhanjan",
        **payload,
    }).encode()
    req = urllib.request.Request(
        f"{APP_BASE}/api/rtu/push", data=body, method="POST",
        headers={
            "Content-Type": "application/json",
            "Accept": "application/json",
            "X-CSRF-TOKEN": token,
        },
    )
    with opener.open(req, timeout=30) as r:
        return json.loads(r.read().decode())


def main():
    username = os.environ.get("RTU_KASHTBHANJAN_USERNAME", "")
    password = os.environ.get("RTU_KASHTBHANJAN_PASSWORD", "")
    if not username or not password:
        print("RTU secrets set nahi hain")
        return 1
    # Ek run ke andar loop: har 5 second portal se data laakar app me
    # push. GitHub schedule har 5 minute run shuru karta hai, loop
    # 900 second chalta hai, schedule miss ho to bhi data na ruke.
    loop_seconds = int(os.environ.get("RTU_LOOP_SECONDS", "900"))
    interval = int(os.environ.get("RTU_INTERVAL_SECONDS", "5"))
    deadline = time.time() + loop_seconds
    pushes = 0
    while True:
        cycle_start = time.time()
        try:
            payload = fetch_live(username, password)
            result = push_to_app(payload)
            pushes += 1
            print("pushed:", json.dumps(payload), "ok:", result.get("ok"), flush=True)
        except Exception as e:
            print("relay error:", e, flush=True)
        if time.time() + interval >= deadline:
            break
        # Push har 5 second ho: fetch/push me laga time ghata kar so jao.
        time.sleep(max(0, interval - (time.time() - cycle_start)))
    print("total pushes:", pushes)
    return 0 if pushes else 1


if __name__ == "__main__":
    sys.exit(main())
