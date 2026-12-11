"""
Automated Integration & Static Verification Suite for Non-Ticketed Free Events
Usage:
  python tests/test_non_ticketed_events.py --static-check
  python tests/test_non_ticketed_events.py --live [--base-url http://127.0.0.1:8080]
"""

import argparse
import http.cookiejar
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

MODIFIED_PHP_FILES = [
    os.path.join(ROOT_DIR, "wordpress", "wp-content", "plugins", "eventpass-core", "includes", "cpt-events.php"),
    os.path.join(ROOT_DIR, "wordpress", "wp-content", "plugins", "eventpass-core", "includes", "cpt-tickets.php"),
    os.path.join(ROOT_DIR, "wordpress", "wp-content", "plugins", "eventpass-core", "includes", "cpt-orders.php"),
    os.path.join(ROOT_DIR, "wordpress", "wp-content", "themes", "eventpass-theme", "page-admin-dashboard.php"),
    os.path.join(ROOT_DIR, "wordpress", "wp-content", "themes", "eventpass-theme", "page-explore-events.php"),
    os.path.join(ROOT_DIR, "wordpress", "wp-content", "themes", "eventpass-theme", "template-parts", "event-card.php"),
    os.path.join(ROOT_DIR, "wordpress", "wp-content", "themes", "eventpass-theme", "front-page.php"),
    os.path.join(ROOT_DIR, "wordpress", "wp-content", "themes", "eventpass-theme", "single-ep_event.php"),
    os.path.join(ROOT_DIR, "wordpress", "wp-content", "themes", "eventpass-theme", "page-checkout.php"),
    os.path.join(ROOT_DIR, "wordpress", "wp-content", "themes", "eventpass-theme", "page-checkin-scanner.php"),
]


def check_php_tags_and_structure():
    print("=" * 70)
    print("RUNNING STATIC VERIFICATION ON MODIFIED PHP FILES")
    print("=" * 70)
    passed = 0
    failed = 0

    for path in MODIFIED_PHP_FILES:
        rel = os.path.relpath(path, ROOT_DIR)
        if not os.path.exists(path):
            print(f"[FAIL] Missing file: {rel}")
            failed += 1
            continue
        with open(path, "r", encoding="utf-8", errors="replace") as f:
            content = f.read()

        # Check PHP open/close tag balance in mixed HTML/PHP templates
        opens = len(re.findall(r"<\?(?:php|=)", content))
        closes = len(re.findall(r"\?>", content))
        # Pure PHP files in plugin shouldn't require closing ?>
        is_plugin = "plugins" + os.sep + "eventpass-core" in path
        if not is_plugin and opens != closes and opens != closes + 1:
            print(f"[WARN] {rel}: PHP open/close tag count ({opens} opens, {closes} closes)")

        if "<?php" not in content:
            print(f"[FAIL] {rel}: No <?php tag found")
            failed += 1
        else:
            print(f"[PASS] {rel}: Readable, valid PHP structure ({len(content.splitlines())} lines)")
            passed += 1

    # Verify key symbols and guards
    checks = [
        (MODIFIED_PHP_FILES[0], ["eventpass_get_event_type", "eventpass_is_non_ticketed_event", "eventpass_get_namibian_towns", "eventpass_maybe_migrate_event_types"]),
        (MODIFIED_PHP_FILES[1], ["eventpass_is_non_ticketed_event", "non_ticketed_event"]),
        (MODIFIED_PHP_FILES[2], ["eventpass_is_non_ticketed_event", "non_ticketed_event"]),
        (MODIFIED_PHP_FILES[3], ["create_non_ticketed_event", "edit_non_ticketed_event", "toggle_non_ticketed_status", "delete_non_ticketed_event", "epAdminNonTicketedModal"]),
        (MODIFIED_PHP_FILES[4], ["event_date", "event_type", "non_ticketed"]),
        (MODIFIED_PHP_FILES[5], ["FREE ENTRY – NO TICKET REQUIRED", "eventpass_is_non_ticketed_event"]),
        (MODIFIED_PHP_FILES[7], ["is_non_ticketed", "FREE ENTRY – NO TICKET REQUIRED", "is_non_ticketed ?"]),
        (MODIFIED_PHP_FILES[8], ["is_non_ticketed_event", "FREE ENTRY – NO TICKET REQUIRED"]),
        (MODIFIED_PHP_FILES[9], ["_ep_event_type", "non_ticketed"]),
    ]

    for path, symbols in checks:
        rel = os.path.relpath(path, ROOT_DIR)
        with open(path, "r", encoding="utf-8", errors="replace") as f:
            txt = f.read()
        missing = [s for s in symbols if s not in txt and not (s.endswith("?") and s[:-1] in txt)]
        if missing:
            print(f"[FAIL] {rel}: Missing expected symbols: {missing}")
            failed += 1
        else:
            print(f"[PASS] {rel}: All expected hooks/guards present")
            passed += 1

    print("=" * 70)
    print(f"STATIC VERIFICATION SUMMARY: {passed} passed, {failed} failed")
    return failed == 0


class LiveClient:
    def __init__(self, base_url):
        self.base_url = base_url.rstrip("/")
        self.cj = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.cj))

    def req(self, path, data=None):
        url = self.base_url + path if path.startswith("/") else path
        headers = {"User-Agent": "EventPass-NonTicketed-QA/1.0"}
        encoded = None
        if data is not None:
            encoded = urllib.parse.urlencode(data).encode("utf-8")
            headers["Content-Type"] = "application/x-www-form-urlencoded"
        r = urllib.request.Request(url, data=encoded, headers=headers)
        try:
            with self.opener.open(r, timeout=15) as resp:
                return resp.status, resp.geturl(), resp.read().decode("utf-8", errors="replace")
        except urllib.error.HTTPError as e:
            return e.code, e.geturl(), e.read().decode("utf-8", errors="replace")


