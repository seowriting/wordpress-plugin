=== SEO WRITING – AI Writer for SEO & AI Search ===
Contributors: SEOWriting
Tags: seo writing, AI tool, AI writing, generation text
Tested up to: 7.2
Requires at least: 4.9
Requires PHP: 7.1
Stable tag: 1.17.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create articles for SEO and AI Search, add internal links with semantic search, and auto-publish or schedule posts on WordPress.

== Description ==

**SEO WRITING helps you create articles for SEO and AI Search and publish them to WordPress.** Prepare content with AI answers in mind, including ChatGPT, Google AI Overviews, Google AI Mode, Gemini, and Perplexity. Build articles around clear answers, supporting sources, and relevant internal links.

Create content in the SEO WRITING web app at [seowriting.ai](https://seowriting.ai/?utm_source=wp_plugin&utm_medium=directory&utm_campaign=listing_refresh_2026). This plugin connects your website to the service and delivers articles, images, and SEO metadata as drafts, scheduled posts, or published articles.

**An SEO WRITING account is required.** The plugin is free to install. Content generation and semantic search run in the web app. Free and paid plans have different generation limits and features.

[Get started with SEO WRITING](https://seowriting.ai/?utm_source=wp_plugin&utm_medium=directory&utm_campaign=listing_refresh_2026) | [WordPress setup guide](https://docs.seowriting.ai/article/wordpress-integration)

= Articles for SEO and AI Search =

Create blog posts, how-to guides, product reviews, and comparisons from a keyword or brief. Set the outline, language, tone, and Brand Voice; include AI-generated images.

Use clear sections and FAQ answers to address readers' questions. Add external sources beside the claims they support and connect related pages through internal links. These features help you prepare useful, well-supported content for traditional search and AI search experiences.

= Internal linking with our own semantic search =

SEO WRITING uses a semantic search model built and hosted by our team to index your site's articles and find relevant internal links by meaning, beyond shared keywords.

For example, a post about villa cleaning can connect to your article on marble floor care because the topics belong together. Matching considers the content's meaning rather than relying on the word "cleaning" alone.

The model is designed for fast, accurate matching of related pages during generation. Keep "Insert only if relevant" enabled to skip pages that have no natural place in the article.

No additional API keys, third-party search subscriptions, or per-link charges are needed for semantic internal linking.

= Bulk generation and auto blogging =

Prepare up to 100 article-generation tasks in a batch with Bulk Article Generation. Save articles as drafts for review, publish completed articles, or schedule them for later. Bloggers, publishers, and agencies can deliver a planned queue of content to connected WordPress sites.

[Learn about Bulk Article Generation](https://docs.seowriting.ai/article/bulk-generation)

= WordPress publishing and SEO integrations =

* Choose Draft, Publish, or Schedule.
* Import article images and set a featured image when selected.
* Select authors and categories, add tags, and configure the post slug.
* Optionally use the meta description as the post excerpt.
* Publish posts, pages, and supported public custom post types.
* Transfer SEO titles and meta descriptions to supported fields in Yoast SEO, Rank Math, All in One SEO (AIOSEO), SEOPress, The SEO Framework, and Squirrly SEO.
* Enable Elementor content conversion in the plugin settings when needed.

Supported metadata fields vary by integration. SEO WRITING works alongside your installed SEO plugin.

= Super Page for structured pages =

Create service pages, product comparisons, and other structured pages with Super Page. Use search-result analysis to guide the structure, images, and calls to action, then publish to your connected WordPress site.

[Explore Super Page](https://docs.seowriting.ai/article/super-page)

= Product walkthrough =

https://www.youtube.com/watch?v=LyyZxMWGX8o

= Documentation and support =

[Browse the documentation](https://docs.seowriting.ai/) or visit the [WordPress support forum](https://wordpress.org/support/plugin/seowriting/). For account help, use the support options in the SEO WRITING web app.

== Installation ==

1. Install and activate the plugin, then open its settings.
2. Sign in to your SEO WRITING account and click Connect in the plugin settings. Complete the connection flow.
3. Check that your website appears under Integrations in the web app.
4. Create an article or bulk generation task, select your connected site, and choose Draft, Publish, or Schedule.

See the [WordPress integration guide](https://docs.seowriting.ai/article/wordpress-integration) for illustrated instructions.

== Frequently Asked Questions ==

= Is the SEO WRITING plugin free? =

Yes. The WordPress connector is free to install. You need an SEO WRITING account for generation and publishing through the service. Free and paid plans have different limits and features; see [SEO WRITING plans](https://seowriting.ai/) for details.

= Where do article generation and semantic search run? =

They run in the SEO WRITING web app. The plugin connects your WordPress site, provides site content to the service for features such as internal linking, and receives articles for publication. You can edit imported posts in WordPress.

= Can I create content for ChatGPT and Google AI Overviews? =

Yes. SEO WRITING helps prepare content with clear answers, supporting sources, and relevant links for SEO and AI Search, including ChatGPT, Google AI Overviews, AI Mode, Gemini, and Perplexity. Search engines and AI services choose which content to surface; rankings and citations are not guaranteed.

= How does semantic internal linking work? =

SEO WRITING's own model indexes your site's articles and matches related content by meaning. It runs during generation to find relevant destinations quickly. With "Insert only if relevant" enabled, pages without a natural fit are skipped.

= Do I need a separate subscription or API key for internal linking? =

No additional search subscription or API key is required, and semantic internal linking has no per-link charges. Your SEO WRITING plan's generation limits and feature availability still apply.

= Can I review articles before publishing or schedule them? =

Yes. Choose Draft to review articles in WordPress, Publish for immediate publication, or Schedule for a later date and time. These options are available in the WordPress posting settings for 1-Click Blog Post and Bulk Article Generation.

= Will images and SEO metadata be transferred? =

Yes. The plugin imports article images and can set a featured image. Supplied SEO titles and meta descriptions are transferred to supported SEO integrations; available fields vary by integration.

= How do I disconnect my WordPress site? =

Use Disconnect in the plugin settings, or disconnect the website from Integrations in your SEO WRITING account.

== External services ==

This plugin connects to the SEO WRITING service at https://seowriting.ai/api/v1/ for account connection and the publishing integration.

Article generation and semantic indexing for internal linking take place in the SEO WRITING service. Site article content is processed there to find related pages. Please review the service's [Terms of Service](https://seowriting.ai/terms-of-service) and [Privacy Policy](https://seowriting.ai/privacy-policy).

== Changelog ==

= 1.17.1 (2026/12/22) =

Security:

* Only administrators can connect or disconnect the site

Fix:

* The styles of pages made with SEO WRITING stay after an automatic update of the plugin and after an uploaded archive
* An error of another plugin is no longer hidden behind an empty page
* The settings page opens after the activation, and Connect says what to do next
* The plugin from the catalog can replace a copy in a folder with another name and keeps the connection
* WP Super Cache shows an updated post at once
* No PHP warning when a page is published without a category

= 1.17.0 (2026/12/19) =

Feature:

* SEO WRITING can publish a post only once for one request, even if the request comes twice
* SEO WRITING can update a part of a published post and keep the rest exactly as it was. It works only if the post did not change since SEO WRITING read it. A copy of the post before the update is kept for 90 days, and the update can be undone
* The same careful update works for posts made with Elementor
* SEO WRITING can also change the post title, the SEO title and the meta description (Yoast SEO, Rank Math), with the text or without it. Undo puts them back

= 1.16.0 (2026/12/04) =

Feature:

* The plugin name and texts in WordPress now say "SEO WRITING"
* SEO WRITING can read which posts, pages and products of the site were changed since its last visit, with their categories and tags and, for WooCommerce products, the price and attributes shown to visitors (read-only: nothing is changed on your site)

Security:

* The secret that signs the requests from SEO WRITING is made from a secure random source when the site is connected

Fix:

* The "Settings updated successfully" message of the plugin settings was shown as HTML code
* The settings page script is ready for jQuery 4 (no deprecated jQuery calls)

Tested with WordPress 7.2 and PHP 8.6.

= 1.15.1 (2026/11/19) =

Security:

* Stored XSS: iframe "onload" and form fields were allowed in all post content of the site (comments with the [caption] shortcode). The extra tags are now allowed only while a post from SEO WRITING is saved, without "onload"

Fix:

* Pictures with a caption from SEO WRITING are inserted as the WordPress [caption] on classic themes (they looked like a quote in the classic editor)

= 1.15.0 (2026/11/18) =

Feature:

* Image title, caption, description and file name in the Media Library from SEO WRITING (the "Adds an image title, caption and description" option of a publication)

= 1.14.0 (2026/11/01) =

Feature:

* Images can be uploaded to the media library as WebP (the "Upload images as WebP" option of a publication, when your server supports WebP)

= 1.13.0 (2026/10/27) =

Feature:

* Update existing posts from SEO WRITING without changing their date, author, URL or images
* FAQ schema for Super Page

Fix:

* Correct post time on sites outside UTC
* Dollar amounts in FAQ answers
* Empty image frame left after the featured image

= 1.12.9 (2026/09/22) =

Feature:

* Bump stable tag to 1.12.9

= 1.12.8 (2026/09/22) =

Fix:

* PHPStan issues

= 1.12.7 (2026/09/22) =

Fix:

* PHPStan issues

= 1.12.6 (2026/09/22) =

Feature:

* Added 7.1.0 and 7.1.1 WP versions support

= 1.12.5 (2025/11/28) =

Fix:

* PCP issues

= 1.12.4 (2025/11/28) =

Feature:

* Added `6.8.2`, `6.8.3`, `6.9` and `7.0` WP versions support
* Added `8.5` PHP version support
* Support for `5.6.20` and `7.0` PHP versions has been removed
* The `transition_post_status` webhook has been removed

= 1.12.3 (2025/07/26) =

Fix:

* Remove dev file inclusion logic

= 1.12.2 (2025/06/05) =

Fix:

* Correct processing of pages in Elementor with division into blocks

= 1.12.0 (2025/05/21) =

Feature:

* Custom CSS for Super Page

= 1.11.14 (2025/05/16) =

Fix:

* Elementor image block

= 1.11.13 (2025/05/15) =

Feature:

* Re-upload plugin to WP

= 1.11.12 (2025/05/14) =

Feature:

* Super Page for Elementor
* Update `readme.txt` file

= 1.11.9 (2025/05/09) =

Fix:

* Custom CSS for Super Page

= 1.11.8 (2025/05/08) =

Feature:

* Custom CSS for Super Page
* Styles as DOM node

= 1.11.7 (2025/05/08) =

Feature:

* Tested up to WP 6.8.1

= 1.11.6 (2025/05/07) =

Feature:

* Custom CSS for Super Page

= 1.11.5 (2025/05/07) =

Fix:

* Custom CSS for Super Page

= 1.11.4 (2025/05/06) =

Fix:

* Rollback to previous version

= 1.11.3 (2025/05/06) =

Fix:

* Custom CSS for Super Page

= 1.11.2 (2025/05/06) =

Fix:

* Custom CSS for Super Page

= 1.11.1 (2025/05/06) =

Fix:

* Custom CSS for Super Page

= 1.11.0 (2025/05/05) =

Feature:

* Custom CSS for Super Page

= 1.10.9 (2025/03/27) =

Fix:

* Remove images when republishing a post

= 1.10.8 (2025/03/26) =

Feature:

* Default file name for image without alt

= 1.10.7 (2025/03/26) =

Feature:

* The limit on the size of the uploaded image has been removed

= 1.10.5 (2025/03/26) =

Feature:

* Removed obsolete code

= 1.10.4 (2025/03/26) =

Feature:

* Post images are loaded from any source

= 1.10.3 (2025/03/26) =

Fix:

* Plugin version

= 1.10.2 (2025/03/21) =

Feature:

* Updating a post instead of republishing

= 1.9.3 (2024/12/05) =

Fix:

* Notification about plugin version update

= 1.9.1 (2024/10/31) =

Fix:

* Loading and setting categories for custom post types

= 1.9.0 (2024/10/30) =

Feature:

* Publishing text with page type selection

= 1.8.4 (2024/09/04) =

Feature:

* Internal changes

= 1.8.3 (2024/07/29) =

Fix:

* Stable version number of the plugin

= 1.8.2 (2024/07/28) =

Fix:

* Loading third-party plugins if the plugin has been renamed

= 1.8.1 (2024/07/19) =

Feature:

* Interface improvements

= 1.8.0 (2024/07/19) =

Feature:

* Renaming the plugin to protect against external scanning

= 1.7.1 (2024/07/12) =

Feature:

* Paginated export posts to create knowledge base

= 1.7.0 (2024/07/04) =

Feature:

* Export posts to create knowledge base
* Authorization on the [https://seowriting.ai/](https://seowriting.ai/?utm_source=wp_plugin_changelog) website is performed in a new tab

= 1.6.2 (2024/06/13) =

Feature:

* Multiple keyword support in some plugins

= 1.6.1 (2024/05/23) =

Feature:

* Internal changes

= 1.6.0 (2024/05/23) =

Feature:

* Ability to disable schema.org markup

= 1.5.6 (2024/04/11) =

Feature:

* Internal changes to the plugin to determine the user who activated the plugin

= 1.5.5 (2024/04/10) =

Feature:

* Internal changes to the plugin to determine the user who activated the plugin

= 1.5.4 (2024/04/08) =

Fix:

* The correct way to pass the author ID from the backend to the plugin

= 1.5.3 (2024/04/08) =

Feature:

* Internal changes to get a list of authors who are allowed to publish

= 1.5.2 (2024/03/21) =

Fix:

* The default plugin uses production endpoint

= 1.5.1 (2024/03/11) =

Fix:

* Plugin renamed back according to the requirements of wordpress.org catalog moderators

= 1.5.0 (2024/03/11) =

Fix:

* Plugin renamed according to the requirements of wordpress.org catalog moderators

= 1.4.17 (2024/03/05) =

Fix:

* Escaping the output of plugin according to the requirements of wordpress.org catalog moderators

= 1.4.16 (2024/02/20) =

Feature:

* Changed the method of storing and retrieving error logs

Fix:

* Escaping the output of plugin according to the requirements of wordpress.org catalog moderators

= 1.4.15 (2024/02/12) =

Fix:

* Escaping the output of plugin settings according to the requirements of wordpress.org catalog moderators

= 1.4.14 (2024/02/12) =

Fix:

* Removed the limit on the number of categories the plugin receives

= 1.4.13 (2024/02/07) =

Feature:

* Better text encoding for JSON_LD markup

= 1.4.12 (2024/02/07) =

Fix:

* Correct processing of HTML coming to the WP from the service to display schema.org markup

= 1.4.11 (2024/02/07) =

Feature:

* By default, splitting a post into blocks for Elementor is disabled

Fix:

* Splitting a post into blocks in Elementor with multibyte language support

= 1.4.10 (2024/02/07) =

Fix:

* Path to the API for the production version of the plugin

= 1.4.9 (2024/02/06) =

Feature:

* Debug mode to interact with the client's WP when a service request is received from the client

= 1.4.8 (2024/02/06) =

Feature:

* Ability to disable splitting a post into Elementor blocks in the settings

= 1.4.7 (2024/02/06) =

Fix:

* Forced setting of utf-8 encoding for correct processing of multibyte languages in Elementor parser
* Escaping the output of plugin settings according to the requirements of wordpress.org catalog moderators

= 1.4.6 (2024/02/03) =

Feature:

* Minimum supported version of PHP is set to 5.6.20
* Internal changes

Fix:

* Output of Schema.org markup as node attributes or as JSON-LD

= 1.4.5 (2024/02/02) =

Feature:

* Hiding libxml internal errors when parsing HTML for Elementor

= 1.4.4 (2024/01/30) =

Fix:

* Video publishing in Elementor

= 1.4.3 (2024/01/30) =

Feature:

* Publishing posts with a date in the past

= 1.4.2 (2024/01/30) =

Fix:

* More accurate checking of content type in the API

= 1.4.1 (2024/01/30) =

Fix:

* Compatibility with PHP 5.6. and WP 4.9

= 1.4.0 (2024/01/26) =

Feature:

* Youtube video in Elementor markup

Fix:

* JSON-LD output

= 1.3.1 (2024/01/24) =

Fix:

* Common way of defining the context of a file call method

= 1.3.0 (2024/01/24) =

Feature:

* Possibility to create `post_excerpt` when sending data from seowriting.ai service

= 1.2.3 (2024/01/23) =

Feature:

* Fillable `focus keyphrase`, `og:title` and `og:description` for the `All in one SEO` plugin
* Fillable `og:title`, `og:description`, `twitter:title`, `twitter:description` for the `The SEO Framework` plugin
* Fillable `og:title`, `og:description`, `twitter:title`, `twitter:description` for the `SEOPress` plugin

= 1.2.2 (2024/01/23) =

Feature:

* Internal changes to create two types of releases: a) for all clients b) for internal testing

= 1.2.1 (2024/01/23) =

Feature:

* Added utm-tags to the readme.txt file

= 1.2.0 (2024/01/23) =

Feature:

* Meta tags support for `Squirrly SEO (Newton)` plugin

= 1.1.9 (2024/01/22) =

Feature:

* Update readme.txt

Fix:

* Comments on the code sent by the plugin moderation team

= 1.1.8 =

Feature:

* Publish content from SEO WRITING to WordPress
