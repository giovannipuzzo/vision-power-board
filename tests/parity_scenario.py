"""Scénario fonctionnel complet, rejoué à l'identique sur chaque moteur. Python 3.9+.

Chaque réponse de l'API est enregistrée après normalisation (dates, durées, jetons).
Deux moteurs doivent produire le même journal :

    python tests/parity_scenario.py mysql pgsql mongodb
    python tests/parity_scenario.py --compare tests/out/mysql.json tests/out/mongodb.json
    python tests/parity_scenario.py --migrate mysql     # copie le forum MySQL vers MongoDB et compare les lectures
"""
import argparse
import base64
import hashlib
import http.cookiejar
import json
import os
import re
import secrets
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / "tests" / "out"
ENGINES = {"mysql": "compose.yaml", "mariadb": "compose.mariadb.yaml",
           "pgsql": "compose.postgresql.yaml", "mongodb": "compose.mongodb.yaml"}

# Champs qui dépendent de l'heure d'exécution ou d'un tirage aléatoire, et format de sauvegarde propre au moteur (SQL ou JSON).
VOLATILE = re.compile(r"(_at|_seen|^when$|^expires$|^until$|cache_build_ms|index_cache|cache_expires|^csrf$|^challenge$|^month$|^last_at$|^color$|^backup_format$)")
DATE_TEXT = re.compile(r"\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2}| UTC)?|[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} [+-]\d{4}")
TIMING_TEXT = re.compile(r"\d[\d  ,.]* ms|&lt; 0,01 ms")


def normalize(value, key=""):
    if isinstance(value, dict):
        return {k: normalize(v, k) for k, v in sorted(value.items()) if not VOLATILE.search(k)}
    if isinstance(value, list):
        return [normalize(v, key) for v in value]
    if isinstance(value, bool) or value is None:
        return value
    if isinstance(value, (int, float)):
        return value
    if isinstance(value, str) and re.fullmatch(r"-?\d{1,15}", value):
        return int(value)  # MySQL renvoie certaines sommes sous forme de texte.
    if isinstance(value, str):
        value = re.sub(r"https?://127\.0\.0\.1:\d+", "<base>", value)
        return TIMING_TEXT.sub("<ms>", DATE_TEXT.sub("<date>", value))
    return value


class Client:
    def __init__(self, base, name):
        self.base, self.name, self.token = base, name, ""
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def call(self, action, body=None, raw=False):
        req = urllib.request.Request(self.base + "api.php?action=" + urllib.parse.quote(action, safe="&=_-.,"))
        if body is not None:
            req.add_header("Content-Type", "application/json")
            req.add_header("X-CSRF-Token", self.token)
            req.data = json.dumps(body).encode()
        try:
            with self.opener.open(req, timeout=60) as resp:
                status, data = resp.status, resp.read()
        except urllib.error.HTTPError as err:
            status, data = err.code, err.read()
        if raw:
            return status, data
        payload = json.loads(data)
        self.token = payload.get("meta", {}).get("csrf", self.token)
        return status, payload


