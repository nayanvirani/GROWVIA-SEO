import httpx

from app.crawler import MAX_CRAWL_DELAY, CrawlConfig, Crawler, CrawlState
from app.robots import RobotsRules

HTML = {"content-type": "text/html"}


async def run(handler, **kw):
    slept = []

    async def sleep(s):
        slept.append(s)

    state = CrawlState()
    c = Crawler(CrawlConfig(start_url="https://site.com/", allowed_host="site.com", **kw), state,
                transport=httpx.MockTransport(handler), resolver=lambda h: ["93.184.216.34"], sleep=sleep)
    await c.run()
    return state, slept, c


def site(limited):
    """/ links to /a and /b; `limited(path, n)` says whether the n-th request to path is refused."""
    hits = {}

    def handler(req):
        p = req.url.path
        hits[p] = hits.get(p, 0) + 1
        answer = limited(p, hits[p])
        if answer is not None:
            return httpx.Response(429, headers=answer)
        if p in ("/robots.txt", "/sitemap.xml"):
            return httpx.Response(404)
        return httpx.Response(200, headers=HTML, text='<title>T</title><a href="/a">a</a><a href="/b">b</a>')

    return handler, hits


async def test_waits_slows_down_and_reads_the_page_after_429():
    handler, hits = site(lambda p, n: {"retry-after": "40"} if p == "/a" and n <= 2 else None)
    state, slept, c = await run(handler)
    assert state.status == "completed"
    assert {p["url"]: p["status_code"] for p in state.pages} == {"https://site.com/": 200, "https://site.com/a": 200, "https://site.com/b": 200}
    assert slept.count(40) == 2 and hits["/a"] == 3
    assert c.delay > 1


async def test_gives_up_without_reporting_pages_as_broken():
    handler, hits = site(lambda p, n: {} if p != "/" and p not in ("/robots.txt", "/sitemap.xml") else None)
    state, slept, c = await run(handler)
    assert state.status == "partial"
    assert [p["status_code"] for p in state.pages] == [200]
    assert "limiting automated visits" in state.errors[-1]["error"]
    assert hits["/a"] == 5 and "/b" not in hits, "stops instead of hammering the next page"
    assert c.delay == MAX_CRAWL_DELAY


async def test_very_long_retry_after_stops_at_once_and_limited_start_fails():
    handler, hits = site(lambda p, n: {"retry-after": "3600"})
    state, slept, _ = await run(handler)
    assert state.status == "failed" and state.pages == [] and hits["/robots.txt"] == 1


def test_robots_longest_match_and_wildcards():
    r = RobotsRules("User-agent: *\nAllow: /\nAllow: /account/login\nDisallow: /account\nDisallow: /*/cart/\n"
                    "Disallow: /collections/*sort_by*\nDisallow: /*.pdf$\nCrawl-delay: 2\nSitemap: https://s/x.xml\n\n"
                    "User-agent: AdsBot\nDisallow: /", "GrowviaSEOBot/1.0")
    ok = lambda p: r.allows("https://site.com" + p)
    assert ok("/") and ok("/products/x") and ok("/account/login") and ok("/a.pdf?x=1")
    assert not ok("/account") and not ok("/en/cart/1") and not ok("/collections/all?sort_by=price") and not ok("/a.pdf")
    assert r.crawl_delay == 2 and r.sitemaps == ["https://s/x.xml"]
    assert not RobotsRules("User-agent: growviaseobot\nDisallow: /x\n\nUser-agent: *\nAllow: /", "GrowviaSEOBot/1.0").allows("https://s/x")
    assert RobotsRules("").allows("https://s/x")


async def test_site_headers_only_go_to_the_site_itself():
    seen = []

    def handler(req):
        seen.append((str(req.url), req.headers.get("signature")))
        if req.url.path == "/":
            return httpx.Response(301, headers={"location": "http://site.com/plain"})
        return httpx.Response(200, headers=HTML, text="<title>T</title>")

    await run(handler, site_headers={"Signature": "sig1=:abc:"})
    assert ("https://site.com/", "sig1=:abc:") in seen
    assert ("http://site.com/plain", None) in seen, "never over plain http"


def test_api_accepts_only_signature_headers():
    import pytest
    from app.main import CrawlRequest

    base = {"website_id": "1", "start_url": "https://site.com/"}
    assert CrawlRequest(**base, site_headers={"Signature": "x"}).site_headers
    for bad in ({"Cookie": "a"}, {"Signature": "a\r\nX: y"}):
        with pytest.raises(ValueError):
            CrawlRequest(**base, site_headers=bad)
