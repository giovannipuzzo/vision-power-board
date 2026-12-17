"""Test HTTP et restauration SQL sur trois installations Docker isolées. Python 3.9+."""
import argparse
import http.cookiejar
import io
import json
import os
import secrets
import subprocess
import time
import urllib.error
import urllib.request
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
ENGINES = {"mysql": "compose.yaml", "mariadb": "compose.mariadb.yaml", "pgsql": "compose.postgresql.yaml"}


def smoke(engine):
    secret = secrets.token_hex(18)
    project = "vpb-test-" + secrets.token_hex(6)
    env = dict(os.environ, DB_NAME="forum_test", DB_USER="board", DB_PASSWORD=secret,
               DB_ADMIN_PASSWORD=secret, INSTALL_KEY=secret, FORUM_PORT="0")
    prefix = ["docker", "compose", "-p", project, "-f", ENGINES[engine]]

    def compose(*args, data=None, capture=True):
        return subprocess.run(prefix + list(args), cwd=ROOT, env=env, input=data, check=True,
                              stdout=subprocess.PIPE if capture else None).stdout

    def database(query, name):
        if engine == "pgsql":
            client = ["psql", "-XAt", "-v", "ON_ERROR_STOP=1", "-U", "postgres", "-d", name]
        else:
            binary = "mysql" if engine == "mysql" else "mariadb"
            client = [binary, "-u", "root", "--default-character-set=utf8mb4", "-NB", name]
        return compose("exec", "-T", "-e", "MYSQL_PWD=" + secret, "database", *client, data=query)

    try:
        compose("up", "-d", "--build", "forum", capture=False)
        addr = compose("port", "forum", "80").decode().strip()
        url = "http://" + addr + "/api.php?"
        opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        token = ""

        def request(action, body=None, raw=False):
            nonlocal token
            req = urllib.request.Request(url + "action=" + action)
            if body is not None:
                req.add_header("Content-Type", "application/json")
                req.add_header("X-CSRF-Token", token)
                req.data = json.dumps(body).encode()
            with opener.open(req, timeout=30) as resp:
                response = resp.read()
            if raw:
                return response
            payload = json.loads(response)
            token = payload.get("meta", {}).get("csrf", token)
            return payload

        for attempt in range(60):
            try:
                status = request("session")
                break
            except (urllib.error.URLError, ConnectionError):
                if attempt == 59:
                    raise
                time.sleep(1)
        assert not status["meta"]["installed"]
        request("install", {"key": secret, "username": "Forum Admin", "password": secret, "examples": True})
        compose("exec", "-T", "forum", "php", "/var/www/bin/diagnostic.php", capture=False)
        request("logout", {})
        request("login", {"username": "forum admin", "password": secret})
        request("x_home_note", {"text": "Bienvenue à tous !", "published": True})
        home = request("home")["data"]
        assert home["home_note"] == "Bienvenue à tous !"
        fid = home["forums"][0]["id"]
        result = request("create", {"id": fid, "title": "Compatibilité Forumtest",
                                    "body": "C'est un essai à restaurer.",
                                    "files": [{"name": "binaire.zip", "data": "UEsDBAD/XA=="}]})["data"]
        tid, pid = result["id"], result["post_id"]
        hits = request("plus&tab=search&q=forumtest")["data"]["topics"]
        assert any(int(row["id"]) == int(tid) for row in hits)
        post = request("topic&id=" + str(tid))["data"]["posts"][0]
        attachment = request("stream&format=file&id=" + str(post["files"][0]["id"]), raw=True)
        assert attachment == b"PK\x03\x04" + bytes([0, 255, 92])
        request("x_edit_post", {"id": pid, "topic_id": tid, "body": "Texte révisé",
                                "original_body": post["body"]})
        request("presence", {"place": "topic", "id": tid})
        assert request("presence&place=topic&id=" + str(tid))["data"]["online"]
        dump = request("stream&format=sqlzip", raw=True)
        with zipfile.ZipFile(io.BytesIO(dump)) as archive:
            script = archive.read("vision-power-board.sql")
        if engine == "pgsql":
            database(b"CREATE DATABASE restored OWNER board ENCODING 'UTF8';", "postgres")
        else:
            database(b"CREATE DATABASE restored CHARACTER SET utf8mb4;", "mysql")
        database(script, "restored")
        check = ("SELECT body FROM rb_posts WHERE id=" + str(int(pid)) + ";").encode()
        assert database(check, "restored").strip().decode() == "Texte révisé"
        encoding = "encode(bytes,'hex')" if engine == "pgsql" else "HEX(bytes)"
        assert database(("SELECT " + encoding + " FROM rb_files ORDER BY id DESC LIMIT 1;").encode(),
                        "restored").strip().lower() == b"504b030400ff5c"
        assert database(b"SELECT COUNT(*) FROM rb_live_sessions;", "restored").strip() == b"0"
        database(b"INSERT INTO rb_categories(title,position) VALUES ('Apres restauration',2000);", "restored")
        print(engine + " OK", flush=True)
    finally:
        # Nom de projet aléatoire : seuls les services et volumes créés pour cet essai sont retirés.
        compose("down", "-v", "--remove-orphans", capture=False)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("engines", nargs="*", metavar="MOTEUR", help="mysql, mariadb ou pgsql")
    args = parser.parse_args()
    for selected in args.engines or ENGINES:
        if selected not in ENGINES:
            parser.error("Moteur inconnu : " + selected)
        smoke(selected)