class Scenario:
    def __init__(self, base, secret):
        self.base, self.secret, self.log = base, secret, []
        self.anon = Client(base, "invité")
        self.admin = Client(base, "admin")

    def record(self, label, client, action, body=None, expect=None):
        status, payload = client.call(action, body)
        if expect is not None and status != expect:
            raise AssertionError(f"{label}: statut {status} au lieu de {expect} : {payload}")
        entry = {"step": label, "who": client.name, "status": status}
        if payload.get("ok"):
            entry["data"] = normalize(payload.get("data"))
            meta = payload.get("meta")
            if meta:
                entry["meta"] = normalize({k: v for k, v in meta.items() if k in ("me", "pm", "localmod", "theme", "installed")})
        else:
            entry["message"] = payload.get("message")
        self.log.append(entry)
        return payload.get("data")

    def raw(self, label, client, action):
        status, data = client.call(action, raw=True)
        text = data.decode("utf-8", "replace") if not action.startswith("stream&format=file") else hashlib.sha256(data).hexdigest()
        if "format=pm" in action:
            text = json.dumps(normalize(json.loads(text)), ensure_ascii=False, sort_keys=True)
        self.log.append({"step": label, "who": client.name, "status": status, "text": normalize(text)})
        return data

    def run(self):
        a, s = self.anon, self.secret
        self.record("session initiale", a, "session")
        self.admin.call("session")
        self.record("installation", self.admin, "install", {"key": s, "username": "Forum Admin", "password": s, "examples": True}, 200)
        self.record("sécurité sans défi", self.admin, "x_security", {"captcha": False, "qa": False, "question": "Deux plus trois ?", "answer": "5",
                    "blacklist": "", "ips": "", "threshold": 4, "flood": 0}, 200)
        for label, action in [("index", "home"), ("membres", "members"), ("profil 3", "member&id=3"), ("rubrique 4", "forum&id=4"),
                              ("sujet 7", "topic&id=7"), ("sujet 7 dernière page", "topic&id=7&page=last"), ("catégorie 2", "category&id=2"),
                              ("recherche simple", "search&q=pixel"), ("recherche avancée", "plus&tab=search&q=souvenirs"),
                              ("recherche auteur", "plus&tab=search&author=luna"), ("hub", "plus&tab=hub"), ("en ligne", "plus&tab=online"),
                              ("calendrier", "plus&tab=calendar&month=2026-12")]:
            self.record(label, a, action)
        self.raw("lofi", a, "stream&format=lofi")
        self.raw("lofi sujet", a, "stream&format=lofi&id=5")
        self.raw("rss", a, "stream&format=rss")
        self.raw("atom", a, "stream&format=atom")

        alice, bruno = Client(self.base, "alice"), Client(self.base, "bruno")
        for c, name in [(alice, "Alice Test"), (bruno, "Bruno Test")]:
            c.call("session")
            self.record("inscription " + name, c, "register", {"username": name, "password": s, "captcha": "", "answer": ""}, 200)
        self.record("pseudo déjà pris", Client(self.base, "doublon"), "session")
        dup = Client(self.base, "doublon")
        dup.call("session")
        self.record("inscription doublon", dup, "register", {"username": "alice test", "password": s}, 409)
        self.record("mauvais mot de passe", dup, "login", {"username": "Alice Test", "password": "x" * 12}, 401)

        created = self.record("nouveau sujet avec sondage", alice, "create",
                              {"id": 3, "title": "Sujet de parité", "body": "Premier message [b]gras[/b]",
                               "options": "Oui\nNon", "files": [{"name": "notes.zip", "data": base64.b64encode(b"PK\x03\x04bonjour\x00\xff").decode()}]}, 200)
        tid = created["id"]
        self.record("fausse image refusée", alice, "create",
                    {"id": 3, "title": "Image piégée", "body": "Essai",
                     "files": [{"name": "photo.png", "data": base64.b64encode(b"<html><script>alert(1)</script>").decode()}]}, 422)
        first_post = created["post_id"]
        reply = self.record("réponse de bruno", bruno, "reply", {"id": tid, "body": "Réponse de Bruno", "files": []}, 200)
        bruno_post = reply["post_id"]
        self.record("bruno suit le sujet", bruno, "follow", {"id": tid, "value": True}, 200)
        self.record("réponse d'alice", alice, "reply", {"id": tid, "body": "Merci Bruno", "files": []}, 200)
        topic = self.record("sujet de parité", bruno, "topic&id=" + str(tid))
        option = topic["choices"][0]["id"]
        self.record("vote de bruno", bruno, "vote", {"id": tid, "option": option}, 200)
        self.record("double vote", bruno, "vote", {"id": tid, "option": option}, 409)
        self.record("karma", bruno, "x_karma", {"id": first_post, "value": True}, 200)
        self.record("favori", bruno, "x_bookmark", {"id": first_post, "value": True}, 200)
        self.record("karma sur soi", alice, "x_karma", {"id": first_post, "value": True}, 422)
        self.record("sujet vu par bruno", bruno, "topic&id=" + str(tid))
        self.record("pièce jointe", alice, "topic&id=" + str(tid) + "&post=" + str(first_post))
        files = topic["posts"][0]["files"]
        self.raw("téléchargement", bruno, "stream&format=file&id=" + str(files[0]["id"]))
        for label, action in [("notifications", "plus&tab=notices"), ("favoris", "plus&tab=bookmarks"), ("pouls", "plus&tab=pulse"),
                              ("sujets suivis", "following")]:
            self.record(label + " bruno", bruno, action)

        self.record("message privé", alice, "x_pm", {"recipient": "bruno test", "body": "Salut Bruno"}, 200)
        self.record("réponse privée", bruno, "x_pm", {"recipient": "Alice Test", "body": "Salut Alice"}, 200)
        self.record("boîte de réception", bruno, "plus&tab=inbox")
        self.record("conversation", bruno, "plus&tab=inbox&peer=" + str(alice_id(self, alice)))
        self.record("notifications après mp", bruno, "plus&tab=notices")
        self.record("notifications lues", bruno, "x_read_notifications", {}, 200)
        self.raw("export mp", alice, "stream&format=pm")

        self.record("signalement", alice, "report", {"id": bruno_post, "reason": "Message à vérifier"}, 200)
        self.record("signalement doublon", alice, "report", {"id": bruno_post, "reason": "Encore"}, 409)
        reports = self.record("signalements ouverts", self.admin, "admin&tab=reports")
        self.record("traitement", self.admin, "resolve", {"id": reports["reports"][0]["id"]}, 200)
        self.record("signalements traités", self.admin, "admin&tab=reports&state=done")

        added = self.record("nouvelle rubrique", self.admin, "add_forum", {"title": "Archives", "description": "Anciens sujets",
                            "category": "new", "category_title": "Coulisses"}, 200)
        trash = added["id"]
        forums = self.record("panneau rubriques", self.admin, "admin&tab=forums")
        new_cat = [c for c in forums["categories"] if c["title"] == "Coulisses"][0]["id"]
        self.record("modifier catégorie", self.admin, "edit_category", {"id": new_cat, "title": "Coulisses du forum", "position": 50}, 200)
        self.record("modifier rubrique", self.admin, "edit_forum", {"id": trash, "title": "Corbeille", "description": "Sujets retirés",
                    "category": new_cat, "position": 60}, 200)
        self.record("règle corbeille", self.admin, "x_rule", {"id": trash, "parent": 0, "type": "trash", "redirect": "", "read": "", "write": "",
                    "mods": "", "template": ""}, 200)
        self.record("règle modérateur", self.admin, "x_rule", {"id": 3, "parent": 0, "type": "forum", "redirect": "", "read": "", "write": "",
                    "mods": "Bruno Test", "template": "compact", "edit_posts": True, "delete_posts": True}, 200)
        self.record("règles", self.admin, "plus&tab=rules&fid=3")
        self.record("groupe modérateur", self.admin, "set_role", {"id": alice_id(self, alice), "role": "moderator"}, 200)
        self.record("groupe membre", self.admin, "set_role", {"id": alice_id(self, alice), "role": "member"}, 200)
        self.record("groupe supplémentaire", self.admin, "x_groups", {"username": "Alice Test", "groups": "VIP"}, 200)
        self.record("avertissement", self.admin, "x_discipline", {"username": "Alice Test", "mode": "warn", "reason": "Rappel amical"}, 200)
        self.record("méta bruno modérateur local", bruno, "session")

        self.record("fermeture", bruno, "moderate", {"id": tid, "field": "locked", "value": True}, 200)
        self.record("réponse refusée", alice, "reply", {"id": tid, "body": "Encore moi", "files": []}, 409)
        self.record("réouverture", bruno, "moderate", {"id": tid, "field": "locked", "value": False}, 200)
        self.record("épingle", self.admin, "moderate", {"id": tid, "field": "pinned", "value": True}, 200)
        self.record("important", self.admin, "x_important", {"id": tid, "value": True}, 200)
        self.record("solution", alice, "x_solve", {"id": tid, "post": bruno_post}, 200)
        self.record("rubrique 3 après réglages", alice, "forum&id=3")
        self.record("modifier message", bruno, "x_edit_post", {"topic_id": tid, "id": bruno_post, "body": "Réponse révisée",
                    "original_body": "Réponse de Bruno"}, 200)
        self.record("modifier version périmée", bruno, "x_edit_post", {"topic_id": tid, "id": bruno_post, "body": "x",
                    "original_body": "Réponse de Bruno"}, 409)
        split = self.record("scission", self.admin, "x_split", {"id": tid, "posts": str(bruno_post), "title": "Sujet détaché"}, 200)
        self.record("sujet détaché", alice, "topic&id=" + str(split["id"]))
        self.record("déplacement avec trace", self.admin, "move_topic", {"id": split["id"], "forum": 5, "shadow": True}, 200)
        self.record("rubrique 3 avec trace", alice, "forum&id=3")
        self.record("corbeille", self.admin, "x_trash", {"id": split["id"]}, 200)
        self.record("rubrique corbeille", self.admin, "forum&id=" + str(trash))
        self.record("restauration", self.admin, "x_restore", {"id": split["id"]}, 200)
        self.record("archivage", self.admin, "x_archive", {"id": tid, "value": True}, 200)
        self.record("réponse archivée", alice, "reply", {"id": tid, "body": "Archivé ?", "files": []}, 409)
        self.record("désarchivage", self.admin, "x_archive", {"id": tid, "value": False}, 200)

        lone = self.record("sujet à supprimer", alice, "create", {"id": 6, "title": "Sujet éphémère", "body": "Seul message", "options": "", "files": []}, 200)
        self.record("supprimer dernier sans confirmation", self.admin, "x_delete_post", {"topic_id": lone["id"], "id": lone["post_id"],
                    "original_body": "Seul message"}, 409)
        self.record("supprimer dernier", self.admin, "x_delete_post", {"topic_id": lone["id"], "id": lone["post_id"],
                    "original_body": "Seul message", "confirm_last": True}, 200)
        self.record("sujet supprimé", alice, "topic&id=" + str(lone["id"]))
        extra = self.record("réponse à supprimer", alice, "reply", {"id": tid, "body": "À effacer", "files": []}, 200)
        self.record("supprimer réponse", bruno, "x_delete_post", {"topic_id": tid, "id": extra["post_id"], "original_body": "À effacer"}, 200)

        self.record("événement", alice, "x_event", {"date": "2026-12-24", "title": "Réveillon", "details": "Soirée rétro"}, 200)
        self.record("calendrier décembre", alice, "plus&tab=calendar&month=2026-12")
        self.record("import json", self.admin, "x_import", {"forum": 6, "format": "json",
                    "records": json.dumps([{"title": "Import un", "body": "Corps un"}, {"title": "Import deux", "body": "Corps deux"}])}, 200)
        self.record("import doublon", self.admin, "x_import", {"forum": 6, "format": "json",
                    "records": json.dumps([{"title": "Import un", "body": "Corps un"}, {"title": "Import deux", "body": "Corps deux"}])}, 409)
        self.record("import csv", self.admin, "x_import", {"forum": 7, "format": "csv", "records": "title,body\nCSV un,Ligne un\n"}, 200)
        self.record("maintenance", self.admin, "x_maintain", {"forum": 3, "days": 1, "mode": "archive", "confirm": "CONFIRMER"}, 200)
        self.record("rubrique 6 après import", alice, "forum&id=6")
        self.record("thème", self.admin, "x_theme", {"accent": "#225588", "template": "classic", "lang": "fr", "smileys": "classic",
                    "fields": "Ville, Site personnel", "codes": "", "packs": "", "groups": "VIP, Rédaction", "plugins": "rank"}, 200)
        self.record("note d'accueil", self.admin, "x_home_note", {"text": "Bienvenue à tous !", "published": True}, 200)
        self.record("profil", alice, "x_profile", {"email": "alice@example.org", "avatar": "chat", "signature": "Alice",
                    "custom0": "Liège", "custom1": "", "mail": True}, 200)
        self.record("code faux", alice, "x_verify", {"code": "00000000"}, 422)
        self.record("mon profil", alice, "plus&tab=profile")
        self.record("profil public", bruno, "member&id=" + str(alice_id(self, alice)))

        for label, client, body in [("présence alice", alice, {"place": "topic", "id": tid}), ("présence bruno", bruno, {"place": "forum", "id": 3}),
                                    ("présence admin", self.admin, {"place": "category", "id": 2})]:
            self.record(label, client, "presence", body, 200)
        self.record("en ligne sujet", bruno, "presence&place=topic&id=" + str(tid))
        self.record("en ligne", alice, "plus&tab=online")
        self.record("tout lu", alice, "mark", {}, 200)
        self.record("index après lecture", alice, "home")
        self.record("index bruno", bruno, "home")
        self.record("recherche non lus", bruno, "plus&tab=search&unread=1&forum=3")
        self.record("recherche depuis", bruno, "plus&tab=search&since=2020-01-01&author=Alice Test")

        for tab in ["dashboard", "forums", "people", "reports", "log"]:
            self.record("panneau " + tab, self.admin, "admin&tab=" + tab)
        self.record("filtre membres", self.admin, "admin&tab=people&q=test")
        for tab in ["security", "appearance", "data"]:
            self.record("services " + tab, self.admin, "plus&tab=" + tab)
        self.record("index invité final", self.anon, "home")
        self.record("annuaire final", self.anon, "members")
        self.raw("lofi final", self.anon, "stream&format=lofi")
        self.raw("rss final", self.anon, "stream&format=rss")
        self.record("déconnexion", alice, "logout", {}, 200)
        self.record("après déconnexion", alice, "session")
        self.record("connexion", alice, "login", {"username": "ALICE TEST", "password": s}, 200)
        return self.log


