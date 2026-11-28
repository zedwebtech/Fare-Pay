# Ask FARE PAY AI (/admin/ai-search, /staff/ai-search) - read-only regression tests
import re, os, time
import pytest, requests

BASE = "https://1d107cba-9a6e-47e1-b764-8a973462f9a9.preview.emergentagent.com"
ADMIN = os.environ.get("AIS_ADMIN_COOKIE", "SET_ADMIN_COOKIE")
STAFF = os.environ.get("AIS_STAFF_COOKIE", "SET_STAFF_COOKIE")


def sess(cookie):
    s = requests.Session()
    s.cookies.set("farepay_sess", cookie, domain=BASE.split("//")[1], path="/")
    return s


def csrf(s, path):
    r = s.get(BASE + path, allow_redirects=True)
    m = re.search(r'"csrf":"([^"]+)"', r.text)
    assert m, f"no csrf on {path} ({r.status_code} {r.url})"
    return m.group(1)


@pytest.fixture(scope="module")
def admin():
    s = sess(ADMIN); return s, csrf(s, "/admin")


@pytest.fixture(scope="module")
def staff():
    s = sess(STAFF); return s, csrf(s, "/staff")


def search(ctx, ep, q):
    s, tok = ctx
    r = s.post(BASE + ep, data={"_csrf": tok, "q": q}, allow_redirects=False, timeout=60)
    assert r.status_code == 200, r.text[:300]
    return r.json()


def first_name(html):
    m = re.search(r'data-testid="ais-customer-name-0">([^<]+)<', html)
    return m.group(1).strip() if m else None


ADMIN_CASES = [
    ("jacquie5662@gmail.com", "Jacqueline A Samuels"),
    ("FLY-INV-000288", "Jacqueline A Samuels"),
    ("000288", "Jacqueline A Samuels"),
    ("74U53126YC109793A", "Jacqueline A Samuels"),
    ("470-907-0996", "Jacqueline A Samuels"),
    ("(470) 907 0996", "Jacqueline A Samuels"),
    ("card ending 6346", "Jacqueline A Samuels"),
    ("0456c165445e1d03", "Jacqueline A Samuels"),
    ("AIR-RCP-000153", "Emily Burgess"),
    ("DEL-INV-000006", "Kenneth Campbell"),
    ("ken@360totalimaging.com", "Kenneth Campbell"),
    ("Ivan", "Ivan Rodriguez"),
    ("udreamtraveel@gmail.com", "Ivan Rodriguez"),
    ("show me what Emily paid at AIR NEXAPLUS LLC", "Emily Burgess"),
]


@pytest.mark.parametrize("q,expected", ADMIN_CASES)
def test_admin_search(admin, q, expected):
    d = search(admin, "/admin/ai-search", q)
    assert d["ok"] is True
    got = first_name(d["html"])
    print(q, "->", got, "count", d["count"], "total", d["total"], "ai", d["ai"])
    assert got and got.lower() == expected.lower(), f"{q}: got {got}"


def test_admin_direct_section(admin):
    d = search(admin, "/admin/ai-search", "DEL-INV-000006")
    assert 'data-testid="ais-direct-0"' in d["html"]


def test_admin_ai_reading(admin):
    d = search(admin, "/admin/ai-search", "show me what Emily paid at AIR NEXAPLUS LLC")
    assert "AI read it as" in d["html"], "ais-understood not AI"


def test_misspelled_suggest(admin):
    d = search(admin, "/admin/ai-search", "Jaqueline Samuel")
    print("count", d["count"], re.findall(r'data-testid="ais-suggest-\d+"[^>]*>([^<]+)<', d["html"]))
    assert 'ais-no-results' in d["html"] or d["count"] > 0
    if d["count"] == 0:
        assert re.search(r'data-testid="ais-suggest-0"[^>]*>Jacqueline A Samuels<', d["html"])


def test_gibberish(admin):
    d = search(admin, "/admin/ai-search", "zzqxw")
    assert d["count"] == 0 and "ais-no-results" in d["html"]


def test_failed_this_month(admin):
    d = search(admin, "/admin/ai-search", "Failed payments this month")
    print("failed this month count", d["count"], d["total"])
    assert d["count"] > 0
    assert "Failed" in d["html"]


def test_admin_no_csrf(admin):
    s, _ = admin
    r = s.post(BASE + "/admin/ai-search", data={"q": "Ivan"}, allow_redirects=False)
    assert r.status_code == 403


def test_no_login():
    r = requests.post(BASE + "/admin/ai-search", data={"q": "Ivan"}, allow_redirects=False)
    print(r.status_code, r.headers.get("location"))
    assert r.status_code in (301, 302, 303) and "login" in (r.headers.get("location") or "")
    r = requests.post(BASE + "/staff/ai-search", data={"q": "Ivan"}, allow_redirects=False)
    assert r.status_code in (301, 302, 303, 403)


STAFF_OK = [("jacquie5662@gmail.com", "Jacqueline A Samuels"), ("Ivan", "Ivan Rodriguez"), ("Emily", "Emily Burgess")]


@pytest.mark.parametrize("q,expected", STAFF_OK)
def test_staff_search(staff, q, expected):
    d = search(staff, "/staff/ai-search", q)
    got = first_name(d["html"])
    assert got and got.lower() == expected.lower(), f"{q}: got {got}"
    assert "ais-txn-open-" not in d["html"] and "/admin/" not in d["html"]
    assert "/staff/company/" in d["html"]


@pytest.mark.parametrize("q", ["yolandasanz463@gmail.com", "Yolanda Sanchez", "polvidas@gmail.com", "ken@360totalimaging.com", "DEL-INV-000006", "samuelcastro39@gmail.com", "ANJALIGURU"])
def test_staff_out_of_scope(staff, q):
    d = search(staff, "/staff/ai-search", q)
    print(q, d["count"], first_name(d["html"]))
    assert d["count"] == 0, f"staff leaked {q}: {first_name(d['html'])}"
    assert "ais-ppd-" not in d["html"]
