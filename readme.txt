=== AEG — AI Entity Graph ===
Contributors: achernenko
Tags: schema, json-ld, structured data, entities, knowledge graph
Requires at least: 6.8
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 1.0.0-rc2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Builds an entity graph for every post and outputs Schema.org JSON-LD from it. Checks posts and the whole site for markup problems.

== Description ==

AEG for WordPress is the first applied implementation of the AI Entity Graph
platform.

AEG (AI Entity Graph) finds the people, organizations, places and other
entities in your posts, keeps them in one site-wide registry and builds
Schema.org JSON-LD markup from that registry: Article (or NewsArticle,
BlogPosting), the author, the publisher, the website, and the entities the
post is about or mentions. The same entity gets the same identifier on every
page, so search engines and AI systems see one consistent picture of the site.

AEG prepares content to be understood better. It does not promise rankings,
rich results or inclusion in AI answers.

**This is a release candidate.** It has been tested on eight live sites of
the author for several weeks. WordPress coding-standard checks (PHPCS, Plugin
Check), PHP 8.2–8.5 compatibility checks and unit tests run automatically on
every change. Please read "Known limitations"
below and make a backup before you install it.

= What AEG does =

* **Markup from one source.** JSON-LD in the page head, built from the entity
  graph of each post: Article / NewsArticle / BlogPosting, Person,
  Organization, Place, Country, WebSite, WebPage family for pages, FAQ,
  about / mentions, dates in ISO 8601, image, word count, speakable.
* **Entity detection.** Entities are found in the post text using the Site
  Dictionary and built-in lists. Russian word forms are recognised
  ("в Москве", "Республики Беларусь"); е and ё are treated as one letter.
* **Site Dictionary** (AEG → Dictionary): people, organizations, places,
  things and terms of your site with Wikidata links, profile pages and
  additional properties. "Find entities in all posts" applies the dictionary
  to existing posts in short steps, without re-saving them.
* **Editor control.** The AEG box in the post editor shows the found entities;
  the editor marks each one as the main topic (about), a mention, or
  "do not link to this post".
* **Validator** (AEG → Validator): checks a post or all published posts in
  steps, with a quality score and rules grouped by what to do first
  (blocking, recommended fix, editorial review). It reads every JSON-LD block
  on the page, including the ones from Yoast SEO, other plugins and the
  theme, and reports duplicates and conflicts.
* **Repair:** proposals for some problems (for example several H1 headings,
  heading levels); changes to post content always show a preview first.
* **Site-level screens** (read only): Knowledge graph (orphan entities,
  missing Wikidata links, possible duplicates), Site audit (AI bots in
  robots.txt, llms.txt structure) and Facts (fact registry).
* **Site Organization** (AEG → Organization): publisher and website name,
  logo and profiles. Empty fields take the values from Yoast SEO or
  WordPress.
* **Works with SEO plugins.** The article description is taken from Yoast SEO,
  Rank Math, SEOPress, The SEO Framework or Simple SEO Meta Tags when one of
  them is active.

= Built-in entities =

Besides your Site Dictionary, AEG knows 16 entities on every site:
countries and cities (Belarus, Russia, Ukraine, Minsk, Moscow, Kyiv, Minsk
Region), NATO, the UN, the defence ministries and armed forces of Belarus,
Russia and Ukraine, and two people. They have Wikidata links. A Site
Dictionary entry with the same name takes priority: every field you fill
replaces the built-in value. To stop using a built-in entity on your
site, set its status to "Deprecated" in AEG → Entities (the status is kept
when posts are searched again and cannot be changed back); to leave it
out of one post only, choose
"do not link to this post" in the AEG box of that post.

A name written in capitals only (UN, NATO) is found in capitals only. Add
other spellings ("Nato") as variants in the Site Dictionary.

= Languages =

The interface is in English and Russian (ru_RU). A translation template
(languages/aeg-ai-entity-graph.pot) is included.

= Feedback =

Bug reports and suggestions are very welcome: please open an issue at
https://github.com/myslonim/aeg-for-wordpress/issues and include your
WordPress and PHP versions, the SEO plugin you use and the address of the
page concerned.

== Installation ==

1. Make a backup of the site database.
2. In WordPress go to Plugins → Add New → Upload Plugin, choose the ZIP file
   and click Install Now, then Activate.
3. Open AEG → Organization and check the publisher name, website name and
   logo.
4. Open AEG → Dictionary and add the main people, organizations and places
   of your site (or start with what AEG finds by itself).
5. Open any post: the AEG box shows the found entities and a short check
   result. AEG → Validator checks all published posts.
6. Check a few pages with the Schema.org validator (validator.schema.org) and
   Google Rich Results Test.

To update, upload the new ZIP the same way and choose "Replace current with
uploaded". Your data is kept.

= Moving from "AEG for WordPress" (1.0.0-rc1 and earlier) =

Since 1.0.0-rc2 the plugin is called "AEG — AI Entity Graph" and lives in the
folder aeg-ai-entity-graph (WordPress.org does not allow the word "wordpress"
in a plugin slug). WordPress shows it as a new plugin next to the old
"AEG for WordPress". All data is shared and kept.

1. Make a backup of the site database.
2. Upload the new ZIP and click Activate. The new copy turns the old one off
   by itself; the two never run together.