def alice_id(scenario, alice):
    return alice.call("session")[1]["meta"]["me"]["id"]


def read_only(base, secret):
    """Lectures sans effet sur les données affichées, rejouées avant et après une restauration ou une migration."""
    scenario = Scenario(base, secret)
    admin, alice = scenario.admin, Client(base, "alice")
    for client, name in [(admin, "Forum Admin"), (alice, "Alice Test")]:
        client.call("session")
        scenario.record("connexion " + name, client, "login", {"username": name, "password": secret}, 200)
    a = scenario.anon
    for label, action in [("index", "home"), ("membres", "members"), ("profil 3", "member&id=3"), ("rubrique 3", "forum&id=3"),
                          ("rubrique 4", "forum&id=4"), ("sujet 1", "topic&id=1"), ("sujet 7", "topic&id=7"), ("catégorie 2", "category&id=2"),
                          ("recherche simple", "search&q=pixel"), ("recherche avancée", "plus&tab=search&q=souvenirs"),
                          ("recherche auteur", "plus&tab=search&author=luna"), ("calendrier", "plus&tab=calendar&month=2026-12")]:
        scenario.record(label, a, action)
    for label, action in [("messagerie", "plus&tab=inbox"), ("notifications", "plus&tab=notices"), ("favoris", "plus&tab=bookmarks"),
                          ("profil", "plus&tab=profile"), ("sujets suivis", "following")]:
        scenario.record(label, alice, action)
    for tab in ["dashboard", "forums", "people", "reports", "log"]:
        scenario.record("panneau " + tab, admin, "admin&tab=" + tab)
    for tab in ["rules", "security", "appearance"]:
        scenario.record("services " + tab, admin, "plus&tab=" + tab)
    scenario.raw("lofi", a, "stream&format=lofi")
    scenario.raw("rss", a, "stream&format=rss")
    return scenario.log, admin


