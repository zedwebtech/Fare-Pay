# Read-only HTTP regression checks for the "Sent outside" feature (Payment Links > Links Sent to Customers).
import os, re, pytest, requests

BASE_URL = os.environ.get("REACT_APP_BACKEND_URL", "").rstrip("/")
SESS = os.environ.get("FAREPAY_SESS")  # admin session cookie value from the testing brief

pytestmark = pytest.mark.skipif(not BASE_URL or not SESS, reason="REACT_APP_BACKEND_URL / FAREPAY_SESS not set")


@pytest.fixture
def s():
    x = requests.Session()
    x.cookies.set("farepay_sess", SESS)
    return x


@pytest.mark.parametrize("cid", [594, 588, 590, 585])
def test_sent_tab_loads(s, cid):
    r = s.get(f"{BASE_URL}/admin/company/{cid}/links/sent", allow_redirects=False)
    assert r.status_code == 200
    assert "Fatal error" not in r.text and "Warning:" not in r.text
    assert 'data-testid="ls-filter-outside"' in r.text


def test_qa_outside_cards(s):
    r = s.get(f"{BASE_URL}/admin/company/594/links/sent")
    assert 'data-outside="1"' in r.text
    assert "Sent outside · Paid" in r.text
    assert "Paid on the link sent outside" in r.text


def test_outside_filter_and_frag(s):
    r = s.get(f"{BASE_URL}/admin/company/594/links/sent?frag=1")
    assert r.status_code == 200
    assert re.search(r'data-testid="ls-card-[0-9a-f]+"', r.text)


def test_specific_hint_links_to_outside_filter(s):
    r = s.get(f"{BASE_URL}/admin/company/594/links/specific")
    assert r.status_code == 200
    assert 'data-testid="specific-outside-count"' in r.text
    assert "f=outside" in r.text
