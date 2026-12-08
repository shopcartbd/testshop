#!/usr/bin/env python3
"""Admin panel crawl: every admin screen at desktop and phone width.

Logs in with the local admin account, then checks each admin route for a real
200, PHP notices/fatals in the HTML, horizontal overflow and console errors.
"""
from __future__ import annotations

import json
import sys

from playwright.sync_api import sync_playwright

BASE = sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:8080"
EMAIL = sys.argv[2] if len(sys.argv) > 2 else "local-admin@allstore.test"
PASSWORD = sys.argv[3] if len(sys.argv) > 3 else "AS-IQAkYFIQYieKGE3PoVko8hOTENCKlLc8"

ROUTES = [
    "/admin", "/admin/products", "/admin/products/new", "/admin/categories",
    "/admin/brands", "/admin/attributes", "/admin/warehouses", "/admin/orders",
    "/admin/customers", "/admin/coupons", "/admin/promotions", "/admin/flash-sales",
    "/admin/banners", "/admin/homepage", "/admin/reviews", "/admin/payments",
    "/admin/payment-gateway", "/admin/branding", "/admin/transactions",
    "/admin/shipping", "/admin/locations", "/admin/delivery-charges",
    "/admin/setup-guide", "/admin/couriers", "/admin/returns", "/admin/refunds",
    "/admin/tickets", "/admin/notifications", "/admin/reports", "/admin/admin-users",
    "/admin/roles", "/admin/permissions", "/admin/activity-logs", "/admin/visitors",
    "/admin/pages", "/admin/landing-pages", "/admin/order-limits", "/admin/blog",
    "/admin/settings", "/admin/security", "/admin/health",
]

BAD = ("Fatal error", "Parse error", "Uncaught", "Warning:", "Notice:", "Deprecated:",
       "SQLSTATE", "Stack trace")


def main() -> None:
    out = []
    with sync_playwright() as p:
        b = p.chromium.launch()
        ctx = b.new_context(viewport={"width": 1280, "height": 900})
        page = ctx.new_page()
        page.goto(BASE + "/admin/login", wait_until="domcontentloaded", timeout=45000)
        page.fill('input[name="email"]', EMAIL)
        page.fill('input[name="password"]', PASSWORD)
        page.click('button[type="submit"]')
        page.wait_for_load_state("domcontentloaded", timeout=45000)
        page.wait_for_timeout(1200)
        if "/admin/login" in page.url:
            print("LOGIN FAILED -", page.url)
            b.close()
            return
        print("logged in at", page.url)

        for w, h, mobile in ((1280, 900, False), (390, 844, True)):
            ctx2 = b.new_context(viewport={"width": w, "height": h}, is_mobile=mobile,
                                 has_touch=mobile, storage_state=ctx.storage_state())
            pg = ctx2.new_page()
            for route in ROUTES:
                errs, failed = [], []
                pg.on("console", lambda m: errs.append(m.text[:100]) if m.type == "error" else None)
                pg.on("response", lambda r: failed.append((r.url.split("?")[0][-60:], r.status))
                      if r.status >= 400 else None)
                rec = {"route": route, "w": w}
                try:
                    resp = pg.goto(BASE + route, wait_until="domcontentloaded", timeout=45000)
                    pg.wait_for_timeout(600)
                    html = pg.content()
                    rec["status"] = resp.status if resp else None
                    rec["phpBad"] = [s for s in BAD if s in html][:3]
                    rec["over"] = pg.evaluate(
                        "()=>document.documentElement.scrollWidth-document.documentElement.clientWidth")
                    rec["emptyBody"] = pg.evaluate(
                        "()=>document.body.innerText.trim().length < 40")
                    rec["title"] = pg.title()[:50]
                except Exception as e:  # noqa: BLE001
                    rec["status"] = "ERR"
                    rec["error"] = str(e)[:100]
                rec["console"] = errs[:3]
                rec["failed"] = failed[:4]
                out.append(rec)
                flags = ""
                if rec.get("status") != 200:
                    flags += " STATUS!"
                if rec.get("phpBad"):
                    flags += " PHP:" + ",".join(rec["phpBad"])
                if rec.get("over", 0) > 1:
                    flags += f" OVERFLOW {rec['over']}px"
                if rec.get("emptyBody"):
                    flags += " EMPTY!"
                if rec.get("console"):
                    flags += " CONSOLE!"
                if rec.get("failed"):
                    flags += f" REQFAIL({rec['failed'][:2]})"
                if flags:
                    print(f"{w:>5} {route:<32} {rec.get('status')} {flags}", flush=True)
                errs.clear(); failed.clear()
            ctx2.close()
        b.close()
    json.dump(out, open("/tmp/crawl-admin.json", "w"), indent=1)
    print(f"\n{len(out)} admin page loads written to /tmp/crawl-admin.json")


main()