class Stack:
    """Une pile Docker Compose éphémère : base de données et forum."""

    def __init__(self, engine, secret):
        self.engine = engine
        self.env = dict(os.environ, DB_NAME="forum_test", DB_USER="board", DB_PASSWORD=secret,
                        DB_ADMIN_PASSWORD=secret, INSTALL_KEY=secret, FORUM_PORT="0")
        self.prefix = ["docker", "compose", "-p", "vpb-parity-" + secrets.token_hex(6), "-f", ENGINES[engine]]

    def compose(self, *args, capture=True):
        return subprocess.run(self.prefix + list(args), cwd=ROOT, env=self.env, check=True,
                              stdout=subprocess.PIPE if capture else None).stdout

    def __enter__(self):
        self.compose("up", "-d", "--build", "forum", capture=False)
        self.base = "http://" + self.compose("port", "forum", "80").decode().strip() + "/"
        probe = Client(self.base, "sonde")
        for attempt in range(90):
            try:
                probe.call("session")
                break
            except (urllib.error.URLError, ConnectionError):
                if attempt == 89:
                    raise
                time.sleep(1)
        return self

    def __exit__(self, *exc):
        self.compose("down", "-v", "--remove-orphans", capture=False)

    def php(self, *args):
        self.compose("exec", "-T", "forum", "php", *args, capture=False)


