=== Newsroom ===
Contributors: highdeserttaste
Tags: newsroom, publishing, ai, local news
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.7.1
License: GPLv2 or later

Run your WordPress site from your Newsroom.

== Description ==

Articles you publish in your Newsroom show up on this site as posts, with their photo, section (as a category), summary (as the excerpt), and byline. Edit an article in the Newsroom and the post updates. Take it down and the post goes back to a draft. Posts written or edited in WordPress show up in the Newsroom too. Photos, embeds, galleries, and other blocks the Newsroom can't edit are kept exactly as they are.

== Post types ==

A Newsroom can treat some posts as their own type, like obituaries. Each type is matched by a category, a tag, or a custom post type this site already has, and posts of that type are sent back with it.

== Updates ==

New versions install on their own from the plugin's GitHub releases.

== Installation ==

1. In WordPress, go to Plugins, Add New, Upload Plugin, and choose the zip.
2. Activate it, then go to Settings, Newsroom.
3. Paste your Newsroom's address and click Connect. Sign in to your Newsroom and choose Allow.

== Security ==

Pairing uses a one-time code that expires in 15 minutes. After that, every request from the Newsroom is signed with a secret only the two sites know, and requests older than five minutes are refused. Photos are only downloaded from the connected Newsroom.
