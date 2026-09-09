=== BlogPal AI ===
Contributors: epic12studios
Tags: seo, content, blog, ai, woocommerce
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.4.1
License: GPL-2.0+
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI writes and publishes SEO blog articles for your site on a schedule you choose. Connects to the BlogPal service; a free account is required.

== Description ==

BlogPal AI is a connector for BlogPal, an AI writing service that researches your business and publishes SEO blog articles to your WordPress site on a schedule you choose. It learns your business, studies the competitors you name in your BlogPal account, and produces articles through a four-stage expert pipeline (strategist, writer, editor, optimizer) with internal links and structured data added automatically.

The plugin never holds any API keys. All AI generation runs on the BlogPal service, so a BlogPal account is required (a free tier is available, no credit card). BlogPal receives your business profile, the competitors you name, and, if WooCommerce is active, your product catalog in order to write your articles. See the "External services" section below for exactly what is sent, when, and links to our Privacy Policy and Terms of Service.

**Key features**

* Four-stage article pipeline with on-page SEO and JSON-LD schema
* Competitor-aware topic planning
* Local service-area targeting that rotates across your areas over time
* Automatic featured image (and an optional second in-article image)
* WooCommerce product-aware articles when a store is detected
* Multi-language publishing (choose the language in your BlogPal account)
* Drafts by default; autopilot publishing is opt-in

== Installation ==

1. In WordPress go to Plugins, Add New, and search for "BlogPal AI" (or upload the plugin zip).
2. Activate the plugin. You are taken to the BlogPal AI screen in your admin.
3. Click "Start free or connect" to create or sign in to a free BlogPal account (no credit card). The plugin generates articles through the BlogPal service, so an account is required.
4. In your BlogPal account, add your business details and competitors, then let BlogPal write your first article. The plugin publishes it to this site.

== Frequently Asked Questions ==

= Do I need a BlogPal account? =
Yes. All AI generation happens on the BlogPal service, so you connect a BlogPal account from the plugin. A free tier is available (no credit card); paid tiers (Pro and Agency) raise the monthly article limit and unlock more features in your BlogPal account.

= Do I need an API key? =
No. The plugin holds no API keys. The BlogPal service holds all keys; you never paste an API key into WordPress.

= What data leaves my site? =
The plugin sends your site URL and license key to verify your plan and to fetch and confirm articles, the titles of articles it already published (so topics are not repeated), and, if WooCommerce is active, your product catalog. Your business profile and competitors are managed in your BlogPal account. If the plugin's own scheduler requests an article, the business profile saved in the plugin settings goes with that request, as listed under External services. See the "External services" section for the full list, along with links to our Terms and Privacy Policy.

= Will it publish without my approval? =
No. Drafts are the default. Automatic publishing (autopilot) is opt-in.

= Does it work with WooCommerce? =
Yes. When a store is detected, BlogPal can write product-aware articles that reference your real products.

= What languages are supported? =
You choose the publishing language in your BlogPal account; many languages are supported.

== External services ==

BlogPal AI is a connector for BlogPal, a third-party software-as-a-service run by Epic Twelve Studios (https://blogpal.ai). The plugin holds no AI keys; all article generation happens on the BlogPal service, so a (free or paid) BlogPal account is required. Free and paid (Pro, Agency) tiers are available.

Service provider: BlogPal / Epic Twelve Studios (https://blogpal.ai)
Terms of Service: https://blogpal.ai/terms
Privacy Policy: https://blogpal.ai/privacy

What is sent to the service, when, and why:

* License validation (api.blogpal.ai): your license key and site URL are sent to verify your plan and monthly quota. Checked when you open the plugin screen and before an article is published (cached for up to six hours).
* Article delivery (api.blogpal.ai): once a minute, a connected site asks the service whether an article is ready, sending the license key and site URL. When the plugin publishes an article it confirms delivery with the license key, the job ID, and the new post's ID and public URL, so the article shows as live in your BlogPal account. The service can also deliver a finished article directly to the site through a signed REST endpoint the plugin registers (/wp-json/blogpalai/v1/); nothing is sent from the site in that case.
* Article requests made by the plugin (api.blogpal.ai): if the plugin's own scheduler requests an article, it sends the license key, site URL, the business profile stored in the plugin settings, and the titles of articles it previously published so topics are not repeated.
* WooCommerce catalog sync (api.blogpal.ai): if you connect an account and run WooCommerce, your product catalog (titles, descriptions, URLs, categories, brand, stock and sales signals) is sent daily so articles can reference your real products. Sites without WooCommerce send only a small "no store" ping.
* Article images (fal.media): the featured image (and optional second image) generated for an article is hosted on the fal.ai image CDN. Your site downloads it from there into your Media Library when the article is published; only the image request itself is made, no site data is sent. fal.ai Terms of Service: https://fal.ai/terms, Privacy Policy: https://fal.ai/privacy
* Account connect and disconnect (blogpal.ai): when you connect a site, your site URL, a return address on your admin, and a one-time state value are passed to blogpal.ai, and a one-time token is exchanged for your license key. When you disconnect, the license key, site URL, and a per-site release secret are sent to unlink the site.

== Screenshots ==

1. The BlogPal AI screen in your WordPress admin. One click links your site to your BlogPal account.
2. A published article, with its featured image, internal links, and structured data added automatically.
3. The BlogPal dashboard at blogpal.ai, where you set your business profile, competitors, and publishing schedule.

== Changelog ==

= 2.4.1 =
* Refreshed the plugin screen with BlogPal branding, brand colors, and clearer wording.
* Fixed the BlogPal icon in the WordPress admin menu so it displays correctly.

= 2.4.0 =
* All plugin identifiers now use the blogpal_ prefix (functions, classes, options, post meta, cron events, table). Existing data is migrated automatically on update.
* The "connect your site" notice shows only on the Dashboard and Plugins screens and can be dismissed permanently.
* Removed the unused email report code and unused service endpoints.
* Generated posts get a valid author even when user ID 1 no longer exists.
* Uninstall removes post meta and per-user data in addition to options, transients, cron events and the table.

= 2.3.31 =
* Public release for the WordPress.org plugin directory.
* Four-stage AI article pipeline (strategist, writer, editor, optimizer) with on-page SEO and JSON-LD schema.
* Competitor-aware topic planning and local service-area targeting.
* WooCommerce product-aware articles; multi-language publishing.
* Drafts by default; autopilot publishing is opt-in.
* Plugin updates are delivered through WordPress.org.

== Upgrade Notice ==

= 2.4.1 =
A fresh, on-brand plugin screen. No action needed; your connection and settings are kept.

= 2.4.0 =
Internal rename to the blogpal_ prefix with automatic data migration. No action needed; your connection and settings are kept.
