import ftplib
import hashlib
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
DASHBOARD_ASSETS = ("team-dashboard.css", "film-mark.webp", "film-artwork.webp")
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


def verify_current_deployment(ftp):
    ftp.cwd("production")
    stylesheet = download(ftp, "styles.css")
    if not stylesheet or read_web("styles.css?verify=" + uuid.uuid4().hex) != (200, stylesheet):
        raise RuntimeError("The existing public stylesheet does not match the FTPS directory.")
    ftp.cwd(PRIVATE)
    if download(ftp, ".htaccess") != LOCKDOWN:
        raise RuntimeError("The private schedule directory configuration changed.")
    if any(read_web(PRIVATE + "/" + name)[0] != 403 for name in ("schedule.json", "production.sqlite3", "production.sqlite3-journal", "image-library.json", "image-original.bin")):
        raise RuntimeError("The live site does not deny direct schedule access.")
    ftp.size("schedule.json")
    print("Existing production document root and private schedule verified.", flush=True)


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
            verify_current_deployment(ftp)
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
            for name in (*DASHBOARD_ASSETS, "styles.css", "editor.js", "timeline.js", "website.js", "chapter-order.php", "website.php", "media.php", "schedule-store.php", "index.php"):
                upload(ftp, name, (ROOT / name).read_bytes())
            status, page = read_web("?verify=" + uuid.uuid4().hex)
            if status != 200 or b'Production workspace' not in page or b'Enter your PIN' not in page or b'<?php' in page:
                raise RuntimeError("Production workspace sign-in page failed the live check.")
            for name in DASHBOARD_ASSETS:
                data = (ROOT / name).read_bytes()
                version = hashlib.sha256(data).hexdigest()[:12]
                if read_web(name + "?v=" + version) != (200, data):
                    raise RuntimeError("A production dashboard design asset failed the live check.")
            if any(read_web(PRIVATE + "/" + name)[0] != 403 for name in ("schedule.json", "production.sqlite3", "production.sqlite3-journal", "image-library.json", "image-original.bin")):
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