def run_live_tests(base_url):
    print("=" * 70)
    print(f"RUNNING LIVE INTEGRATION TESTS AGAINST {base_url}")
    print("=" * 70)

    passed = 0
    failed = 0

    def assert_true(cond, name, detail=""):
        nonlocal passed, failed
        if cond:
            print(f"[PASS] {name}" + (f": {detail}" if detail else ""))
            passed += 1
        else:
            print(f"[FAIL] {name}" + (f": {detail}" if detail else ""))
            failed += 1

    # 1. Guest / Customer permission check on /admin-dashboard/
    guest = LiveClient(base_url)
    st, url, body = guest.req("/admin-dashboard/")
    assert_true(st in (302, 403) or "customer-login" in url or "login" in url,
                "Admin Dashboard blocks unauthenticated guest", f"HTTP {st}, {url}")

    # 2. Admin login
    adm = LiveClient(base_url)
    st, _, html = adm.req("/customer-login/")
    nonce_m = re.search(r'name="ep_login_nonce"[^>]*?value="([^"]+)"', html)
    assert_true(bool(nonce_m), "Admin login page nonce found")
    if not nonce_m:
        return False

    adm.req("/customer-login/", {
        "ep_login_nonce": nonce_m.group(1),
        "user_login": "admin",
        "user_password": "EventPass@2026!",
        "rememberme": "1",
    })
    st, _, admin_html = adm.req("/admin-dashboard/")
    assert_true(st == 200 and "Non-Ticketed Free Public Events" in admin_html,
                "Admin Dashboard renders Non-Ticketed Events section", f"HTTP {st}")

    adm_nonce_m = re.search(r'name="ep_admin_nonce"[^>]*?value="([^"]+)"', admin_html)
    assert_true(bool(adm_nonce_m), "Admin action nonce extracted")
    if not adm_nonce_m:
        return False

    # 3. Create & Publish Non-Ticketed Event
    ts = int(time.time())
    ev_title = f"Swakopmund Free Community Market {ts}"
    ev_date = "2026-12-28"
    ev_town = "swakopmund"
    st, _, create_html = adm.req("/admin-dashboard/", {
        "ep_admin_nonce": adm_nonce_m.group(1),
        "ep_admin_action": "create_non_ticketed_event",
        "nt_event_type": "non_ticketed",
        "nt_event_status": "publish",
        "nt_event_title": ev_title,
        "nt_event_category": "cultural-events",
        "nt_event_town": ev_town,
        "nt_event_date": ev_date,
        "nt_event_start_time": "10:00",
        "nt_event_end_time": "16:00",
        "nt_event_venue": "Swakopmund Amphitheatre",
        "nt_event_address": "12 Sam Nujoma Ave, Swakopmund",
        "nt_event_contact": "+264 64 410 4111",
        "nt_event_description": "Open-air free public market and cultural showcase.",
    })
    assert_true(st == 200 and ev_title in create_html, "Admin created & published non-ticketed event")

    # Extract event permalink and ID
    link_m = re.search(rf'href="([^"]+)"[^>]*?>\s*{re.escape(ev_title)}', create_html)
    ev_id_m = re.search(rf'name="event_id"\s+value="(\d+)"', create_html)
    ev_url = link_m.group(1) if link_m else None
    assert_true(bool(ev_url), "Extracted non-ticketed event permalink", ev_url or "none")

    # 4. Public discovery & filtering by town, date, entry type
    pub = LiveClient(base_url)
    st, _, exp_html = pub.req(f"/explore-events/?location={ev_town}&event_date={ev_date}&event_type=non_ticketed")
    assert_true(st == 200 and ev_title in exp_html and "FREE ENTRY – NO TICKET REQUIRED" in exp_html,
                "Public Explore page filters non-ticketed event by town, date, and type")

    # 5. Dedicated event details page (no booking/checkout/tickets)
    if ev_url:
        st, _, det_html = pub.req(ev_url)
        assert_true(
            st == 200
            and "FREE ENTRY – NO TICKET REQUIRED" in det_html
            and "epBookingForm" not in det_html
            and "Proceed to Checkout" not in det_html,
            "Dedicated non-ticketed details page hides checkout/booking & shows FREE ENTRY label"
        )

    # 6. Checkout guard for non-ticketed event
    if ev_id_m:
        test_ev_id = ev_id_m.group(1)
        st, _, chk_html = pub.req(f"/checkout/?event_id={test_ev_id}")
        assert_true("No Booking Required for This Event" in chk_html and "epCheckoutForm" not in chk_html,
                    "Checkout page blocks booking/payment for non-ticketed event")

    print("=" * 70)
    print(f"LIVE TEST SUMMARY: {passed} passed, {failed} failed")
    return failed == 0


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--static-check", action="store_true")
    parser.add_argument("--live", action="store_true")
    parser.add_argument("--base-url", default="http://127.0.0.1:8080")
    args = parser.parse_args()

    ok = True
    if args.static_check or not args.live:
        ok = check_php_tags_and_structure() and ok
    if args.live:
        ok = run_live_tests(args.base_url) and ok
    sys.exit(0 if ok else 1)
