#!/usr/bin/env python3
"""BotHost supervisor (root में चलता है).

PHP सिर्फ़ /data/botdeck/queue में JSON command लिखता है। यह उन्हें पढ़कर
deploy / start / stop / restart / delete करता है। हर Bot:
  * अपने अलग Linux UID में चलता है (दूसरे Bots, database, config तक पहुँच नहीं),
  * rlimit (मेमोरी, फाइलें, processes) के अंदर चलता है,
  * अपने token को log में "••••TOKEN••••" बनाकर छुपाता है,
  * crash होने पर backoff के साथ अपने-आप दोबारा चलता है।
"""
import glob
import json
import os
import pwd
import re
import resource
import shutil
import signal
import subprocess
import threading
import time
import zipfile

BD = os.environ.get("BOTDECK_DIR", "/data/botdeck").rstrip("/")
RUN = os.environ.get("BOTRUN_DIR", "/data/botrun").rstrip("/")
IS_ROOT = os.geteuid() == 0
try:
    _ww = pwd.getpwnam("www-data")
    WWU, WWG = _ww.pw_uid, _ww.pw_gid
except KeyError:
    WWU = WWG = os.getuid()

MAXLOG = 1_000_000
HIST_MAX = 15
MAX_UNPACK = 150 << 20
MAX_FILES = 2000
INSTALL_TIMEOUT = 420
RESERVED = {"PATH", "HOME", "PYTHONPATH", "PYTHONHOME", "PYTHONUNBUFFERED", "PYTHONIOENCODING",
            "LD_PRELOAD", "LD_LIBRARY_PATH", "BOT_TOKEN", "ADMIN_ID", "TZ"}

procs = {}      # id -> {"p": Popen, "t0": float}
backoff = {}    # id -> (fast_crashes, next_try)
secrets = {}    # id -> [token]  (log में छुपाने के लिए)
lock = threading.Lock()


def d(*parts):
    return os.path.join(BD, *parts)


def bid_ok(i):
    return bool(re.fullmatch(r"b[0-9a-f]{8}", i or ""))


def redact(i, text):
    for tok in secrets.get(i, []):
        if tok and len(tok) > 8:
            text = text.replace(tok, "••••TOKEN••••")
    return text


def log(i, msg):
    line = time.strftime("%d/%m %H:%M:%S ") + redact(i, str(msg).rstrip("\n")) + "\n"
    f = d("logs", i + ".log")
    try:
        if os.path.exists(f) and os.path.getsize(f) > MAXLOG:
            with open(f, "rb") as fh:
                data = fh.read()[-MAXLOG // 2:]
            with open(f, "wb") as fh:
                fh.write(data)
        with open(f, "a", encoding="utf-8", errors="replace") as fh:
            fh.write(line)
        if IS_ROOT:
            os.chown(f, WWU, WWG)
    except Exception as e:
        print("log error:", e, flush=True)


def meta(i):
    try:
        with open(d("meta", i + ".json"), encoding="utf-8") as fh:
            return json.load(fh)
    except Exception:
        return None


def state(i):
    try:
        with open(d("state", i + ".json"), encoding="utf-8") as fh:
            return json.load(fh)
    except Exception:
        return {}


def write_state(i, st):
    f = d("state", i + ".json")
    tmp = f + ".tmp"
    with open(tmp, "w", encoding="utf-8") as fh:
        json.dump(st, fh, ensure_ascii=False)
    os.replace(tmp, f)
    if IS_ROOT:
        os.chown(f, WWU, WWG)


def setstate(i, **kw):
    st = state(i)
    st.update(kw)
    write_state(i, st)


def hist(i, ev, ok, msg):
    st = state(i)
    h = list(st.get("hist") or [])
    h.append({"t": int(time.time()), "ev": ev, "ok": bool(ok), "msg": str(msg)[:300]})
    st["hist"] = h[-HIST_MAX:]
    write_state(i, st)


def check_traversable(path):
    """हर Bot user को RUN तक पहुँचने के लिए पूरे रास्ते पर 'x' (others) अनुमति चाहिए।"""
    p = os.path.realpath(path)
    while p not in ("", "/"):
        if not os.stat(p).st_mode & 0o001:
            print("[BotHost] चेतावनी: %s पर दूसरे users की पहुँच बंद है (mode %o) — Bots नहीं चल पाएँगे। "
                  "BOTRUN_DIR को /data के अंदर रखें।" % (p, os.stat(p).st_mode & 0o777), flush=True)
            return
        p = os.path.dirname(p)


def prepare_dirs():
    for p in ("meta", "queue", "inbox", "state", "logs"):
        path = d(p)
        os.makedirs(path, exist_ok=True)
        if IS_ROOT:
            os.chown(path, WWU, WWG)
            os.chmod(path, 0o770)
    os.makedirs(RUN, exist_ok=True)
    if IS_ROOT:
        os.chown(BD, WWU, WWG)
        os.chmod(BD, 0o750)
        os.chmod(RUN, 0o711)
        check_traversable(RUN)


def limits():
    resource.setrlimit(resource.RLIMIT_AS, (1 << 30, 1 << 30))
    resource.setrlimit(resource.RLIMIT_NPROC, (128, 128))
    resource.setrlimit(resource.RLIMIT_NOFILE, (512, 512))
    resource.setrlimit(resource.RLIMIT_FSIZE, (200 << 20, 200 << 20))
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))


