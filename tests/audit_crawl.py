#!/usr/bin/env python3
"""Responsive + runtime crawl: every public route at phone / tablet / desktop.

Reports, per route and width: HTTP status, horizontal overflow (px) and the
elements that cause it, console errors, failed sub-requests, and whether the
main content actually rendered.
"""
from __future__ import annotations

import json
import sys

from playwright.sync_api import sync_playwright

BASE = sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:8080"
OUT = sys.argv[2] if len(sys.argv) > 2 else "/tmp/crawl.json"

ROUTES = [
    "/", "/shop", "/category/mens-winter", "/category/womens-products",
    "/subcategory/shoes", "/product/aurora-studio-wireless-headphones",
    "/search?q=hoodie", "/brands", "/brand/aurora", "/flash-sale", "/deals",
    "/best-sellers", "/new-arrivals", "/trending", "/cart", "/checkout",
    "/contact", "/about", "/faq", "/blog", "/blog/a-considered-desk-setup",
    "/track", "/privacy-policy", "/terms", "/return-refund-policy",
    "/shipping-policy", "/login", "/register", "/forgot-password",
    "/page/about", "/404",
]

VIEWPORTS = [(360, 780, True), (390, 844, True), (768, 1024, True), (1280, 900, False)]

OVERFLOW_JS = """() => {
  const doc = document.documentElement;
  const over = doc.scrollWidth - doc.clientWidth;
  const bad = [];
  if (over > 1) {
    const w = doc.clientWidth;
    document.querySelectorAll('body *').forEach(el => {
      const r = el.getBoundingClientRect();
      if (r.width < 2 || r.height < 2) return;
      if (r.right > w + 1.5 || r.left < -1.5) {
        const cs = getComputedStyle(el);
        if (cs.position === 'fixed' && cs.visibility === 'hidden') return;
        const sel = el.tagName.toLowerCase()
          + (el.id ? '#' + el.id : '')
          + (el.className && typeof el.className === 'string'
              ? '.' + el.className.trim().split(/\\s+/).slice(0, 2).join('.') : '');
        bad.push({sel, left: Math.round(r.left), right: Math.round(r.right), w: Math.round(r.width)});
      }
    });
  }
  return {over, bad: bad.slice(0, 6), hasMain: !!document.querySelector('main, .pdp-layout, .shop-layout'),
          title: document.title.slice(0, 60)};
}"""

results = []
with sync_playwright() as p:
    browser = p.chromium.launch()
    for (w, h, mobile) in VIEWPORTS:
        ctx = browser.new_context(viewport={"width": w, "height": h}, is_mobile=mobile, has_touch=mobile)
        page = ctx.new_page()
        for route in ROUTES:
            errors, failed = [], []
            page.on("console", lambda m: errors.append(m.text[:120]) if m.type == "error" else None)
            page.on("requestfailed", lambda r: failed.append((r.url[:90], r.failure or "")))
            page.on("response", lambda r: failed.append((r.url[:90], str(r.status))) if r.status >= 400 else None)
            rec = {"route": route, "w": w}
            try:
                resp = page.goto(BASE + route, wait_until="domcontentloaded", timeout=45000)
                page.wait_for_timeout(700)
                rec["status"] = resp.status if resp else None
                rec.update(page.evaluate(OVERFLOW_JS))
            except Exception as e:  # noqa: BLE001
                rec["status"] = "ERR"
                rec["error"] = str(e)[:120]
            rec["console"] = errors[:4]
            rec["failed"] = failed[:6]
            results.append(rec)
            flag = ""
            if rec.get("status") not in (200, 301, 302, 304, None) or str(rec.get("status", "")).startswith("4") or str(rec.get("status", "")).startswith("5"):
                flag += " STATUS!"
            if rec.get("over", 0) > 1:
                flag += f" OVERFLOW {rec['over']}px"
            if rec.get("console"):
                flag += " CONSOLE!"
            if rec.get("failed"):
                flag += " REQFAIL!"
            if flag:
                print(f"{w:>5} {route:<52} {rec.get('status')} {flag}", flush=True)
            errors.clear(); failed.clear()
        ctx.close()
    browser.close()

with open(OUT, "w") as f:
    json.dump(results, f, indent=1)
print(f"\n{len(results)} page loads written to {OUT}")