def save(name, log):
    OUT.mkdir(exist_ok=True)
    target = OUT / (name + ".json")
    target.write_text(json.dumps(log, ensure_ascii=False, indent=1), "utf-8")
    print(name + " : " + str(len(log)) + " étapes enregistrées dans " + str(target.relative_to(ROOT)), flush=True)


def same(label, before, after):
    differences = sum(1 for x, y in zip(before, after) if x != y) + abs(len(before) - len(after))
    if differences:
        raise AssertionError(f"{label} : {differences} lecture(s) différente(s), voir tests/out.")
    print(label + " : lectures identiques (" + str(len(before)) + ").", flush=True)


def run_engine(engine, migrate=False):
    secret = secrets.token_hex(18)
    with Stack(engine, secret) as stack:
        save(engine, Scenario(stack.base, secret).run())
        stack.php("/var/www/bin/diagnostic.php")
        if engine == "mongodb":
            # Sauvegarde JSON téléchargée par l'administration, puis restaurée par-dessus le forum.
            admin = Client(stack.base, "admin")
            admin.call("session")
            admin.call("login", {"username": "Forum Admin", "password": secret})
            status, archive = admin.call("stream&format=jsonzip", raw=True)
            if status != 200 or not archive.startswith(b"PK"):
                raise AssertionError(f"sauvegarde JSON : statut {status}")
            (OUT / "mongodb-backup.zip").write_bytes(archive)
            before, _ = read_only(stack.base, secret)
            save("mongodb-avant-restauration", before)
            stack.compose("cp", str(OUT / "mongodb-backup.zip"), "forum:/tmp/backup.zip", capture=False)
            stack.php("/var/www/bin/restore.php", "/tmp/backup.zip", "--replace")
            after, _ = read_only(stack.base, secret)
            save("mongodb-apres-restauration", after)
            same("Sauvegarde JSON puis restauration", before, after)
            return
        reads, _ = read_only(stack.base, secret)
        save(engine + "-lectures", reads)
        stack.php("/var/www/bin/sql-to-mongo.php", "/tmp/forum.zip")
        stack.compose("cp", "forum:/tmp/forum.zip", str(OUT / (engine + "-export.zip")), capture=False)
    if migrate:
        # Le forum SQL exporté est restauré dans une base MongoDB neuve, puis relu de la même façon.
        with Stack("mongodb", secrets.token_hex(18)) as target:
            target.compose("cp", str(OUT / (engine + "-export.zip")), "forum:/tmp/forum.zip", capture=False)
            target.php("/var/www/bin/restore.php", "/tmp/forum.zip")
            migrated, _ = read_only(target.base, secret)
            save(engine + "-vers-mongodb-lectures", migrated)
            same("Migration " + engine + " vers MongoDB", reads, migrated)


