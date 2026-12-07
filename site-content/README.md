# casagargoyal.in site content

Source of truth for the website pages and blog articles.

- `pages/` – the four site pages (HTML body + pages.json with SEO title/meta)
- `articles/<date>_<slug>/` – `content.html` (WordPress post body) + `meta.json`
- `articles/flowchart.svg` – the decision chart used in the advance-tax article
- `casagargoyal-import.xml` – WordPress import file (WXR) carrying all of the above

See `claude/seo-gmb-kit.md` in the Claude project for the format rules and daily run order.
