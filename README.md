# Newsroom for WordPress

A WordPress plugin that lets a publisher run their WordPress site from their Newsroom. Articles published in the Newsroom show up as posts with their photo, section (as a category), summary (as the excerpt), and byline. Edits update the same post, and taking an article down turns the post back into a draft. Posts written or edited in WordPress show up in the Newsroom too, and blocks the Newsroom can't edit (photos, embeds, galleries, lists) are kept exactly as they are.

## Install

1. Download `newsroom-connector.zip` from the [latest release](https://github.com/rantbot/newsroom-wordpress/releases/latest).
2. In WordPress, go to Plugins, Add New, Upload Plugin, choose the zip, and activate it.
3. Go to Settings, Newsroom, paste your Newsroom's address, and click Connect. Sign in to your Newsroom and choose Allow.

## How it connects

Pairing uses a one-time code that expires in 15 minutes. The Newsroom then sends a secret straight to the plugin, and every request after that is signed with it (HMAC-SHA256 of the timestamp, the route, and the body), so a signed request only works for the action it was signed for. Each signature works once, requests older than five minutes are refused, photos are only downloaded from the connected Newsroom, and updates are only installed from this repo's own releases. A Newsroom only lets each connected site change the articles linked to that site.

The plugin adds these routes under `/wp-json/newsroom/v1/` (also reachable as `?rest_route=`): `pair`, `ping`, `posts`, `unpublish`, `list`, `categories`, `health`, `fix`, and `disconnect`. `health` only reads. It reports disk space, late scheduled tasks, pending updates, when the last backup finished (from UpdraftPlus, or from `/var/log/newsroom-backup.log` if the server's backup job writes `date +%s` there when it succeeds), when watched posts were last published, and MemberPress payment counts, with nothing about individual subscribers. `fix` does one thing, clearing the saved pages kept by WP Rocket, WP Super Cache, W3 Total Cache, or LiteSpeed Cache, at most once every ten minutes, when someone presses that button in the Newsroom. When a post is saved, trashed, or deleted in WordPress, the plugin tells the Newsroom at `/api/wp/hook`, signed the same way. Saves that come from the Newsroom aren't sent back. Posts are matched to Newsroom articles by the `_newsroom_id` post meta, so sending an article again never makes a duplicate.

## Releasing a new version

Change the `Version:` line at the top of `newsroom-connector.php` and the `Stable tag:` in `readme.txt`, then push. Sites running 1.3.0 or newer check this repo's latest release every six hours and install it on their own (sites that block outgoing requests, like most staging sites, still need a manual upload). GitHub builds `newsroom-connector.zip` and publishes it as a new release. Newsrooms link to the latest release, so everyone gets the new version from then on.

## License

GPL-2.0-or-later, as WordPress requires for plugins.
