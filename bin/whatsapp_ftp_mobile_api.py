#!/usr/bin/env python3
"""Deploy only the ZapApi mobile API controller to its approved FTP path."""
import ftplib
import hashlib
import io
import os
import pathlib
import posixpath
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parents[1]
LOCAL_FILE = ROOT / "src" / "whatsapp_Mobile.php"
REMOTE_ROOT = "/public_html"
REMOTE_DIR = "/public_html/src"
REMOTE_FILE = REMOTE_DIR + "/whatsapp_Mobile.php"
EXPECTED_HOST = "ftp.zapapi1.hospedagemdesites.ws"
EXPECTED_USER = "zapapi1"


def fail(message: str) -> None:
    raise RuntimeError(message)


def digest(content: bytes) -> str:
    return hashlib.sha256(content).hexdigest()


def ensure_remote_dir(ftp, folder: str) -> None:
    current = ftp.pwd()
    ftp.cwd("/")
    for part in folder.strip("/").split("/"):
        if not part:
            continue
        try:
            ftp.cwd(part)
        except ftplib.error_perm:
            ftp.mkd(part)
            ftp.cwd(part)
    ftp.cwd(current)


def download(ftp, path: str) -> bytes:
    buffer = io.BytesIO()
    ftp.retrbinary("RETR " + path, buffer.write)
    return buffer.getvalue()


def main() -> None:
    host = os.getenv("FTP_SERVER", "")
    user = os.getenv("FTP_USERNAME", "")
    password = os.getenv("FTP_PASSWORD", "")
    port = os.getenv("FTP_PORT") or "21"
    protocol = (os.getenv("FTP_PROTOCOL") or "ftp").lower()
    configured_root = (os.getenv("FTP_PATH") or REMOTE_ROOT).rstrip("/")
    if host != EXPECTED_HOST or user != EXPECTED_USER:
        fail("FTP_SERVER/FTP_USERNAME nao correspondem ao destino autorizado")
    if not password:
        fail("Secret FTP_PASSWORD ausente")
    if port != "21" or protocol != "ftp" or configured_root != REMOTE_ROOT:
        fail("Destino FTP recusado: somente /public_html/ na porta 21")
    if not LOCAL_FILE.is_file() or LOCAL_FILE.is_symlink():
        fail("Arquivo da API móvel ausente ou inválido")
    payload = LOCAL_FILE.read_bytes()
    if not payload.startswith(b"<?php"):
        fail("O arquivo remoto da API móvel não parece PHP")

    run = re.sub(r"[^A-Za-z0-9_-]", "", os.getenv("GITHUB_RUN_ID", "manual"))
    commit = re.sub(r"[^a-f0-9]", "", os.getenv("GITHUB_SHA", ""))[:12]
    temp_file = REMOTE_FILE + ".upload-" + run
    rollback_file = REMOTE_FILE + ".rollback-" + run
    backup_dir = "/whatsapp_gateway_backups/mobile_api"
    backup_file = backup_dir + "/whatsapp_Mobile_" + run + "_" + commit + ".php"
    ftp = ftplib.FTP(timeout=45)
    try:
        ftp.connect(host, int(port))
        ftp.login(user, password)
        ftp.set_pasv(True)
        ftp.cwd(REMOTE_DIR)
        names = {posixpath.basename(item.rstrip("/")) for item in ftp.nlst()}
        old = download(ftp, REMOTE_FILE) if "whatsapp_Mobile.php" in names else None
        if old is not None:
            ensure_remote_dir(ftp, backup_dir)
            ftp.storbinary("STOR " + backup_file, io.BytesIO(old))
            if digest(download(ftp, backup_file)) != digest(old):
                fail("Backup da API móvel não passou na verificação SHA-256")
            print("Backup somente de src/whatsapp_Mobile.php criado fora de public_html.")

        ftp.storbinary("STOR " + temp_file, io.BytesIO(payload))
        if digest(download(ftp, temp_file)) != digest(payload):
            fail("Upload temporário da API móvel não passou na verificação SHA-256")

        had_previous = old is not None
        if had_previous:
            ftp.rename(REMOTE_FILE, rollback_file)
        try:
            ftp.rename(temp_file, REMOTE_FILE)
        except Exception:
            if had_previous:
                ftp.rename(rollback_file, REMOTE_FILE)
            raise
        if had_previous:
            try:
                ftp.delete(rollback_file)
            except ftplib.error_perm:
                pass
        if digest(download(ftp, REMOTE_FILE)) != digest(payload):
            fail("API móvel publicada não passou na verificação SHA-256 final")
        print("Publicado e verificado somente /public_html/src/whatsapp_Mobile.php.")
    finally:
        try:
            ftp.quit()
        except Exception:
            ftp.close()


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        print("Falha na publicação móvel:", str(error), file=sys.stderr)
        raise
