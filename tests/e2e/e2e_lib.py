"""Shared helpers for the end-to-end tests (HTTP with a logged-in admin, WP-CLI in the container)."""
import http.client
import http.cookiejar
import json
import os
import re
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request

HOST, PORT = "127.0.0.1", 8089
SITE = f"localhost:{PORT}"
BASE = f"http://{HOST}:{PORT}"
COMPOSE = ["docker", "compose", "-f", os.path.join(os.path.dirname(os.path.abspath(__file__)), "docker-compose.yml")]

failures = []


def check(label, cond, extra=""):
    print(("PASS " if cond else "FAIL ") + label + (f"  [{extra}]" if extra else ""), flush=True)
    if not cond:
        failures.append(label)


def wp(*args, check_rc=True):
    cmd = COMPOSE + ["exec", "-T", "-u", "www-data", "-e", "WP_CLI_CACHE_DIR=/tmp/wpcli", "wp", "wp", *args]
    p = subprocess.run(cmd, capture_output=True, text=True)
    if check_rc and p.returncode != 0 and "Error:" in p.stderr and "not found" not in p.stderr and "Could not get" not in p.stderr:
        raise RuntimeError(f"wp {' '.join(args)[:80]} failed: {p.stderr.strip()[:300]}")
    return p.stdout.strip()


def wp_eval(code):
    return wp("eval", code, "--user=admin")


def flag(name, on):
    path = f"/var/www/html/wp-content/e2e-{name}.flag"
    action = ["touch", path] if on else ["rm", "-f", path]
    subprocess.run(COMPOSE + ["exec", "-T", "-u", "www-data", "wp", *action], check=True)


class _SameHostRedirect(urllib.request.HTTPRedirectHandler):
    """WordPress redirects to the site URL (localhost); keep talking to the same host so cookies apply."""

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return super().redirect_request(req, fp, code, msg, headers, newurl.replace(f"http://{SITE}", BASE))


class Session:
    """A cookie-jar HTTP session (logged in or anonymous)."""

    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), _SameHostRedirect())
        self.jar.set_cookie(http.cookiejar.Cookie(0, "wordpress_test_cookie", "WP Cookie check", None, False, HOST, True, False, "/", True, False, None, False, None, None, {}))

    def req(self, path, data=None, headers=None, raw_body=None):
        body = raw_body if raw_body is not None else (urllib.parse.urlencode(data).encode() if data is not None else None)
        h = {"Host": SITE}
        h.update(headers or {})
        r = urllib.request.Request(BASE + path, data=body, headers=h)
        try:
            with self.opener.open(r, timeout=200) as resp:
                return resp.status, resp.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as e:
            return e.code, e.read().decode("utf-8", "replace")

    def login(self, user="admin", password="admin"):
        self.req("/wp-login.php", {"log": user, "pwd": password, "wp-submit": "Log In", "testcookie": "1", "redirect_to": BASE + "/wp-admin/"})

    def admin_html(self, query, must_contain=None):
        for _ in range(6):
            status, html = self.req("/wp-admin/admin.php?" + query)
            if status == 200 and (must_contain is None or must_contain in html):
                return html
            self.login()
            time.sleep(2)
        return html

    def form_nonce(self, html, action):
        m = re.search(r'name="action" value="' + re.escape(action) + r'">\s*<input type="hidden" id="_wpnonce" name="_wpnonce" value="([a-f0-9]+)"', html)
        return m.group(1) if m else None

    def post_admin(self, fields):
        return self.req("/wp-admin/admin-post.php", fields)

    def ajax(self, fields):
        status, body = self.req("/wp-admin/admin-ajax.php", fields)
        try:
            return json.loads(body)
        except ValueError:
            return {"raw": body[:300], "status": status}


def raw(method, path, headers=None):
    """Request without following redirects: (status, location-without-host, cache-control, headers)."""
    conn = http.client.HTTPConnection(HOST, PORT, timeout=60)
    h = {"Host": SITE}
    h.update(headers or {})
    conn.request(method, path, headers=h)
    resp = conn.getresponse()
    resp.read()
    loc = (resp.getheader("Location") or "").replace(f"http://{SITE}", "")
    return resp.status, loc, resp.getheader("Cache-Control") or "", dict(resp.getheaders())


def registry_row(path):
    out = wp("eval", 'global $wpdb; $r = $wpdb->get_row($wpdb->prepare("SELECT path, method, state, enabled, status, target, term_ids, hits FROM {$wpdb->prefix}wc_deleted_product_urls WHERE path_hash = %s", md5(wcdpr_normalize("' + path + '")))); echo wp_json_encode($r);')
    return json.loads(out) if out and out != "null" else None


def registry_count():
    return int(wp("eval", 'global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wc_deleted_product_urls");') or 0)
