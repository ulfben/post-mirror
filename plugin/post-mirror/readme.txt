=== Post Mirror ===
Contributors: ulfben
Tags: linkedin, import, posts, make
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Receives LinkedIn post batches from Make and imports them as Pending Review posts.

== Description ==

Post Mirror takes LinkedIn post batches from Make and imports complete posts
into WordPress without a separate server. The included Make blueprints send
new posts, collect posts requested from wp-admin and posts LinkedIn could not
deliver for the moment, and refresh missing image addresses. It is for
single-site WordPress installations; multisite is not supported.

Work is done in small saved steps: download one image, resolve one link, or
create the post. Every step is committed before the next starts, so a request
that is killed costs one step and creates no duplicate.

Posts wait under Posts > Pending Review until an editor publishes them. Images
are imported into the Media Library, where WordPress serves them publicly,
before the post is reviewed. Imported text, links, images and page titles are
treated as untrusted content.

The plugin's page under Settings > Post Mirror has three tabs: Settings, Not
imported and Reconcile. Not imported lists failed, blocked, skipped, rejected
and requested posts, with retry and fetch actions and a form to fetch a post by
URN or LinkedIn address. Reconcile compares the import queue with WordPress
without changing anything.

== Installation ==

1. Upload the `post-mirror` folder to `wp-content/plugins/`, or upload the zip
   under Plugins > Add New > Upload Plugin.
2. Activate Post Mirror in Plugins.
3. Open Settings > Post Mirror and save the organisation, author and optional
   category or tag.
4. Create a Make token and copy the Prepare and Images addresses into Make.

== Frequently Asked Questions ==

= Does it need WP-CLI? =

No. The plugin runs entirely inside WordPress.

= Does it need a separate server? =

No. Make sends the batches straight to WordPress.

= Is content from LinkedIn trusted? =

No. Text and links are escaped, images are downloaded only from LinkedIn's
HTTPS image hosts, and page titles are fetched through WordPress's safe HTTP
API when WordPress can refuse private and loopback addresses. On WordPress
versions that cannot check addresses, link lookups are off and shortened links
keep their written form.

= Does it work on multisite? =

No. Post Mirror is for single-site WordPress installations.

= Does it warn when the site uses HTTP? =

Yes. When the site address starts with http:// outside local development, Site
Health and the Settings tab of Settings > Post Mirror warn that the Make
token can be read on the way and to switch the site to HTTPS. Requests are
still accepted for proxies that terminate HTTPS in front of an HTTP address.

== Changelog ==

= 0.1.0 =
* First version.