def compare(left, right):
    a = normalize(json.loads(Path(left).read_text("utf-8")))
    b = normalize(json.loads(Path(right).read_text("utf-8")))
    differences = 0
    for i, (x, y) in enumerate(zip(a, b)):
        if x != y:
            differences += 1
            print(f"--- étape {i} « {x.get('step')} » ({x.get('who')})")
            print("  " + Path(left).stem + " : " + json.dumps(x, ensure_ascii=False)[:1500])
            print("  " + Path(right).stem + " : " + json.dumps(y, ensure_ascii=False)[:1500])
    if len(a) != len(b):
        differences += 1
        print(f"Nombre d'étapes différent : {len(a)} / {len(b)}")
    print(f"{differences} différence(s) sur {max(len(a), len(b))} étapes.")
    return differences

if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("engines", nargs="*", metavar="MOTEUR")
    parser.add_argument("--compare", nargs=2, metavar=("A", "B"))
    parser.add_argument("--migrate", action="store_true", help="copier aussi chaque forum SQL vers MongoDB et comparer les lectures")
    args = parser.parse_args()
    if args.compare:
        sys.exit(1 if compare(*args.compare) else 0)
    for selected in args.engines or ["mysql"]:
        if selected not in ENGINES:
            parser.error("Moteur inconnu : " + selected)
        run_engine(selected, args.migrate)
