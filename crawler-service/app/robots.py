"""robots.txt rules as search engines read them (RFC 9309): longest match wins, * and $ supported.

urllib.robotparser applies the first matching line, so a leading "Allow: /" (as Shopify sends)
would silently switch off every Disallow below it.
"""

from __future__ import annotations

import re
from urllib.parse import urlsplit


class RobotsRules:
    def __init__(self, text: str = "", user_agent: str = "*"):
        self.sitemaps: list[str] = []
        self.crawl_delay: float | None = None
        self.rules: list[tuple[bool, str]] = []
        agent = user_agent.split("/")[0].strip().lower()
        groups: dict[str, list[tuple[str, str]]] = {}
        current: list[str] = []
        in_rules = False
        for raw in text.lstrip("﻿").splitlines():
            line = raw.split("#", 1)[0].strip()
            if ":" not in line:
                continue
            key, value = (p.strip() for p in line.split(":", 1))
            key = key.lower()
            if key == "sitemap":
                self.sitemaps.append(value)
            elif key == "user-agent":
                if in_rules:
                    current, in_rules = [], False
                current.append(value.lower())
                groups.setdefault(value.lower(), [])
            elif key in ("allow", "disallow", "crawl-delay"):
                in_rules = True
                for name in current:
                    groups[name].append((key, value))
        for key, value in groups.get(agent, groups.get("*", [])):
            if key == "crawl-delay":
                try:
                    self.crawl_delay = float(value)
                except ValueError:
                    pass
            elif value:
                self.rules.append((key == "allow", value))

    def allows(self, url: str) -> bool:
        parts = urlsplit(url)
        path = (parts.path or "/") + (f"?{parts.query}" if parts.query else "")
        best = (-1, True)
        for allow, pattern in self.rules:
            anchored = pattern.endswith("$")
            body = pattern[:-1] if anchored else pattern
            # Collapse runs of * so a hostile pattern cannot cause slow matching.
            regex = ".*".join(re.escape(p) for p in re.sub(r"\*+", "*", body[:500]).split("*"))
            if re.match(regex + ("$" if anchored else ""), path) and (len(pattern), allow) > best:
                best = (len(pattern), allow)
        return best[1]