def popen(m, args, cwd, extra_env=None):
    env = {
        "PATH": "/usr/local/bin:/usr/bin:/bin",
        "HOME": cwd,
        "PYTHONUNBUFFERED": "1",
        "PYTHONIOENCODING": "utf-8",
        "PYTHONPATH": os.path.join(cwd, ".lib"),
        "TZ": "Asia/Kolkata",
        "BOT_TOKEN": str(m.get("token", "")),
        "ADMIN_ID": str(m.get("admin_id", "")),
    }
    for k, v in (m.get("env") or {}).items():
        if re.fullmatch(r"[A-Za-z_][A-Za-z0-9_]{0,40}", k) and k.upper() not in RESERVED:
            env[k] = str(v)[:500]
    if extra_env:
        env.update(extra_env)
    kw = dict(cwd=cwd, env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
              stdin=subprocess.DEVNULL, start_new_session=True, close_fds=True)
    if IS_ROOT:
        uid = int(m["uid"])
        kw.update(user=uid, group=uid, extra_groups=[], preexec_fn=limits)
    return subprocess.Popen(args, **kw)


def pump(i, p):
    for raw in iter(p.stdout.readline, b""):
        log(i, raw.decode("utf-8", "replace"))


def find_entry(m, run):
    for n in [m.get("entry") or "bot.py", "bot.py", "main.py", "app.py", "run.py"]:
        if re.fullmatch(r"[\w./-]+\.py", n) and ".." not in n and not n.startswith("/") \
                and os.path.isfile(os.path.join(run, n)):
            return n
    return None


def start(i):
    m = meta(i)
    if not m:
        return
    with lock:
        e = procs.get(i)
        if e and e["p"].poll() is None:
            return
    run = os.path.join(RUN, i)
    if not os.path.isdir(run):
        setstate(i, status="failed", msg="कोई कोड deploy नहीं हुआ")
        log(i, "❌ कोई कोड deploy नहीं हुआ। Deployments टैब से कोड डालें।")
        return
    ent = find_entry(m, run)
    if not ent:
        setstate(i, status="failed", msg="entry फाइल नहीं मिली")
        log(i, "❌ entry फाइल नहीं मिली (bot.py, या Settings में बताई फाइल)")
        return
    secrets[i] = [str(m.get("token", ""))]
    try:
        p = popen(m, ["python3", "-u", ent], run)
    except Exception as e:
        setstate(i, status="failed", msg=str(e)[:150])
        log(i, "❌ Start नहीं हुआ: %s" % e)
        return
    with lock:
        procs[i] = {"p": p, "t0": time.time()}
    setstate(i, status="running", pid=p.pid, started=int(time.time()), msg="")
    log(i, "▶️ Bot चालू हुआ (%s, pid %d)" % (ent, p.pid))
    threading.Thread(target=pump, args=(i, p), daemon=True).start()


