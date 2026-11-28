# Staff IP restriction (FARE PAY PHP app) - end-to-end HTTP regression tests.
# Uses the temporary admin session cookie (env FAREPAY_ADMIN_SESS) and creates/deletes qa_ip_* users only.
import os
import re
import html as htmllib
import pytest
import requests

BASE_URL = os.environ["APP_URL"].rstrip("/")
ADMIN_SESS = os.environ["FAREPAY_ADMIN_SESS"]
PW = "Test@12345"
STATE = {}


def admin():
    s = requests.Session()
    s.cookies.set("farepay_sess", ADMIN_SESS, domain=BASE_URL.split("//")[1], path="/")
    return s


def csrf(text):
    m = re.search(r'name="_csrf" value="([^"]+)"', text)
    assert m, "no csrf token"
    return m.group(1)


def flashes(text):
    out = {}
    for k in ("success", "error"):
        m = re.findall(r'data-testid="flash-%s"[^>]*>(.*?)</div>' % k, text, re.S)
        out[k] = " ".join(htmllib.unescape(re.sub("<[^>]+>", "", x)) for x in m)
    return out


def users_page(s):
    r = s.get(f"{BASE_URL}/admin/users")
    assert r.status_code == 200 and "new-user-ip-section" in r.text
    return r.text


def find_uid(text, username):
    m = re.search(r'data-testid="user-name-link-(\d+)">' + re.escape(username) + "<", text)
    return int(m.group(1)) if m else None


def ip_rows(text, sid):
    m = re.search(r'data-testid="user-ip-panel-%d"(.*?)data-testid="user-ip-add-form-%d"' % (sid, sid), text, re.S)
    assert m
    rows = re.findall(r'data-testid="user-ip-row-(\d+)".*?data-testid="user-ip-value-\d+">([^<]+)<.*?data-testid="user-ip-row-toggle-\d+"[^>]*>.*?(ON|OFF)</button>', m.group(1), re.S)
    return {ip: (int(rid), st) for rid, ip, st in rows}


def post(s, path, data):
    tok = csrf(s.get(f"{BASE_URL}/admin/users").text)
    data = dict(data, _csrf=tok)
    r = s.post(f"{BASE_URL}{path}", data=data, allow_redirects=True)
    return r


def staff_login(username, password=PW, headers=None):
    s = requests.Session()
    r = s.get(f"{BASE_URL}/admin/login", headers=headers or {})
    r = s.post(f"{BASE_URL}/admin/login", data={"_csrf": csrf(r.text), "username": username, "password": password},
               headers=headers or {}, allow_redirects=False)
    return s, r


def logged_in(r):
    return r.status_code in (301, 302, 303) and "/staff" in r.headers.get("Location", "")


@pytest.fixture(scope="module", autouse=True)
def cleanup():
    yield
    s = admin()
    t = users_page(s)
    for name in ("qa_ip_a", "qa_ip_b", "qa_ip_c"):
        uid = find_uid(t, name)
        if uid:
            post(s, f"/admin/users/{uid}/delete", {})
    t = users_page(s)
    for name in ("qa_ip_a", "qa_ip_b", "qa_ip_c"):
        assert find_uid(t, name) is None


def company_id(text):
    return re.search(r'name="company_ids\[\]" value="(\d+)"[^>]*data-testid="new-user-company-', text).group(1)


# --- Create with IP restriction ---
def test_my_ip_detected():
    t = users_page(admin())
    m = re.search(r'data-testid="new-user-ip-add-mine"[^>]*>Use my current IP \(<span class="font-mono">([^<]+)<', t)
    assert m
    STATE["myip"] = m.group(1)
    print("detected IP", STATE["myip"])


