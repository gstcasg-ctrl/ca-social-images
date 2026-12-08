# CASG Article Sync — WordPress plugin

Publishes the articles in `../site-content/articles/` to casagargoyal.in, adds the
schema that Rank Math does not, and keeps `llms.txt` current.

## Install (once)

1. wp-admin → Plugins → Add New → Upload Plugin
2. Choose `casg-article-sync.zip`, Install Now, Activate.
3. Tools → Article Sync → **Run sync now**. It should report
   `nothing new to publish` (the advance-tax article is already up, so it is
   adopted rather than republished) and `llms.txt refreshed`.

## How it works

- Reads `site-content/manifest.json` from the `main` branch of this repo, hourly
  on WordPress cron.
- For each folder listed, fetches `meta.json` and `content.html` and creates the
  post: real `<table>` and inline `<svg>` survive, because kses is lifted for
  that one insert.
- A slug already on the site is never published twice. If it was published by
  hand, the plugin adopts it: it fills in the Rank Math description, focus
  keyword and FAQ data without touching the title, content or date.
- `publish_date` in the past publishes at 09:00 site time; a future date becomes
  a scheduled post.
- Emits `Accountant` + `Person` schema on every page and `FAQPage` on articles
  with FAQ pairs. No `Article` schema — Rank Math already does that one.
- Rewrites `llms.txt` at the site root after every run.

The GitHub base URL is hardcoded in the plugin. The manifest chooses *which*
articles publish, never *where* they are fetched from, and folder names are
restricted to `[A-Za-z0-9._-]`, so a bad manifest cannot reach another host or
walk out of the articles folder.

## Triggering a run immediately

WordPress cron only fires when someone visits the site, which on a quiet site
can mean hours. To publish at a known time, request
`https://casagargoyal.in/wp-cron.php?doing_wp_cron` once — the daily scheduled
task does this after it pushes.

## Settings

Tools → Article Sync has a toggle for each schema block. Untick one only if Rank
Math starts emitting the same entity, because two of the same entity on a page is
worse than one.