def stop(i, quiet=False):
    with lock:
        e = procs.pop(i, None)
    if e and e["p"].poll() is None:
        try:
            os.killpg(e["p"].pid, signal.SIGTERM)
        except Exception:
            pass
        for _ in range(30):
            if e["p"].poll() is not None:
                break
            time.sleep(0.1)
        if e["p"].poll() is None:
            try:
                os.killpg(e["p"].pid, signal.SIGKILL)
            except Exception:
                pass
    backoff.pop(i, None)
    setstate(i, status="stopped", pid=0, msg="")
    if not quiet:
        log(i, "⏹ Bot बंद हुआ")


def safe_extract(zf, dest):
    infos = zf.infolist()
    if len(infos) > MAX_FILES:
        raise ValueError("ZIP में बहुत ज़्यादा फाइलें हैं")
    if sum(x.file_size for x in infos) > MAX_UNPACK:
        raise ValueError("ZIP खोलने पर 150 MB से बड़ी हो जाती है")
    root = os.path.realpath(dest)
    for info in infos:
        name = info.filename.replace("\\", "/")
        if name.startswith("/") or ".." in name.split("/"):
            raise ValueError("ZIP में गलत path: " + name)
        target = os.path.realpath(os.path.join(dest, name))
        if target != root and not target.startswith(root + os.sep):
            raise ValueError("ZIP में गलत path: " + name)
    zf.extractall(dest)


def flatten(run):
    shutil.rmtree(os.path.join(run, "__MACOSX"), ignore_errors=True)
    if any(os.path.isfile(os.path.join(run, n)) for n in ("bot.py", "main.py", "app.py", "run.py")):
        return
    items = [x for x in os.listdir(run) if not x.startswith(".")]
    if len(items) == 1 and os.path.isdir(os.path.join(run, items[0])):
        inner = os.path.join(run, items[0])
        for x in os.listdir(inner):
            shutil.move(os.path.join(inner, x), os.path.join(run, x))
        os.rmdir(inner)


def chown_tree(path, uid):
    os.chown(path, uid, uid)
    for r, ds, fs in os.walk(path):
        for x in ds + fs:
            os.chown(os.path.join(r, x), uid, uid)


def deploy(i):
    m = meta(i)
    inbox = d("inbox", i)
    man = os.path.join(inbox, "deploy.json")
    if not m or not os.path.isfile(man):
        return
    was_running = i in procs and procs[i]["p"].poll() is None
    stop(i, quiet=True)
    setstate(i, status="deploying", msg="")
    run = os.path.join(RUN, i)
    try:
        with open(man, encoding="utf-8") as fh:
            mf = json.load(fh)
        shutil.rmtree(run, ignore_errors=True)  # नया Deploy = नया कोड, पुराना कुछ नहीं बचता
        os.makedirs(run, exist_ok=True)
        log(i, "📦 Deploy शुरू (%s)" % mf.get("name", ""))
        src = os.path.join(inbox, mf["name"])
        if mf.get("kind") == "zip":
            with zipfile.ZipFile(src) as zf:
                safe_extract(zf, run)
            flatten(run)
        else:
            shutil.copy(src, os.path.join(run, mf["name"]))
        req = (mf.get("req") or "").strip()
        if req:
            with open(os.path.join(run, "requirements.txt"), "w", encoding="utf-8") as fh:
                fh.write(req + "\n")
        if IS_ROOT:
            chown_tree(run, int(m["uid"]))
            os.chmod(run, 0o700)
        reqf = os.path.join(run, "requirements.txt")
        if os.path.isfile(reqf):
            setstate(i, status="installing")
            log(i, "📥 requirements install हो रहे हैं…")
            p = popen(m, ["python3", "-m", "pip", "install", "--no-cache-dir", "--disable-pip-version-check",
                          "--break-system-packages", "--target", os.path.join(run, ".lib"),
                          "-r", "requirements.txt"], run)
            t = threading.Thread(target=pump, args=(i, p), daemon=True)
            t.start()
            try:
                p.wait(timeout=INSTALL_TIMEOUT)
            except subprocess.TimeoutExpired:
                try:
                    os.killpg(p.pid, signal.SIGKILL)
                except Exception:
                    pass
                log(i, "⌛ requirements install timeout (7 मिनट)")
            t.join(2)
            if p.returncode == 0:
                log(i, "✅ requirements install पूरा")
                hist(i, "install", True, "requirements install हुए")
            else:
                log(i, "⚠️ requirements install में दिक्कत — कोड फिर भी चलाकर देखेंगे")
                hist(i, "install", False, "requirements install में दिक्कत")
        log(i, "✅ Deploy पूरा हुआ")
        hist(i, "deploy", True, "Deploy सफल (%s)" % mf.get("name", ""))
    except Exception as e:
        log(i, "❌ Deploy fail: %s" % e)
        hist(i, "deploy", False, str(e))
        setstate(i, status="failed", msg=str(e)[:150])
        return
    finally:
        shutil.rmtree(inbox, ignore_errors=True)
    setstate(i, status="stopped", msg="")
    if was_running or m.get("desired") == "running":
        start(i)