3. Delete the old "AEG for WordPress" from the Plugins screen, or delete the
   folder wp-content/plugins/aeg-for-wordpress. While the new copy is active,
   deleting the old one does not remove any data. A notice reminds you until
   the old folder is gone.

= Requirements =

* WordPress 6.8 or newer.
* PHP 8.2 or newer. On older PHP the plugin does not start and shows a
  notice instead of breaking the site.
* MySQL 8.0+ or MariaDB 10.6+.

== Frequently Asked Questions ==

= Can I use AEG together with Yoast SEO or another SEO plugin? =

Yes. AEG adds its own JSON-LD block and does not switch other plugins off.
If Yoast SEO (or the theme) also prints an Article for the same page, the
Validator reports it (rule AEG-SCHEMA-012). Decide which plugin should
describe the article and turn the article type off in the other one.

= Does AEG change my posts? =

Not by itself. Post content is changed only when you confirm a repair after
its preview. Entity detection and the markup do not touch the post text.

= What happens when I deactivate or delete the plugin? =

Deactivation keeps all AEG data. Deleting the plugin removes all of it: AEG
tables, settings, post meta, caches and log files.

= Where are the logs? =

In wp-content/uploads/aeg-logs/, protected from direct access, file names
are random. Only errors are written by default.

== Known limitations ==

* Tested on PHP 8.5 and WordPress 7.1. PHP 8.2–8.4 is checked for syntax
  only; WordPress 6.8–7.0 is declared but not tested.
* Word forms are generated for Cyrillic (Russian) names only. Names in
  other languages, abbreviations and words with digits are found only in
  the spelling given in the Site Dictionary (any letter case); add other
  forms as dictionary variants.
* Batch Repair has no automatic rule that can be applied yet, so a dry run
  ends with "nothing to apply".
* Check results are written to the AEG log at error level and without the
  post number; this will change in a later version.
* Single sites only; multisite has not been tested.

== Changelog ==

= 1.0.0-rc2 - 2026-12-04 =
* Change: the plugin is now called "AEG — AI Entity Graph" and lives in the
  folder aeg-ai-entity-graph; the text domain is aeg-ai-entity-graph. All data
  is kept. See "Moving from AEG for WordPress" under Installation.
* Change: the code is checked automatically with PHPCS (WordPress security,
  database and translation rules), PHP 8.2+ compatibility rules, Plugin Check
  and unit tests on PHP 8.2–8.5. Findings were fixed or marked as justified
  exceptions with the reason.
* Fix: stricter reading of numbers and texts sent to the admin screens,
  translator comments for strings with placeholders, wp_strip_all_tags() and
  wp_parse_url() instead of the PHP functions.

= 1.0.0-rc1 - 2026-12-04 =
* Fix: the markup is rebuilt when any plugin is activated or deactivated.
  AEG takes the article description from the active SEO plugin, and before
  this the cached markup kept the old description for up to a day.
* Change: the explanations and repair hints of the newer checks have an
  English source text and can be translated; the Russian translation is
  unchanged.
* Checked: with Rank Math SEO the article address follows its primary
  category without extra code.

= 1.0.0-beta4 - 2026-12-04 =
* New: the built-in entities (16, see "Built-in entities") all have
  Wikidata links. The built-in people no longer carry a job title, which
  goes out of date; set it in the Site Dictionary.
* Fix: a name written in capitals only (UN, NATO) is found in capitals
  only, for every entity type. Before, "UN" matched the word "un" in a
  French or Spanish text.
* Fix: the summary of "Find entities in all posts" counts the links
  stored, not the entities found. Excluded and merged entities made the
  numbers too high.
* Fix: renaming a Site Dictionary entry keeps the former name as a
  variant, so posts that use it stay linked.
* Fix: the "Single H1" repair counts the H1 the theme prints as the post
  title. When the theme shows one, every H1 of the post text becomes H2
  (block editor headings included). The repair needs post revisions, so
  it can be undone on the Revisions screen.

= 1.0.0-beta3 - 2026-12-02 =
* Fix: with the category in the permalink structure and several
  categories per post, the article url and @id now use the primary
  category chosen in Yoast SEO, as visitors see it. Before, a post saved
  in the admin (or found by "Find entities in all posts") got the
  category with the lowest ID. Without Yoast SEO, or for posts with one
  category, nothing changes. The cached markup of all posts is rebuilt
  after the update.

= 1.0.0-beta2 - 2026-12-01 =
* Fix: FAQPage now holds every question of an FAQ section in which each
  question sits in its own nested <section>. Before, only the first
  question reached the markup. The cached markup of all posts is rebuilt
  after the update.

= 1.0.0-beta1 - 2026-11-30 =
* First public beta. The plugin code is the same as in 1.0.0-beta1-rc1;
  only the version number, readme.txt and the package contents changed.

= 1.0.0-beta1-rc1 - 2026-11-21 =
* First release candidate of beta 1: feature freeze, full Russian
  interface and translation template, security review and Plugin Check,
  plugin lifecycle test (activation, deactivation, update, uninstall).
* Tested on eight live sites, 2026-11-21 – 2026-11-28: markup unchanged
  after the update, no new errors.

= 1.0.0-alpha22 – alpha29 =
* Site Dictionary, Site Organization, pages, FAQ, article types,
  entity search in all posts, Knowledge graph, Site audit and Facts
  screens, many new checks.

Release notes: https://github.com/myslonim/aeg-for-wordpress/releases