def test_create_restricted_user_with_invalid_ip():
    s = admin()
    t = users_page(s)
    assert find_uid(t, "qa_ip_a") is None
    cid = company_id(t)
    r = post(s, "/admin/users/create", {"username": "qa_ip_a", "name": "QA IP A", "password": PW, "company_ids[]": [cid],
                                        "ip_restrict": "1", "ips[]": ["203.0.113.25", "198.51.100.7", "hello", "300.1.1.1"],
                                        "ip_labels[]": ["Office 1", "", "", ""]})
    f = flashes(r.text)
    print(f)
    assert "Sign-in is restricted to 2 IP addresses" in f["success"]
    assert "Not added:" in f["error"] and '"hello" is not a valid IP address.' in f["error"] and "300.1.1.1" in f["error"]
    uid = find_uid(r.text, "qa_ip_a")
    assert uid
    STATE["a"] = uid
    assert re.search(r'data-testid="user-ip-badge-%d"[^>]*>[^<]*IP LOCKED &middot; 2<' % uid, r.text)
    rows = ip_rows(r.text, uid)
    assert set(rows) == {"203.0.113.25", "198.51.100.7"}
    assert all(v[1] == "ON" for v in rows.values())
    STATE["a_rows"] = rows


def test_duplicate_and_cidr():
    s = admin()
    uid = STATE["a"]
    r = post(s, f"/admin/users/{uid}/ip/add", {"ip": "203.0.113.25", "label": ""})
    assert "already in this user's list" in flashes(r.text)["error"]
    r = post(s, f"/admin/users/{uid}/ip/add", {"ip": "203.0.113.0/29", "label": "range"})
    assert "203.0.113.0/29 added" in flashes(r.text)["success"]
    rows = ip_rows(r.text, uid)
    assert "203.0.113.0/29" in rows
    post(s, f"/admin/users/{uid}/ip/{rows['203.0.113.0/29'][0]}/delete", {})


# --- Login enforcement ---
def test_wrong_password_normal_error():
    _, r = staff_login("qa_ip_a", "wrongpass")
    assert r.status_code == 200 and "Invalid username or password." in r.text and "login-restricted" not in r.text
    assert 'data-testid="login-username"' in r.text


def test_restricted_login_blocked():
    _, r = staff_login("qa_ip_a")
    assert not logged_in(r)
    assert 'data-testid="login-restricted"' in r.text and "Account restricted" in r.text
    assert 'data-testid="login-restricted-ip">%s<' % STATE["myip"] in r.text
    assert "User account restricted" not in r.text and 'data-testid="login-username"' not in r.text
    assert "Attempt <b>1</b> of 3" in r.text


def test_forged_headers_do_not_bypass():
    # separate user so no single user+IP reaches 3 blocked attempts (3rd sends a REAL admin alert e-mail)
    s0 = admin()
    t = users_page(s0)
    if not find_uid(t, "qa_ip_c"):
        r0 = post(s0, "/admin/users/create", {"username": "qa_ip_c", "name": "QA IP C", "password": PW, "company_ids[]": [company_id(t)],
                                             "ip_restrict": "1", "ips[]": ["203.0.113.25"], "ip_labels[]": [""]})
        assert find_uid(r0.text, "qa_ip_c")
    hdr = {"X-Forwarded-For": "203.0.113.25", "X-Real-IP": "203.0.113.25",
           "True-Client-IP": "203.0.113.25", "Forwarded": "for=203.0.113.25"}
    _, r = staff_login("qa_ip_c", headers=hdr)
    assert not logged_in(r) and 'data-testid="login-restricted"' in r.text
    assert "203.0.113.25</span>" not in r.text
    # CF-Connecting-IP spoof: the Cloudflare edge itself rejects it (403) - must never log in
    s = requests.Session()
    g = s.get(f"{BASE_URL}/admin/login")
    r = s.post(f"{BASE_URL}/admin/login", data={"_csrf": csrf(g.text), "username": "qa_ip_c", "password": PW},
               headers={"CF-Connecting-IP": "203.0.113.25", "X-Forwarded-For": "203.0.113.25"}, allow_redirects=False)
    print("CF spoof status", r.status_code)
    assert not logged_in(r)
    assert r.status_code == 403 or 'data-testid="login-restricted"' in r.text


def test_allow_my_ip_then_login():
    s = admin()
    uid = STATE["a"]
    r = post(s, f"/admin/users/{uid}/ip/add", {"ip": STATE["myip"], "label": "QA browser"})
    assert "added" in flashes(r.text)["success"]
    STATE["a_rows"] = ip_rows(r.text, uid)
    st, r = staff_login("qa_ip_a")
    assert logged_in(r), r.status_code
    p = st.get(f"{BASE_URL}/staff", allow_redirects=True)
    assert "/staff" in p.url and p.status_code == 200
    STATE["a_sess"] = st


