import base64
import ftplib
import io
import json
import os
from pathlib import Path
import ssl
import subprocess
import sys
import tempfile
import urllib.error
import urllib.request
import uuid
from urllib.parse import urlsplit

BASE = "https://theartofbeing-themovie.com/production/"
ROOT = Path(__file__).parent
PRIVATE = ".workspace-private"
LOCKDOWN = b"Require all denied\n"
HTTP = urllib.request.build_opener()


def read_web(path):
    request = urllib.request.Request(BASE + path, headers={"Cache-Control": "no-cache"})
    try:
        with HTTP.open(request, timeout=16) as response:
            if urlsplit(response.url).hostname != urlsplit(BASE).hostname:
                raise RuntimeError("Unexpected redirect from production workspace.")
            return response.status, response.read()
    except urllib.error.HTTPError as error:
        return error.code, b""


def upload(ftp, name, data):
    temp = ".upload-" + uuid.uuid4().hex
    try:
        ftp.storbinary("STOR " + temp, io.BytesIO(data))
        ftp.rename(temp, name)
    except ftplib.all_errors:
        try:
            ftp.delete(temp)
        except ftplib.all_errors:
            pass
        raise


def download(ftp, name):
    data = io.BytesIO()
    ftp.retrbinary("RETR " + name, data.write)
    return data.getvalue()


def mkdir(ftp, name):
    current = ftp.pwd()
    try:
        ftp.cwd(name)
    except ftplib.error_perm:
        ftp.mkd(name)
    else:
        ftp.cwd(current)


def exists(ftp, name):
    try:
        ftp.size(name)
        return True
    except ftplib.error_perm as error:
        if str(error).startswith("550"):
            return False
        raise


def prepare_private(ftp):
    mkdir(ftp, "production")
    ftp.cwd("production")
    probe = "production-check-" + uuid.uuid4().hex + ".txt"
    marker = uuid.uuid4().hex.encode()
    upload(ftp, probe, marker)
    try:
        if read_web(probe) != (200, marker):
            raise RuntimeError("FTPS directory does not match the live production URL.")
    finally:
        ftp.delete(probe)
    mkdir(ftp, PRIVATE)
    ftp.cwd(PRIVATE)
    upload(ftp, ".htaccess", LOCKDOWN)
    upload(ftp, probe, marker)
    try:
        if read_web(f"{PRIVATE}/{probe}")[0] != 403:
            raise RuntimeError("Private workspace storage is not blocked from HTTP.")
    finally:
        ftp.delete(probe)


def make_key(ftp, temp):
    key = temp / "key.pem"
    cert = temp / "cert.pem"
    if exists(ftp, "bootstrap-key.pem") and exists(ftp, "bootstrap-cert.pem"):
        return download(ftp, "bootstrap-cert.pem")
    subprocess.run(
        ["openssl", "req", "-x509", "-newkey", "rsa:3072", "-nodes",
         "-days", "14", "-subj", "/CN=Production workspace provisioning",
         "-keyout", str(key), "-out", str(cert)],
        check=True, capture_output=True
    )
    upload(ftp, "bootstrap-key.pem", key.read_bytes())
    upload(ftp, "bootstrap-cert.pem", cert.read_bytes())
    return cert.read_bytes()


def initialize(ftp, temp):
    if exists(ftp, "schedule.json"):
        return
    key = temp / "key.pem"
    cert = temp / "cert.pem"
    ciphertext = temp / "seed.cms"
    key.write_bytes(download(ftp, "bootstrap-key.pem"))
    cert.write_bytes(download(ftp, "bootstrap-cert.pem"))
    ciphertext.write_bytes(base64.b64decode((ROOT / "bootstrap.cms.b64").read_bytes()))
    result = subprocess.run(
        ["openssl", "cms", "-decrypt", "-binary", "-inform", "DER", "-in", str(ciphertext),
         "-recip", str(cert), "-inkey", str(key)], check=True, capture_output=True
    )
    payload = json.loads(result.stdout)
    if len(payload["rows"]) < 40 or payload["revision"] != 0 or not payload["pin_hash"].startswith("$2"):
        raise RuntimeError("Invalid initial production document.")
    upload(ftp, "schedule.json", result.stdout)


def deploy():
    target = json.loads(os.environ["CPANEL_TARGET"])
    url = urlsplit(target["url"])
    username = target["username"]
    if url.scheme != "https" or url.port != 2083 or username.rsplit("@", 1)[-1] != urlsplit(BASE).hostname:
        raise RuntimeError("Unexpected Webcentral target.")
    with ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=18) as ftp, tempfile.TemporaryDirectory() as working:
        ftp.connect(url.hostname, 21)
        ftp.auth()
        ftp.login(username, os.environ["CPANEL_PASSWORD"])
        ftp.prot_p()
        ftp.voidcmd("TYPE I")
        prepare_private(ftp)
        print("Production URL mapped and private storage access denied as expected.", flush=True)
        temp = Path(working)
        if not (ROOT / "bootstrap.cms.b64").exists():
            cert = make_key(ftp, temp)
            print("PRODUCTION_CERT_B64=" + base64.b64encode(cert).decode(), flush=True)
            return
        initialize(ftp, temp)
        ftp.cwd("..")
        asset = temp / "pdf-library"
        subprocess.run(
            ["npm", "install", "--prefix", str(asset), "--ignore-scripts", "--no-audit", "--no-fund", "jspdf@4.2.1"],
            check=True, capture_output=True
        )
        library = asset / "node_modules/jspdf"
        upload(ftp, "jspdf.umd.min.js", (library / "dist/jspdf.umd.min.js").read_bytes())
        upload(ftp, "jspdf.LICENSE.txt", (library / "LICENSE").read_bytes())
        for name in ("styles.css", "editor.js", "index.php"):
            upload(ftp, name, (ROOT / name).read_bytes())
        status, page = read_web("?verify=" + uuid.uuid4().hex)
        if status != 200 or b'Production workspace' not in page or b'Enter your PIN' not in page or b'<?php' in page:
            raise RuntimeError("Production workspace sign-in page failed the live check.")
        if read_web(PRIVATE + "/schedule.json")[0] != 403:
            raise RuntimeError("The schedule data is reachable outside the gate.")
        print("Live production sign-in page verified. Schedule storage is private.")


try:
    deploy()
except ftplib.all_errors as error:
    code = str(error)[:3]
    print("Webcentral transfer or network check failed" + (f" with status {code}." if code.isdigit() else "."))
    sys.exit(1)
except RuntimeError as error:
    sys.exit(str(error))
except (KeyError, ValueError, subprocess.CalledProcessError):
    sys.exit("Production workspace deployment check failed.")
