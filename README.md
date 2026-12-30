# TWT AEO Ultimate

**Answer Engine Optimization for WordPress.** Get your site cited by ChatGPT, Gemini, Claude, Perplexity and Google AI Overviews, and measure whether it actually is.

[![WordPress plugin version](https://img.shields.io/wordpress/plugin/v/twt-aeo-ultimate?label=WordPress.org)](https://wordpress.org/plugins/twt-aeo-ultimate/)
[![Tested up to](https://img.shields.io/wordpress/plugin/tested/twt-aeo-ultimate)](https://wordpress.org/plugins/twt-aeo-ultimate/)
[![License: GPL v2 or later](https://img.shields.io/badge/license-GPLv2%2B-blue)](LICENSE)

**Download:** [wordpress.org/plugins/twt-aeo-ultimate](https://wordpress.org/plugins/twt-aeo-ultimate/) · **Docs:** [aeoultimate.com/docs/wordpress](https://aeoultimate.com/docs/wordpress/) · **Website:** [aeoultimate.com](https://aeoultimate.com/)

AEO Ultimate makes a WordPress site readable, trustworthy and citable for AI answer engines. It publishes connected @graph JSON-LD schema, clear publisher and author identity (E-E-A-T) and AI-agent discovery files such as llms.txt, runs alongside Yoast SEO, Rank Math or AIOSEO without duplicating their output, and shows you which answers your site is missing.

## Built for SEO professionals

* **Free**: no license, no paid tier, no feature locked away.
* **Bring your own key**: AI features run on your own Anthropic, OpenAI, Google, Perplexity, xAI, Mistral, Meta, DeepSeek or Alibaba Qwen key. You pay the provider directly and choose the model. Prefer one key and one bill? Connect OpenRouter (new in 2.35) by pasting a key or with one click, and pick any model it carries, including free ones.
* **Bulk**: fill every missing alt text, social description and FAQ, Service or Contact schema across a site in one pass, and generate product schema for a whole catalogue.
* **Semi-automated**: the plugin detects what each page is, adds schema only where it is missing, and suggests the missing E-E-A-T details for you to apply. AI-powered bulk actions show the number of billed calls and ask first.
* **Modular**: 29 modules, each switched on or off on its own.

## Video tutorials

Short walkthroughs, one screen at a time, each with a written guide: E-E-A-T, Local Pack, AI Visibility, Social Graph, Schema Detector, AI Ready, the RAG Engine and Command Center. Since 2.30.7, screens that have one show a "?" beside their title that plays it in place (nothing loads from YouTube until you press Play). Watch them at [aeoultimate.com/docs/wordpress/tutorials](https://aeoultimate.com/docs/wordpress/tutorials/), or read the full [AEO Ultimate for WordPress documentation](https://aeoultimate.com/docs/wordpress/).

## What's in it

### Classic SEO basics and a writing check (new in 2.38)

With no SEO plugin installed, every page gets what a dedicated SEO plugin writes on install: full robots directives, a meta description and share tags even when nothing was filled in (built from the page's opening text, no AI key), image sizes and dates, Twitter labels, last-modified dates in the WordPress sitemap, attachment pages redirected, and the full basic schema graph. A Writing check in the editor's Finish this page panel scores readability, your focus phrase, and whether AI assistants can quote the page. Running alongside Yoast SEO, the schema goes into Yoast's graph instead of a second one, and AEO Ultimate only fills what Yoast leaves empty. Author links are read from the WordPress profile automatically.

### RAG Engine (new in 2.25)

AI answer engines cut the web into short passages and write their answers from the few that best match a question. The RAG Engine shows your site the way that process sees it, and works as a content gap finder: it finds the questions your customers search for that your pages don't answer, and the passage in your own documents that does.

* **Documents**: upload spec sheets, manuals, catalogs and FAQs (PDF, Word or text). They are read on your own server and the file is deleted once read. Tables in PDFs come out as real tables.
* **Search Placement**: the Google and Bing searches where you rank 4th to 15th that your documents answer and the ranking page does not. These are content gaps taken from your own ranking data. Searches you still rank for whose page is now in the Trash or unpublished are flagged with a one-click restore.
* **AI Citations**: questions where an AI engine left you out, beside the passages from your documents that answer them.
* **Next questions**: the follow-up questions the engines expect your buyers to ask next, checked against your pages and documents: the passage to publish where your documents answer them, and a list of what nothing on your site answers yet. Questions about your business itself (turnaround, warranty, shipping, reviews) are grouped by topic with the page that should answer them.
* **Laws, codes and safety data**: quoted word for word with their citation, and checked online for changes since your copy's date.
* **Chunk View**: any page split into the passages a retrieval index would hold, with the weak ones flagged.

Nothing is published for you: every suggestion comes with a Copy button and an Edit page link.

### AI Visibility (nine engines, plus Google AI Overviews data new in 2.40)

Asks nine AI engines (ChatGPT, Gemini, Claude, Perplexity, Grok, Le Chat, Muse by Meta AI, DeepSeek and Qwen) the questions your customers ask and shows, per engine, whether your site was cited, named without a link, or left out, and who was cited instead, or whether the engine cited no sources at all.

DeepSeek support is new: it works, and is still being tested. Most of DeepSeek's use is outside the US, led by Asia, with Russia and India near the top, and much of India searches in English. If your buyers are mostly in the US you can leave it off; if you sell internationally, especially into India, it is worth tracking.

Qwen, Alibaba's assistant, is new in 2.37 and still being tested. Its key comes from Alibaba Cloud Model Studio, from any region: the plugin finds the right one.

* **Google AI Overviews and AI Mode** (new in 2.40): Google's own figures from Search Console, beside the engine checks. See how many of your Google impressions are now inside AI answers and how many clicks they send, whether an AI appearance earns clicks as well as a normal result, which pages Google shows in AI answers (with each page's AEO Score), and which pages get search traffic but never appear in one. Google reports AI Overviews and AI Mode together and gives no queries for them; the data starts on 18 May 2026. Needs Search Console connected in Command Center.

* **Search location**: each run searches from a place: automatically your business address or store country, or any country, state and city you choose, so a Tampa shop is measured the way Tampa buyers see the answers. Engines whose APIs take a search location use it; the others are told where the user is.

* **Buyer personas**: ask a run as one of your buyers ("machine shop owner", "manufacturing engineer"). The persona reaches the engine as background about the user, the way the consumer apps personalise; the question is sent exactly as written. Type your own or have them suggested from your main pages.
* **Follow-up questions**: every answer comes back with the questions that engine expects the buyer to ask next.
* **Follow the conversation**: ask the engine its own top follow-up in the same conversation, one or two turns deep, and see whether you are still cited further into the buyer's research.
* **Service pages** (new in 2.41): tick the pages that sell a service and the questions are built around what each one sells and where ("Who offers drain cleaning in Tampa, FL?"). Run them on their own for a baseline on new pages.
* **Your own questions**: add the questions you want asked, one per line, and reword any built-in question. Both are kept when the list is rebuilt.
* **Is this you?** (new in 2.28.1): when an engine cites a listing that carries your name (your Shopify app, Clutch profile, plugin page or LinkedIn page), you are asked once whether it is yours. Yes counts it as you and re-scores your past runs for free; pages other sites wrote about you get their own slice instead of counting as competitors.
* **CSV export**: every question, answer, verdict and follow-up in one file, with the persona, the full answer text and pattern columns (brand and subject position, model numbers, places, hiring or how-to). Rows name the site and business type, so exports from many client sites stack into one sheet.

These are controlled simulations through the engines' APIs, not a copy of any one user's private chat history.

**AI Crawler Watch** logs which AI bots read your site and what they waste requests on, and **AI referral tracking** counts the visits that arrive from ChatGPT, Perplexity, Claude, Gemini and Copilot, with no cookies and no per-visitor data.

### Schema and entities

JSON-LD for Organization, Article, NewsArticle, Person, FAQPage, Service, Product, LocalBusiness, ContactPoint, Event, Review, AggregateRating and BreadcrumbList, added only where missing and woven into one connected `@graph`. A Knowledge Graph screen links your entities to Wikipedia and Wikidata, and the Schema Detector flags duplicate-schema conflicts between plugins and FAQ schema that no longer matches the visible FAQ on the page.

### AI crawlers and discovery

`llms.txt` and `llms-full.txt`, Markdown versions of every page at `/page.md` (with content negotiation and discovery links), Content-Signal headers, agent-discovery endpoints (Agent Skills Index, MCP and WebMCP, OAuth/OIDC discovery, RFC 9727 API catalog), an Open Knowledge Format bundle at `/okf/`, and per-bot blocking and rate limits for 30+ AI crawlers. Ordinary pages are only rate-limited for a crawler you give its own limit, so Googlebot and the AI search crawlers are never throttled by default (since 2.30.9). Bot View shows any page the way a no-JavaScript crawler sees it. llms.txt leaves out noindexed, password-protected and WooCommerce checkout pages.

### Google Reviews (new in 2.32)

See new Google reviews in WordPress and reply from your dashboard, even when Google's own emails go to someone else. A menu badge, Dashboard notices and email alerts to the addresses you choose show what is waiting. Draft with AI writes a reply for you to edit; nothing is posted until you click. Google reviews stay out of your site's schema.

Connect with Google links Search Console, Analytics and Business Profile in one click, with no Google Cloud project. A service account or your own Google Cloud app still works.

### SEO titles and descriptions (new in 2.43)

Every published page's SEO title and meta description in one searchable list on the AEO Dashboard, ready to edit, and passed on to Yoast SEO, Rank Math, SEOPress or All in One SEO. AI can draft them for the pages you tick or fill every empty one in one run on your own API key, with the number of calls shown first. Claude can also write the missing ones through the connector, up to 25 pages per approval, without using your key.

### Use with Claude (new in 2.30)

Ask Claude about your AI citations, AI crawler visits, Google indexing, schema, content gaps and your Google Analytics, Search Console and Bing Webmaster reports, and let it make fixes you approve. Switch the connector on under **Settings → MCPs** (off by default, administrators only): 27 read tools, seven ready-made analyses and 15 change tools behind a separate Allow changes switch. Every change is previewed first, applied only after you say yes, logged, and can be reverted. Connect Claude Code or Claude Desktop with the command shown on that tab, or Claude on the web and mobile through an [aeoultimate.app](https://app.aeoultimate.app) account (free for one site). Since 2.30.4 it also works on hosts that strip the Authorization header (common with PHP as CGI on cPanel). Since 2.30.5 Claude can read the Google Analytics, Search Console and Bing reports you have connected in Command Center, so it never needs to open those sites.

### WordPress Abilities (new in 2.27)

On WordPress 6.9+, the plugin registers five read-only abilities so an AI assistant you connect (for example through the WordPress MCP Adapter) can read your AI Visibility results, AI crawler activity, pages no AI crawler has visited, any page's AEO report and your RAG Engine content gaps. Administrators only. Answers are summaries: no visitor data, raw crawler requests, full AI answers, settings or keys are returned, and text written by outsiders (crawler URLs, AI-predicted questions) never goes out raw.

### WooCommerce

Product and ProductGroup schema with per-variant offers, identifiers, shipping and return policy; Google and Bing Merchant Center comparison; Smart Collections; promotions published as honest price specifications; bulk product alt text.

### And more

A "Finish this page" panel in the editor for the SEO title, meta description, share image, featured image and alt text (new in 2.34), AEO Score (your site graded 0 to 100), a Setup Wizard with one-click Autopilot, E-E-A-T scorecards, author boxes and hover cards, Open Graph and Twitter/X cards, Local SEO with a NAP audit, sitemaps and IndexNow, a Not Indexed report that also warns when Google stops crawling an indexed page (new in 2.29), Command Center (Search Console, GA4, Bing Webmaster, PageSpeed), Smart 404 Rescue, Funnel Audit, customer reviews, PR Bridge AI, and a Diagnostics screen that catches fatal errors.

## Requirements

| | Minimum |
|---|---|
| WordPress | 6.2 (tested up to 7.1) |
| PHP | 7.4 (8.0+ recommended) |
| WooCommerce | Optional, for the store features |

No build step: the plugin ships ready to run.

## Installation

1. In WordPress, go to **Plugins → Add New Plugin** and search for **TWT AEO Ultimate**, or upload the ZIP from [WordPress.org](https://wordpress.org/plugins/twt-aeo-ultimate/).
2. Activate it, then go to **Settings → Permalinks** and click **Save Changes** once so `/llms.txt` and the sitemap resolve.
3. Open **TWT AEO → Modules** (or the **Setup Wizard**) and switch on what your site needs.

Full setup guide: [aeoultimate.com/docs/getting-started](https://aeoultimate.com/docs/getting-started/).

## Privacy and external services

Nothing is sent anywhere until you configure a feature and use it. Uploaded documents are processed on your own server. Every outside service the plugin can contact, what it sends and the provider's terms are listed in [external-services.txt](external-services.txt).

## Changelog

See [changelog.txt](changelog.txt) for every release, or the [WordPress.org changelog](https://wordpress.org/plugins/twt-aeo-ultimate/#developers).

## Support

Questions and bug reports: the [WordPress.org support forum](https://wordpress.org/support/plugin/twt-aeo-ultimate/) or [GitHub issues](https://github.com/tampawebtech/twt-aeo-ultimate/issues).

## License

GPLv2 or later. Includes [smalot/pdfparser](https://github.com/smalot/pdfparser) (LGPL-3.0) for reading PDFs.

Made by [Tampa Web Technologies](https://tampawebtech.com/).