def test_live_session_kick():
    s = admin()
    uid = STATE["a"]
    rid = STATE["a_rows"][STATE["myip"]][0]
    # turn off 198.51.100.7 too? leave it; toggle my IP OFF while 203.0.113.25 stays ON
    r = post(s, f"/admin/users/{uid}/ip/{rid}/toggle", {"on": "0"})
    assert ip_rows(r.text, uid)[STATE["myip"]][1] == "OFF"
    p = STATE["a_sess"].get(f"{BASE_URL}/staff", allow_redirects=True)
    assert "/admin/login" in p.url and 'data-testid="login-restricted"' in p.text
    assert "You were signed out because this network is not on your approved office list." in p.text
    assert "login-restricted-attempts" not in p.text
    # stays signed out even if the IP is turned back on
    post(s, f"/admin/users/{uid}/ip/{rid}/toggle", {"on": "1"})
    p = STATE["a_sess"].get(f"{BASE_URL}/staff", allow_redirects=True)
    assert "/admin/login" in p.url
    post(s, f"/admin/users/{uid}/ip/{rid}/toggle", {"on": "0"})


def test_master_off_open_anywhere():
    s = admin()
    uid = STATE["a"]
    r = post(s, f"/admin/users/{uid}/ip/restrict", {"on": "0"})
    assert "IP restriction turned OFF" in flashes(r.text)["success"]
    assert "user-ip-badge-%d" % uid not in r.text
    assert "can sign in from anywhere" in r.text
    _, r = staff_login("qa_ip_a")
    assert logged_in(r)
    r = post(s, f"/admin/users/{uid}/ip/restrict", {"on": "1"})
    _, r = staff_login("qa_ip_a")
    assert not logged_in(r)


def test_all_ips_off_open_anywhere():
    s = admin()
    uid = STATE["a"]
    t = users_page(s)
    for ip, (rid, st) in ip_rows(t, uid).items():
        if st == "ON":
            t = post(s, f"/admin/users/{uid}/ip/{rid}/toggle", {"on": "0"}).text
    assert "no active IP yet" in re.search(r'data-testid="user-ip-status-%d">(.*?)</p>' % uid, t).group(1)
    assert "user-ip-badge-%d" % uid not in t
    _, r = staff_login("qa_ip_a")
    assert logged_in(r)


def test_all_ips_deleted_open_anywhere():
    s = admin()
    uid = STATE["a"]
    t = users_page(s)
    for ip, (rid, st) in ip_rows(t, uid).items():
        t = post(s, f"/admin/users/{uid}/ip/{rid}/delete", {}).text
    assert ip_rows(t, uid) == {}
    _, r = staff_login("qa_ip_a")
    assert logged_in(r)


# --- Unrestricted user ---
def test_unrestricted_user_and_first_ip_turns_on():
    s = admin()
    t = users_page(s)
    cid = company_id(t)
    r = post(s, "/admin/users/create", {"username": "qa_ip_b", "name": "QA IP B", "password": PW, "company_ids[]": [cid],
                                        "ips[]": ["203.0.113.25"], "ip_labels[]": [""]})
    f = flashes(r.text)
    assert 'Staff user "qa_ip_b" created' in f["success"] and "restricted" not in f["success"]
    uid = find_uid(r.text, "qa_ip_b")
    STATE["b"] = uid
    assert "user-ip-badge-%d" % uid not in r.text and ip_rows(r.text, uid) == {}
    _, lr = staff_login("qa_ip_b")
    assert logged_in(lr)
    r = post(s, f"/admin/users/{uid}/ip/add", {"ip": "203.0.113.25", "label": "Office"})
    assert "IP restriction is now ON" in flashes(r.text)["success"]
    assert "user-ip-badge-%d" % uid in r.text
    _, lr = staff_login("qa_ip_b")
    assert not logged_in(lr) and 'data-testid="login-restricted"' in lr.text


def test_admin_dashboard_loads():
    r = admin().get(f"{BASE_URL}/admin")
    assert r.status_code == 200 and "/admin/login" not in r.url
