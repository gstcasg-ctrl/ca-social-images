#!/usr/bin/env python3
"""CA Sagar Goyal - Google Business Profile post image builder (1200x900, 4:3).
Usage: python3 build_gmb.py spec.json outdir
spec.json = {"kick":..., "title":"line1<br>line2", "sub":...,
             "rows":[{"d":"15","dsub":"Tue","t":"...","pill":"Income Tax","cat":"it"},
                     {"tag":"1","t":"...","pill":"GST","cat":"gst"}],
             "slug":"2026-12-08_advance-tax"}
Renders <slug>_gmb_1200x900.png
GMB crops to roughly 4:3, so this template is built at that ratio already.
"""
import json, sys, pathlib
from playwright.sync_api import sync_playwright

HERE = pathlib.Path(__file__).parent
CSS = (HERE / "common.css").read_text(encoding="utf-8")
LOGO = (HERE / "logo_clean.svg").read_text(encoding="utf-8")
SHELL = (HERE / "_shell_gmb.html").read_text(encoding="utf-8")
W, H = 1200, 900


def rows_html(rows):
    out = []
    for r in rows:
        cat = r.get("cat", "gst")
        if r.get("tag"):
            d = f'<div class="d"><b style="font-size:23px;letter-spacing:0;white-space:nowrap">{r["tag"]}</b></div>'
        else:
            d = f'<div class="d"><b>{r["d"]}</b><span>{r.get("dsub","")}</span></div>'
        pill = f'<div class="pill">{r["pill"]}</div>' if r.get("pill") else ""
        out.append(f'<div class="row c-{cat}"><div class="bar"></div>{d}'
                   f'<div class="t"><b>{r["t"]}</b></div>{pill}</div>')
    return "\n".join(out)


def build(spec, outdir):
    outdir = pathlib.Path(outdir); outdir.mkdir(parents=True, exist_ok=True)
    html = (SHELL
            .replace("__CSS__", CSS)
            .replace("__LOGO__", LOGO)
            .replace("__KICK__", spec["kick"])
            .replace("__TITLE__", spec["title"])
            .replace("__SUB__", spec["sub"])
            .replace("__ROWS__", rows_html(spec["rows"])))
    tmp = outdir / "_gmb.html"
    tmp.write_text(html, encoding="utf-8")
    png = outdir / f'{spec["slug"]}_gmb_{W}x{H}.png'
    with sync_playwright() as p:
        b = p.chromium.launch()
        pg = b.new_page(viewport={"width": W, "height": H}, device_scale_factor=1)
        pg.goto(tmp.resolve().as_uri()); pg.wait_for_timeout(500)
        pg.screenshot(path=str(png), clip={"x": 0, "y": 0, "width": W, "height": H})
        pg.close(); b.close()
    tmp.unlink()
    return [str(png)]


if __name__ == "__main__":
    spec = json.loads(pathlib.Path(sys.argv[1]).read_text(encoding="utf-8"))
    for f in build(spec, sys.argv[2] if len(sys.argv) > 2 else "."):
        print(f)