def delete(i):
    stop(i, quiet=True)
    shutil.rmtree(os.path.join(RUN, i), ignore_errors=True)
    shutil.rmtree(d("inbox", i), ignore_errors=True)
    secrets.pop(i, None)
    for p in (d("state", i + ".json"), d("logs", i + ".log")):
        try:
            os.remove(p)
        except Exception:
            pass


def handle(cmd):
    op, i = cmd.get("op"), cmd.get("id")
    if not bid_ok(i):
        return
    if op == "start":
        start(i)
    elif op == "stop":
        stop(i)
    elif op == "restart":
        stop(i, quiet=True)
        log(i, "🔄 Restart…")
        start(i)
    elif op == "deploy":
        deploy(i)
    elif op == "delete":
        delete(i)


def watch():
    with lock:
        items = list(procs.items())
    for i, e in items:
        rc = e["p"].poll()
        if rc is None:
            continue
        with lock:
            procs.pop(i, None)
        up = time.time() - e["t0"]
        m = meta(i)
        log(i, "💥 Bot बंद हो गया (exit %s, %d सेकंड चला)" % (rc, up))
        fast, _ = backoff.get(i, (0, 0))
        fast = fast + 1 if up < 15 else 0
        if not m or m.get("desired") != "running":
            setstate(i, status="stopped", pid=0)
            continue
        hist(i, "crash", False, "exit %s" % rc)
        if fast >= 8:
            setstate(i, status="crashed", pid=0, msg="बार-बार crash")
            log(i, "❌ बार-बार crash — auto-restart बंद। कोड या Variables ठीक करके Restart दबाएँ।")
            backoff.pop(i, None)
            continue
        wait = min(60, 2 ** fast)
        backoff[i] = (fast, time.time() + wait)
        setstate(i, status="restarting", pid=0)
        log(i, "⏳ %d सेकंड में auto-restart…" % wait)
    for i, (fast, t) in list(backoff.items()):
        if time.time() >= t and i not in procs:
            m = meta(i)
            if m and m.get("desired") == "running":
                start(i)
            else:
                backoff.pop(i, None)


def boot():
    prepare_dirs()
    for f in glob.glob(d("state", "*.json")):  # पिछले restart के बचे processes साफ़ करें
        try:
            with open(f, encoding="utf-8") as fh:
                pid = int(json.load(fh).get("pid") or 0)
            cmd = "/proc/%d/cmdline" % pid
            if pid > 1 and os.path.exists(cmd) and b"python" in open(cmd, "rb").read():
                os.killpg(pid, signal.SIGKILL)
        except Exception:
            pass
    for f in glob.glob(d("meta", "*.json")):
        i = os.path.basename(f)[:-5]
        m = meta(i)
        if not bid_ok(i):
            continue
        if m and m.get("desired") == "running":
            log(i, "🔁 Server restart के बाद Bot दोबारा चालू हो रहा है")
            start(i)
        else:
            setstate(i, status="stopped", pid=0)


def main():
    boot()
    print("[BotHost] supervisor चालू (root=%s)" % IS_ROOT, flush=True)
    signal.signal(signal.SIGTERM, lambda *a: (_ for _ in ()).throw(SystemExit(0)))
    try:
        while True:
            for f in sorted(glob.glob(d("queue", "*.json"))):
                try:
                    with open(f, encoding="utf-8") as fh:
                        cmd = json.load(fh)
                except Exception:
                    cmd = {}
                try:
                    os.remove(f)
                except Exception:
                    pass
                try:
                    handle(cmd)
                except Exception as e:
                    print("command error:", cmd, e, flush=True)
            watch()
            time.sleep(1)
    finally:
        for i in list(procs):
            stop(i, quiet=True)


if __name__ == "__main__":
    main()
