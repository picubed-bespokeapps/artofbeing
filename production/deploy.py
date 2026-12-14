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
import time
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


def initialize(ftp, temp, target, hostname):
    # The previous provisioning files belong to this deployment and are no longer used.
    for name in ("bootstrap-key.pem", "bootstrap-cert.pem"):
        if exists(ftp, name):
            ftp.delete(name)
    if exists(ftp, "schedule.json"):
        return

    key = temp / "key.pem"
    cert = temp / "cert.pem"
    ciphertext = temp / "schedule.cms"
    subprocess.run(
        ["openssl", "req", "-x509", "-newkey", "rsa:3072", "-nodes",
         "-days", "1", "-subj", "/CN=Production workspace import",
         "-keyout", str(key), "-out", str(cert)],
        check=True, capture_output=True,
    )
    # Publish only the public certificate. The key remains in the runner's private temp directory.
    branch = "production-import-" + os.environ["GITHUB_RUN_ID"]
    original = subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip()
    cert_file = ROOT / "import-certificate.pem"
    subprocess.run(["git", "switch", "-c", branch], check=True, capture_output=True)
    try:
        cert_file.write_bytes(cert.read_bytes())
        subprocess.run(["git", "add", str(cert_file)], check=True, capture_output=True)
        subprocess.run(
            ["git", "-c", "user.name=github-actions[bot]", "-c", "user.email=41898282+github-actions[bot]@users.noreply.github.com",
             "commit", "-m", "Publish the one-time production import public certificate"],
            check=True, capture_output=True,
        )
        subprocess.run(["git", "push", "origin", f"HEAD:refs/heads/{branch}"], check=True, capture_output=True)
    finally:
        subprocess.run(["git", "switch", "--detach", original], check=True, capture_output=True)
    print("Public import certificate published. Awaiting encrypted schedule.", flush=True)

    repo = os.environ["GITHUB_REPOSITORY"]
    encrypted_url = f"https://raw.githubusercontent.com/{repo}/main/production/imports/{branch}.b64"
    for _ in range(64):
        try:
            request = urllib.request.Request(encrypted_url + "?check=" + uuid.uuid4().hex)
            with urllib.request.urlopen(request, timeout=8) as response:
                ciphertext.write_bytes(base64.b64decode(response.read().strip(), validate=True))
            break
        except urllib.error.HTTPError as error:
            if error.code != 404:
                raise
            time.sleep(7)
    else:
        raise RuntimeError("The encrypted schedule did not arrive before the import timed out.")

    result = subprocess.run(
        ["openssl", "cms", "-decrypt", "-binary", "-inform", "DER", "-in", str(ciphertext),
         "-recip", str(cert), "-inkey", str(key)], check=True, capture_output=True,
    )
    key.unlink()
    payload = json.loads(result.stdout)
    if len(payload["rows"]) != 73 or payload["revision"] != 0 or not payload["pin_hash"].startswith("$2"):
        raise RuntimeError("Invalid initial production document.")
    # The first control connection may have idled while waiting for the encrypted file.
    with ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=18) as transfer:
        transfer.connect(hostname, 21)
        transfer.auth()
        transfer.login(target["username"], os.environ["CPANEL_PASSWORD"])
        transfer.prot_p()
        transfer.voidcmd("TYPE I")
        transfer.cwd("production/" + PRIVATE)
        if not exists(transfer, "schedule.json"):
            upload(transfer, "schedule.json", result.stdout)


def deploy():
    target = json.loads(os.environ["CPANEL_TARGET"])
    url = urlsplit(target["url"])
    username = target["username"]
    if url.scheme != "https" or url.port != 2083 or username.rsplit("@", 1)[-1] != urlsplit(BASE).hostname:
        raise RuntimeError("Unexpected Webcentral target.")
    with tempfile.TemporaryDirectory() as working:
        temp = Path(working)
        ftp = ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=18)
        try:
            ftp.connect(url.hostname, 21)
            ftp.auth()
            ftp.login(username, os.environ["CPANEL_PASSWORD"])
            ftp.prot_p()
            ftp.voidcmd("TYPE I")
            prepare_private(ftp)
            print("Production URL mapped and private storage access denied as expected.", flush=True)
            initialize(ftp, temp, target, url.hostname)
        finally:
            ftp.close()

        with ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=18) as ftp:
            ftp.connect(url.hostname, 21)
            ftp.auth()
            ftp.login(username, os.environ["CPANEL_PASSWORD"])
            ftp.prot_p()
            ftp.voidcmd("TYPE I")
            ftp.cwd("production")
            asset = temp / "pdf-library"
            subprocess.run(
                ["npm", "install", "--prefix", str(asset), "--ignore-scripts", "--no-audit", "--no-fund", "pdf-lib@1.17.1", "@pdf-lib/fontkit@1.1.1"],
                check=True, capture_output=True
            )
            packages = asset / "node_modules"
            upload(ftp, "pdf-lib.min.js", (packages / "pdf-lib/dist/pdf-lib.min.js").read_bytes())
            upload(ftp, "fontkit.umd.min.js", (packages / "@pdf-lib/fontkit/dist/fontkit.umd.min.js").read_bytes())
            upload(ftp, "pdf-lib.LICENSE.md", (packages / "pdf-lib/LICENSE.md").read_bytes())
            fonts = Path("/usr/share/fonts/truetype/dejavu")
            for name in ("DejaVuSans.ttf", "DejaVuSans-Bold.ttf"):
                upload(ftp, name, (fonts / name).read_bytes())
            font_license = Path("/usr/share/doc/fonts-dejavu-core/copyright")
            if font_license.is_file():
                upload(ftp, "DejaVu.LICENSE.txt", font_license.read_bytes())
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
