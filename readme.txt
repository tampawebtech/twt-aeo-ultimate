=== TWT AEO Ultimate ===
Contributors: jadeslair
Tags: woocommerce, answer engine optimization, llms.txt, schema, ai citation
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.44.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Get cited by ChatGPT, Gemini, Perplexity and Google AI Overviews: connected schema, llms.txt, E-E-A-T, WooCommerce AEO and a RAG Engine.

== Description ==

**AEO Ultimate** makes your WordPress site readable, trustworthy and citable for AI answer engines (ChatGPT, Gemini, Claude, Perplexity and Google AI Overviews) and measures whether they actually cite you. It publishes connected @graph JSON-LD schema, clear publisher and author identity (E-E-A-T) and AI-agent discovery files such as llms.txt, and runs alongside your existing SEO plugin without duplicating what it already outputs.

**Built for SEO professionals.** Everything is free: no license, no paid tier, no feature locked away. AI features run on your own API keys (Anthropic, OpenAI, Google, Perplexity, xAI or Mistral), so you pay the provider directly and choose the model. Prefer one key and one bill? Connect OpenRouter instead, by pasting a key or with one click, and pick any model it offers. The work is bulk and semi-automated: fill every missing alt text, social description and FAQ, Service or Contact schema across a site in one pass, generate product schema for a whole catalogue, and let the plugin suggest the missing E-E-A-T details and apply them for you. AI-powered bulk actions show the number of billed calls and ask before running, so there are no surprise bills. Access & Roles lets an SEO manager or a client's marketing team use the tools without being a full administrator.

Fully modular: 31 features, each switched on or off on its own, so your site runs only what it needs.

= Video tutorials =

Short walkthroughs, one screen at a time, each with a written guide: E-E-A-T, Local Pack, AI Visibility, Social Graph, Schema Detector, AI Ready, the RAG Engine and Command Center. Screens that have one show a "?" beside their title that plays it right there (nothing loads from YouTube until you press Play). Watch them all at [aeoultimate.com/docs/wordpress/tutorials](https://aeoultimate.com/docs/wordpress/tutorials/), or read the full [AEO Ultimate for WordPress documentation](https://aeoultimate.com/docs/wordpress/).

= RAG Engine =

AI answer engines don't read your pages top to bottom. They cut the web into short passages, pull back the few that best match a question, and write their answer from those (retrieval-augmented generation). The RAG Engine shows your site the way that process sees it, and finds the answers your site is missing.

* **Documents**: upload the spec sheets, manuals, catalogs and FAQs your business already works from (PDF, Word or text). They are read on your own server and the file is deleted once read; only the searchable passages are kept. Tables in PDFs come out as real tables.
* **Search Placement**: the Google and Bing searches where you rank 4th to 15th that your documents answer and the ranking page does not, with the page to add the answer to. Searches you still rank for whose page is now in the Trash or unpublished are flagged with a one-click restore.
* **AI Citations**: questions from your AI Visibility runs where an engine left you out, beside the passages from your documents that answer them.
* **Next questions**: the follow-up questions the AI engines expect your buyers to ask next, checked against your pages and documents. Where your documents have the answer, you get the passage to publish; where nothing answers it yet, you get the content to write. Questions about your business itself (turnaround, warranty, shipping, reviews) are grouped by topic with the page that should answer them.
* **Laws, codes and safety data**: quoted word for word with their citation, and checked online for changes since your copy's date.
* **Chunk View**: any page split into the passages a retrieval index would hold, with the ones that fall apart on their own flagged.

Nothing is published for you: every suggestion comes with a Copy button and an Edit page link.

= AI Visibility =

Asks nine AI engines (ChatGPT, Gemini, Claude, Perplexity, Grok, Le Chat, Muse by Meta AI, DeepSeek and Qwen), plus Google AI Overviews and Google AI Mode, the questions your customers ask, on your own API keys, and shows per engine whether your site was cited, named without a link, or left out, and who was cited instead, or whether the engine cited no sources at all. Answers about your products are also checked against your real prices, stock and policies.

DeepSeek and Qwen are the newest engines and still being tested. DeepSeek is used mostly outside the US, so it matters most if you sell internationally; Qwen's key comes from Alibaba Cloud Model Studio, in any region.

* **Google AI Overviews and AI Mode** (new in 2.40): Google's own Search Console figures, beside the engine checks: how many of your Google impressions are inside AI answers, the clicks they send, which pages appear (with each page's AEO Score), and which get search traffic but never appear. Needs Search Console connected in Command Center.

* **Google AI Overviews and AI Mode, question by question** (new in 2.42): Search Console says which pages appear in Google's AI answers but not for which questions. With a DataForSEO account (your own login and API password, billed by DataForSEO at about $0.004 per question per engine), each tracked question is searched on Google from your location, and the AI answer's sources show whether you were cited. When Google shows no AI answer for a question, the check says so and is left out of the shares.
* **The plan your buyers are on**: free and paid accounts are answered by different models, and those cite different sources. Choose consumers or businesses, and each plan level is asked and reported on its own line, with the model behind it shown on screen.
* **Search location**: each run searches from your business address, your store country, or any country, state and city you choose, so a Tampa shop is measured the way Tampa buyers see the answers.
* **Buyer personas**: ask as one of your buyers ("machine shop owner", "manufacturing engineer"). The persona reaches the engine as background about the user, and the question is sent exactly as written. Type your own or have them suggested from your main pages.
* **Follow-up questions**: every answer comes back with the questions that engine expects the buyer to ask next.
* **Follow the conversation**: optionally ask the engine its own top follow-up, one or two turns deep, to see whether you are still cited further into the buyer's research.
* **Service pages**: tick the pages that sell a service and the questions are built around what each one sells and where ("Who offers drain cleaning in Tampa, FL?"). Run them on their own for a baseline.
* **Your own questions**: add the questions you want asked, one per line, and reword any built-in question.
* **Is this you?**: when an engine cites a listing with your name on it (your Shopify app, Clutch profile or LinkedIn page), you are asked once whether it is yours, and past runs are re-scored for free.
* **YouTube Questions** (beta, off by default): what people ask under your industry's videos, ready to track or answer.
* **CSV export**: every question, answer, verdict and follow-up in one file, with the persona and full answer text. Rows name the site, so exports from several client sites stack into one sheet.

These are controlled simulations through the engines' APIs, not a copy of any one user's private chat history: the consumer apps personalise and change daily, and a run is the closest reproducible measure.

= AEO Score & Setup =

The AEO Score grades your site from 0 to 100 and shows exactly where each point is lost, with every gap linked to its fix. The Setup Wizard gets you there in one click with Autopilot, in two steps with The Basics, or in five with Expert.

= WooCommerce AEO =

Built for stores: every commerce feature exists so an answer engine can quote your catalogue accurately.

* **Product Schema Engine**: every product publishes a connected Product or ProductGroup @graph with per-variant offers, identifiers (GTIN, MPN, SKU), images, reviews, shipping from your live zones, and your return policy.
* **Extension-Aware Pricing**: products from Bookings, Subscriptions, Bundles and similar extensions publish "From" prices or ranges, never a price their own page contradicts.
* **Product FAQs**: every FAQ source on a product page is assembled into one FAQPage node, with free and AI generators for the questions shoppers ask.
* **Products Dashboard**: walks your whole catalogue, names exactly what each product is missing, and generates schema in bulk.
* **Google and Bing Merchant Center**: compares your catalogue with what each engine lists, surfacing missing products, rejected items and price mismatches.
* **Smart Collections**: publishes "Starter Kit" or "Under $500" style categories as real Collections with structured data an assistant can quote.
* **Promotions & Price Rules**: quantity breaks and member prices published as honest price specifications, with coupon codes sent to Merchant Center.
* **AI Image Alt Text**: fills missing product image alt text in bulk.
* **Plays nicely**: WooCommerce's own Product schema is replaced only with your consent, and if AEO Ultimate for WooCommerce runs alongside, this plugin stands down so nothing publishes twice.

= Schema Markup & Structured Data =

The core engine detects the schema already on each page, classifies the page (homepage, service, article, location or product), and adds JSON-LD **only where it's missing**: Organization, Article, NewsArticle, Person, FAQPage, Service, Product, LocalBusiness, ContactPoint, Event, Review, AggregateRating and BreadcrumbList. Everything on a page is woven into one connected `@graph` (WebSite → Organization → WebPage, cross-referenced by `@id`), so AI crawlers read your site as one set of facts. The Knowledge Graph screen defines your entities and links them to Wikipedia and Wikidata, and duplicate-schema conflicts between plugins are flagged.

= AI Ready: llms.txt & Crawler Control =

`llms.txt` and `llms-full.txt`, Markdown content negotiation for AI agents, Content-Signal headers, agent-discovery endpoints (Agent Skills Index, MCP and WebMCP, OAuth/OIDC discovery, RFC 9727 API catalog, RFC 8288 Link headers), and per-bot blocking and rate limits for 20+ AI crawlers such as GPTBot, ClaudeBot, PerplexityBot and Google-Extended. You decide which AI systems may read, cite or train on your content. Where creating `/.well-known/` files needs server access the plugin doesn't have, you get copy-and-paste instructions.

* **Open Knowledge Format (OKF) bundle**: your site as a machine-readable knowledge directory at `/okf/`, on by default and linked from llms.txt.
* **Clean llms.txt**: pages set to noindex in your SEO plugin, password-protected pages and WooCommerce cart, checkout and account pages are left out. Switch llms.txt off if another plugin already serves it.
* **WordPress Abilities (WordPress 6.9+)**: ask your own AI assistant about your AEO data. It can read your AI Visibility results, AI crawler activity, pages no AI crawler has visited, any page's AEO report and your RAG Engine content gaps. Read-only and administrators only; nothing leaves your site unless you connect an AI tool yourself.

= Company & Author Identity (E-E-A-T) =

Organization JSON-LD (legal name, logo, contact points, sameAs), a clean `article:publisher` / `article:author` Open Graph split, a sitewide `fb:app_id` for Meta Domain Insights, and one-click import from Yoast or Rank Math. Author profiles output as Person schema with credentials, expertise, years of experience and social links, with an E-E-A-T scorecard for both authors and the company, optional author boxes and hover cards.

= Image SEO & Open Graph =

Alt text and Open Graph titles, descriptions and share images, generated from your content or with AI. One screen manages Open Graph and Twitter/X cards across every page. Bulk actions fill every missing description, alt text and FAQ, Service or Contact schema at once; AI-powered ones show the number of billed calls and ask first. Edit every page's SEO title and meta description in one list, or have AI write the missing ones.

= Local SEO =

LocalBusiness schema with a business-type picker, opening hours, service area and geo coordinates. A NAP (name, address, phone) audit against Google Knowledge Graph, Google Business Profile and Bing Maps, plus the directories your industry should be listed in.

= Sitemaps & Indexing =

A cached XML sitemap and a Google News sitemap, with IndexNow pinging Bing and other engines on publish. The **Not Indexed** report finds published pages missing from Google's index and flags likely causes, and warns about indexed pages Google has stopped crawling before they drop out.

= Command Center =

Google Search Console, Google Analytics 4 and Bing Webmaster Tools in one view, with Google PageSpeed audits (Lighthouse score and Core Web Vitals). AI Crawler Watch shows which AI bots read your site and what they waste requests on, and the plugin counts visits that arrive from ChatGPT, Perplexity, Claude, Gemini and Copilot, with no cookies and no per-visitor data. A traffic-leak scan finds high-traffic pages that lose mobile visitors to slow loads, and a content scan flags inline scripts, base64 images and other page-builder leftovers.

= Lead Attribution =

See which leads AI assistants sent you. Each form entry, email-link click and phone-link tap is tagged Confirmed (the visit came from an AI engine's link), Correlated (an AI assistant read the page just before a direct visit), Self-reported (the visitor named an AI tool in "How did you hear about us?"), Earlier AI visit or Possible (only an AI crawler read it just before), with the evidence. Works with Gravity Forms, Contact Form 7, WPForms, Forminator and HubSpot forms, and adds the result to your notification email. Off by default; it keeps the visitor's first and latest visit source in their own browser storage and stores no names, email or IP addresses.

= Use with Claude =

Ask Claude about your AI citations, AI crawler visits, Google indexing, schema, content gaps and your Google Analytics, Search Console and Bing Webmaster reports, and let it make fixes you approve, such as writing missing SEO titles and meta descriptions. Switch the connector on under Settings → MCPs (off by default, administrators only) and connect Claude Code or Claude Desktop with one command, or Claude on the web and mobile through an aeoultimate.app account (free for one site; more sites are a paid plan with a 14-day trial). Every change is previewed first, logged, and can be reverted.

= More Tools =

Google Reviews: see new Google reviews in WordPress, get alerts, and reply from your dashboard, with AI drafts you edit before sending. Connect with Google in one click, no Google Cloud project needed.

Customer reviews with AggregateRating and Review schema, a "Last Updated" freshness badge, PR Bridge AI for press releases, and an AI Prompt Rate Limiter to protect your API budget.

= External Services =

Optional AI features connect to Anthropic Claude, OpenAI, Google Gemini, Perplexity, xAI Grok, Mistral, Meta (Muse), DeepSeek and Alibaba Qwen using your own API keys, and to DataForSEO with your own login for the Google AI Overviews and AI Mode checks. Other optional integrations cover Google and Microsoft APIs, IndexNow and press-release services. Nothing is sent anywhere until you configure a feature and use it. See the FAQ for the full list with terms and privacy links, and the bundled external-services.txt for the complete inventory.

== Installation ==

= Automatic installation (recommended) =

1. In your WordPress dashboard, go to **Plugins → Add New Plugin**.
2. Search for **TWT AEO Ultimate**.
3. Click **Install Now**, then **Activate** once installation finishes.

You can also install from a downloaded ZIP: on the **Plugins → Add New Plugin** screen, click **Upload Plugin**, choose the `twt-aeo-ultimate.zip` file, then **Install Now** and **Activate**.

= Manual installation (FTP) =

1. Upload the entire `twt-aeo-ultimate` folder to your `/wp-content/plugins/` directory.
2. Activate the plugin via the **Plugins** screen in your WordPress dashboard.

= After activating =

1. Go to **TWT AEO → Modules** to review and enable the features you want.
2. Set up your publisher identity under **TWT AEO → E-E-A-T** (the **Company** tab).
3. Complete each author's E-E-A-T data on their profile under **Users → All Users**.
4. Configure bot visibility and access controls at **TWT AEO → AI Ready**.

**Important:** After activating, go to **Settings → Permalinks** and click **Save Changes** once. This flushes rewrite rules so the virtual routes for `/llms.txt`, `/llms-full.txt`, and `/aeo-sitemap.xml` resolve correctly.

== Frequently Asked Questions ==

= Does it work with Yoast SEO, Rank Math or AIOSEO? =
Yes. AEO Ultimate detects your SEO plugin and steps back from anything it already outputs, adding only what is missing: connected schema, author credentials, the publisher/author split, llms.txt and AI-crawler controls.

= Which schema types does it add? =
Organization, Article, NewsArticle, Person, FAQPage, Service, Product, LocalBusiness, ContactPoint, Event, Review, AggregateRating and BreadcrumbList, each only where it suits the page and isn't already there.

= Does it support llms.txt and AI crawlers? =
Yes. It serves `/llms.txt` and `/llms-full.txt`, Markdown versions of your pages for AI agents, and Content-Signal headers, and lets you block or rate-limit each of 20+ AI crawlers. Blocking a bot adds it to your robots.txt and refuses its requests. People and ordinary search engines such as Googlebot are never affected.

= What does the RAG Engine do with my documents? =
It reads them on your own server, keeps only the searchable passages, and deletes the uploaded file. Nothing is sent to an outside service unless you switch on AI labelling (then only the first few pages go to your chosen AI provider, once) or a law or code is checked online (then only its name, sections and date are sent, never its text). Deleting a document removes its passages too.

= Do I need API keys? =
No, not for the core: schema, llms.txt, crawler controls, sitemaps, E-E-A-T and the RAG Engine's document search all work without one. AI features (AI Visibility, AI writing, image analysis, AI document labels and the law check) use your own key for the provider you choose, and you pick the model under Settings → AI Models.

= Will it slow down my site? =
No. Schema, metadata and virtual files are cached, heavier work runs only when content or settings change, and the crawler rate limiter checks only known AI agents. Background work such as reading documents measures what your host can handle and pauses rather than overloading it.

= What is the OKF bundle? =
Google's Open Knowledge Format publishes your organization, products, categories, posts and policies as files AI systems can read. AEO Ultimate serves it at `/okf/` automatically.

= What are the system requirements? =
WordPress 6.2 or later and PHP 7.4 or later (8.0+ recommended). A PHP memory limit of 256MB is recommended for reading large PDFs.

= Does it include third-party code? =
Yes, one library: [smalot/pdfparser](https://github.com/smalot/pdfparser) 2.12.5, under the LGPL-3.0 licence (bundled with its licence in `includes/vendor/smalot-pdfparser`). It reads the text of PDFs you upload to the RAG Engine, on your own server.

= What external services does this plugin connect to? =
Only the ones you configure, and only when you trigger them:

* **Anthropic Claude**: AI writing and enrichment; RAG Engine document labels when you switch them on. [Terms](https://www.anthropic.com/legal/aup) | [Privacy](https://www.anthropic.com/legal/privacy)
* **OpenAI**: descriptions, OG images, image analysis; RAG Engine document labels when you switch them on. [Terms](https://openai.com/policies/terms-of-use) | [Privacy](https://openai.com/policies/privacy-policy)
* **Google Gemini**: descriptions, vision, grounded lookups, RAG Engine document labels and law check. [Terms](https://policies.google.com/terms) | [Privacy](https://policies.google.com/privacy)
* **OpenRouter**: one key for models from several vendors, used for writing and image descriptions when you choose it as the provider. Requests identify the plugin rather than your site, so your own address and name are not sent, and OpenRouter forwards your prompt to the model's own vendor. Not used for AI Visibility, which needs each engine's own web search and citations. [Terms](https://openrouter.ai/terms) | [Privacy](https://openrouter.ai/privacy)
* **Perplexity**: brand authority and gap research, AI Visibility checks, RAG Engine law check. [Terms](https://www.perplexity.ai/hub/legal/terms-of-service) | [Privacy](https://www.perplexity.ai/hub/legal/privacy-policy)
* **xAI Grok**: AI Visibility checks. [Terms](https://x.ai/legal/terms-of-service-enterprise) | [Privacy](https://x.ai/legal/privacy-policy)
* **Mistral (Le Chat)**: AI Visibility checks. [Terms](https://legal.mistral.ai/terms/commercial-terms-of-service) | [Privacy](https://legal.mistral.ai/terms/privacy-policy)
* **Meta (Muse, Meta Model API)**: AI Visibility checks. [Terms](https://ai.developer.meta.com/legal/terms-of-service) | [Privacy](https://www.facebook.com/privacy/policy/)
* **DeepSeek**: AI Visibility checks. [Terms](https://cdn.deepseek.com/policies/en-US/deepseek-open-platform-terms-of-service.html) | [Privacy](https://cdn.deepseek.com/policies/en-US/deepseek-privacy-policy.html)
* **Qwen (Alibaba Cloud Model Studio)**: AI Visibility checks. A key works only in its own region, so the first check may try several regions. [Terms](https://www.alibabacloud.com/help/en/legal/latest/alibaba-cloud-international-website-product-terms-of-service) | [Privacy](https://www.alibabacloud.com/help/en/legal/latest/alibaba-cloud-international-website-privacy-policy)
* **DataForSEO**: the Google AI Overviews and Google AI Mode checks in AI Visibility. Each question is sent with the place it is searched from and your site's language, on your own DataForSEO login, and DataForSEO bills your account per search. [Terms](https://dataforseo.com/terms-of-service) | [Privacy](https://dataforseo.com/privacy-policy)
* **Google APIs**: Search Console, Analytics, Knowledge Graph, Business Profile, Merchant Center. [Terms](https://policies.google.com/terms) | [Privacy](https://policies.google.com/privacy)
* **Connect with Google** (only when you click it): Tampa Web Technologies' sign-in service at api.aeoultimate.app keeps the encrypted Google connection and gives this site short-lived access tokens; reports still come straight from Google to your site. Your own Google Cloud app or a service account still works instead. [Terms](https://tampawebtech.com/plugin-terms/) | [Privacy](https://aeoultimate.com/privacy-policy/)
* **Microsoft / Bing APIs**: Webmaster Tools, Merchant Center, Maps Local Search. [Terms](https://www.microsoft.com/en-us/servicesagreement) | [Privacy](https://www.microsoft.com/en-us/privacy/privacystatement)
* **IndexNow**: URL submission on publish. [Terms & Privacy](https://www.indexnow.org/terms)
* **EIN Presswire**: press-release distribution. [Terms](https://www.einpresswire.com/legal/terms) | [Privacy](https://www.einpresswire.com/legal/privacy)
* **EasyPRwire**: press-release distribution. [Terms](https://easyprwire.com/terms-and-condition) | [Privacy](https://easyprwire.com/privacy-policy)
* **Claude connector** (off by default): answers the Claude app you connect; optionally relayed through Tampa Web Technologies' hosted connector at mcp.aeoultimate.app for Claude on the web and mobile. [Terms](https://www.anthropic.com/legal/consumer-terms) | [Privacy](https://www.anthropic.com/legal/privacy)
* **YouTube Data API** (YouTube Questions, off by default): your keywords, channels, country and language go to YouTube with your own API key, and public comments come back without names. Your keywords and negative keywords also go to your AI provider, so it can tell what fits. A few of your tracked questions and competitors' domains are searched for too. Comments that ask something or correct a video go to your AI provider to be summed up, with the videos' titles and descriptions, your business description, and titles and short extracts of your pages, unless you switch that off, and are then deleted; without AI they are deleted after 7 days. A transcript you paste goes to your AI provider and is not saved. Each run may also open the home page of sites AI answers cite instead of yours, once, to find their YouTube channel. [Terms](https://www.youtube.com/t/terms) | [Privacy](https://policies.google.com/privacy)
* **YouTube**: tutorial videos, only after you press Play in a screen's "?" panel (youtube-nocookie.com). [Terms](https://www.youtube.com/t/terms) | [Privacy](https://policies.google.com/privacy)
* **Tampa Web Technologies** (opt-in only): token-usage telemetry, the optional Pro Dashboard connection and the hosted Claude connector. [Terms](https://tampawebtech.com/plugin-terms/) | [Privacy](https://tampawebtech.com/plugin-privacy-policies/)

Each request sends only the data needed for that action, using your own API key. No site-visitor personal data is ever transmitted. The plugin also displays outbound links to industry directories and documentation sites; no data is sent to those. The complete inventory (every service that receives data, what it receives, and its terms and privacy policy, plus every linked site) ships in external-services.txt inside the plugin folder.

== Screenshots ==

1. **AEO Score**: Your site graded 0–100, with the site-wide breakdown of where points are lost, the site-setup checklist, your score over time, and a per-page status table below: every point named, every gap linked to its fix.
2. **AI Visibility (who gets cited instead)**: Ask nine AI engines (ChatGPT, Gemini, Claude, Perplexity, Grok, Le Chat, Muse, DeepSeek and Qwen) the questions your customers actually ask, then see per engine whether your site was cited, named without a link, or absent, and exactly which competitors were cited in your place. Shown here with one-click sample data, built from your own catalogue so you can see the board before a single API call is spent.
3. **AI Visibility (every question, every engine)**: The full grid: each question against each engine, with the verdict and an accuracy check against your real prices, stock levels and policies. Open any row to read what the engine said and which sources it leaned on.
4. **Command Center**: Real-time AI Crawler Watch monitor and bot traffic breakdown.
5. **AI Ready Configuration**: Per-bot rate limits and block toggles for 20+ AI agents.
6. **Company Profile Manager**: Brand identity fields and Meta Business integration.
7. **Author Profile Extensions**: Custom fields on the WordPress user profile for certifications and credentials.
8. **Schema Detector**: Auto-detects FAQ, Service, and Contact pages, fills in missing JSON-LD, and flags duplicate-schema conflicts.
9. **Image SEO**: Finds images missing alt text across your posts and pages and generates descriptive, AEO-friendly alt attributes.
10. **Modules Screen**: Enable or disable each feature independently.
11. **WooCommerce AEO**: Product schema with one-click sync to Google and Bing Merchant Center, integrity scoring, and rejection logs.
12. **Not Indexed**: Uses Google Search Console to surface published pages missing from Google's index and flags likely causes: thin content, high keyword density, and missing heading hierarchy. It also lists indexed pages Google hasn't crawled in 90 days or more, since pages left uncrawled for about 130 days are much more likely to be dropped.
13. **RAG Engine**: Setup status for your documents, your pages, Search Console, Bing and AI citation checks, and where each tab takes you: Documents, Chunk View, Search Placement and AI Citations.

== Changelog ==

= 2.44.0 =
* New: duplicate FAQ schema alert. With the FAQ Detector module on, an exclamation mark appears on TWT AEO and Schema Detector in the menu when a page publishes FAQ schema twice, for example from a schema plugin and a Custom HTML block. The FAQ tab shows where each copy comes from, and you can remove AEO Ultimate's copy, check again or ignore it.
* New: the Claude connector lists pages with duplicate FAQ schema, and warns before adding FAQ schema to a page that already has some.

= 2.43.1 =
* Fixed: FAQs built with WordPress Details blocks (click to open) are now read. Before, the page was reported as having no FAQ, or section titles that end in a question mark were used as the FAQ instead. With the FAQ Detector module on, FAQ schema the plugin wrote from those titles is corrected the next time you save the page. Schema you edited yourself is not changed.

= 2.43.0 =
* New: SEO titles and descriptions on the AEO Dashboard. Every published page in one searchable list, with its SEO title and meta description ready to edit. They are the same fields as in "Finish this page" in the editor, and they are passed on to Yoast SEO, Rank Math, SEOPress or All in One SEO.
* New: write titles and descriptions with AI in bulk. Tick pages to get drafts you check before saving, or fill every empty title and description on the site in one run. You see how many AI calls it will make on your own API key before it starts, and you can stop it at any time.
* New: ask Claude to do it. With the Claude connector on and changes allowed, Claude lists the pages without a title or description, writes them itself without using your API key, and saves up to 25 pages at a time after you approve the preview. A whole batch can be undone in one step.
* New: Lead Attribution shows "Possible AI" when only an AI crawler such as GPTBot read a page shortly before a direct visit to it. These are kept out of the AI lead total.
* Changed: the SEO title and meta description are open boxes in "Finish this page", with a character count, and are saved with the page.
* Changed: when your SEO plugin holds a different title or description, that one is shown first, because it is the one on your page.
* Fixed: a description you type yourself is no longer cut at 160 characters.
* Fixed: SEO titles that were saved but never shown: on the blog page and the WooCommerce shop page, titles with a hashtag, and titles saved before Yoast SEO or Rank Math was installed.
* Fixed: the Claude connector stopped with "Too many requests this hour" after 150 requests instead of 600.

= 2.42.0 =
* Fixed: with Rank Math active, pages could carry two sets of schema (two WebSite, WebPage or company entries). There is now one, Rank Math's, and AEO Ultimate only adds what it lacks.
* Fixed: author pages carried two profile entries in their schema with Yoast, and posts named their author twice in share tags with Rank Math. There is now one of each.
* New: Update Notes. When a fact on a page changes, add one dated sentence. Visitors see it on the page, AI assistants see it in the Markdown version, and the page's modified date follows it.
* New: Stale claims. List the old wording a note replaces, such as "$49 a month", and the plugin finds every other page, FAQ, description and share text that still says it. The old wording is never published, and the check runs on your own server. See it on the E-E-A-T screen.
* New: Conflicting prices. When a product or plan has one price on one page and another elsewhere, the plugin asks which is correct, then lists every place to fix. WooCommerce and Easy Digital Downloads prices are compared too. No AI needed.
* New (beta, off by default): YouTube Questions. It reads public comments on videos in your industry, and on your competitors' channels, with your own free YouTube API key. AI sums up similar comments as questions, shows what commenters say a video left out or got wrong, and the comments are deleted. Videos that AI answers cite are read first, and you can paste a video's transcript to check what it really says. Find it in AI Visibility, under Questions. Track a question, make a content brief, draft an answer from your own pages, or copy a ready prompt into your own AI program, and add negative keywords to keep unwanted subjects out. Works best for trades, repair and how-to businesses.
* New: llms.txt can also be published as a web page, /llms.html, which doubles as an HTML sitemap. Choose "Publish as" on the AI Ready screen.
* New: Google AI Overviews and Google AI Mode join AI Visibility as engines. Google has no API for its AI answers, so these two read Google's results through DataForSEO on your own DataForSEO account: add your DataForSEO login and API password under Settings and each question is searched on Google from your location. The sources Google's AI answer lists are the citations, so you see question by question whether Google's AI cited you, named you or left you out, and who it cited instead. Search Console only reports this by page.
* When Google shows no AI answer for a question, the check says "Google showed no AI Overview for this question" and is left out of the shares, like an unavailable check, never counted against you. It still counts toward the daily check cap, because the search was made and billed.
* Each search costs about $0.004 per question per engine, billed by DataForSEO. The live search is used, not DataForSEO's cheaper queue, which can take most of an hour to answer.
* New: ask ChatGPT, Claude, Gemini or Perplexity through DataForSEO instead of your own key, chosen per engine. The page says which model DataForSEO will answer with before you spend anything.
* New: Google's results page for each question, kept from the same AI Overviews search at no extra cost: where you rank, the featured snippet, the local pack and People Also Ask, with one click to add a question to your own list.
* New: monthly Google searches for your tracked questions, and the AI answers in DataForSEO's own collection that already cite your site.
* Changed: the AI Visibility page is split into Results, Setup and Traffic & Google tabs.
* New: Lead Attribution can send each lead's AI source into your forms and CRM. Gravity Forms gets it as entry properties and merge tags, WPForms through hidden fields and smart tags, and HubSpot forms through hidden fields.
* Security: saved keys are no longer printed back into settings pages; you see only the last four characters. The agency key, Local Pack keys and Merchant Center secrets and tokens are now encrypted in the database, including ones already saved.
* New: a "Remove saved key" checkbox beside each saved key on Settings and in Local Pack.
* Changed: Access & Roles is now a tab of Settings. Old links still work.
* Fixed: saving Local Pack's NAP Audit or Output Settings tab erased the Business Profile (name, phone, address, hours). If you have saved either tab before, please check your profile.
* Fixed: without WooCommerce active, the Setup Wizard, IndexNow settings and Command Center's refresh stopped on a half-drawn page after saving.
* Fixed: the Open Knowledge File switch did nothing, and saving AI Ready turned it back on. Switching off the agent skills index on the Dashboard now removes its file too.
* Fixed: drafting or summarizing a Smart Collection with AI caused a fatal error.
* Fixed: Merchant Center sign-in errors were never shown.
* Fixed: links to a screen whose module is off now open Modules instead of an error page, and old Chunk View and Documents links open the RAG Engine.
* Improved: deactivating cancels every scheduled task and removes the plugin's files in /.well-known/ and its URL rules. Reactivating restores the tasks, files and URLs.
* Improved: deleting the plugin now removes all its settings, saved keys, tables, logs and customer reviews. Earlier versions left some behind. Hubs are kept, because they are pages you wrote.

= 2.41.0 =
* New: Service page questions in AI Visibility. The plugin finds your service pages, you tick the ones to ask about, and it builds the questions a buyer asks before hiring anyone: who is best, who offers it, what it costs.
* New: local businesses are asked about where they work ("How much does drain cleaning cost in Tampa, FL?"), from your Local Pack address, and a page about one town can name its own. Leave the place empty if you sell everywhere.
* New: "What to ask" on the Run card. "Service pages only" gives a baseline on new pages without paying to ask everything else. These runs are compared with each other, never with full runs.
* Sites with a saved allocation start at 0 questions per service page, so updating does not make your runs bigger.

= 2.40.1 =
* Changed: Command Center's AI Search panel on the Search Console tab now shows live AI Overviews and AI Mode figures (AI impressions, their share of all impressions, AI clicks, AI click-through next to all search, and the top pages in AI answers), with a short note explaining each column and a link to the full breakdown in AI Visibility. It used to say Google did not offer this data yet.

= 2.40.0 =
* New: Google AI Overviews & AI Mode on the AI Visibility page. Google opened this data to the Search Console API on December 9, 2026, and AEO Ultimate now shows it: AI impressions and clicks, what share of your Google impressions are now inside AI answers, whether an AI appearance earns clicks as well as a normal result, a daily trend, the pages Google shows in AI answers with their AEO Score, and the pages that get search traffic but never appear in an AI answer.
* New: get_ai_overviews_performance for AI assistants connected to AEO Ultimate.
* Google reports AI Overviews and AI Mode together, gives no search queries for them, and has the data from May 18, 2026.

= 2.39.0 =
* New: Modified-date check. AEO Ultimate now records when each page's text last changed meaningfully, and flags pages whose WordPress "modified" date runs 30 or more days ahead of it. Google's December 2026 rater guidelines rate dates that make old content look new as Low or Lowest. Shown in the AEO Score and as a Not Indexed issue.
* Changed: this plugin's own dates now follow the last meaningful change instead of every save: schema dateModified, sitemap lastmod, article:modified_time, the AI-ready markdown and the Last Updated badge. A typo fix no longer makes a page look updated. Products are unaffected.
* New: Answer position check. Measures how many words come before the first passage that answers the page's title, and flags answers buried below 250 words or behind stock openers like "In this article we will explore". Shown in the AEO Score with the passage it treated as the answer.
* New: "Count my last save as a meaningful update" in the Finish this page panel. Small edits that matter, such as a corrected figure or a new safety note, can move the update date. One click undoes it.
* New: the panel's writing check shows how far down the answer starts, live as you type.
* Changed: the AEO Score rubric is now version 2. Informational pages can score on the two new checks, so scores may shift.
* Tested up to WordPress 7.2.

= 2.38.2 =
* Code standards: two numbers in the Twitter label tags are now escaped the way Plugin Check asks. The tags themselves are unchanged.

= 2.38.1 =
* Fixed: since 2.38.0, sites running an SEO plugin could lose the WebSite, WebPage and Organization schema on pages with little other schema, such as the homepage or a download page, when that SEO plugin prints no schema of its own. The homepage could also print the business twice.
* Fixed: with Yoast SEO active but its schema switched off, in Yoast or by another plugin, every page now gets the basic schema graph.
* Fixed: a Person saved as custom schema on a post for the post's own author is merged into the author instead of appearing as a second person.

= 2.38.0 =
* New: the classic SEO basics, automatically, on sites with no SEO plugin. Every page gets full robots directives, a meta description and share tags even when nothing was filled in, image sizes and dates in the share tags, blog posts marked as articles, Twitter "Written by" and reading-time labels, last-modified dates in your WordPress sitemap, attachment pages sent to the post they belong to, and the full basic schema graph (WebSite, WebPage, Organization, breadcrumbs). The description is built from the page's opening text, with no AI key; generating one with AI replaces it.
* New: a Writing check in Finish this page, updated as you type, with no AI key. Readability (reading ease, sentence and paragraph length, subheadings, passive voice), your focus phrase (title, first paragraph, a subheading, description, URL) and checks for AI answers: a direct opening, question headings answered right under them, and paragraphs an assistant can quote on their own.
* Improved: running alongside Yoast SEO. Our schema now goes into Yoast's graph instead of a second one, so each entity appears once; the automatic description, share-image alt text, publisher and author links reach Yoast when it has none; robots.txt no longer lists the sitemap twice. Anything you set in Yoast still wins.
* Improved: author links (Facebook, X, LinkedIn, Instagram and more) are read from the WordPress profile automatically, so posts get article:author and the author's schema lists those profiles without any setup.
* Changed: Google-Extended now follows your search setting instead of training, because it also decides whether Gemini can read your pages to answer.
* Fixed: clearing Yoast's schema overrides on Schema Conflicts no longer wipes Yoast's title and description templates.
* Fixed: twitter:creator printed "@https://x.com/name" when the X link was a URL.
* Fixed: the homepage could publish the company several times; it is now one node.

= 2.37.0 =
* New: Qwen joins AI Visibility as the ninth engine. Add an Alibaba Cloud Model Studio key under Settings and each question is also asked of Qwen4 Max, Alibaba's flagship, with web search on and thinking off, the way the Qwen app answers by default. Qwen's sources are recorded like every other engine's, so you see whether it cited you, named you or left you out, and who it cited instead.
* Alibaba keys work only in the region they were made in, and most people do not know which that was. The first Qwen check tries each region in turn and remembers the one that accepted the key, so there is no region setting to get wrong.
* New: Qwen models through OpenRouter. Qwen3.8 Flash, Qwen3.7 Flash and Qwen4 Max are in the OpenRouter model list under Settings, AI Models, for titles, descriptions and alt text. Qwen3.7 Flash is the cheapest model there that reads images, at about a tenth of a cent per 100 items.
* Visits from chat.qwen.ai and the Qwen app now count as AI referrals, and "Qwen" in a "How did you hear about us?" answer counts toward Lead Attribution.
* Qwen support is new and still being tested against live keys.

= 2.36.1 =
* Changed: AI Visibility now asks Gemini 4 Hydrogen for Gemini, the model Google made the default across its products on 12 November, free and paid plans alike. It replaces Flash-Lite (free) and 3.8 Flash (paid), so Gemini is asked once per question instead of once per plan level, and Gemini's figures will step at this release. Every stored check records the model that answered it.
* Fixed: AI Visibility's out-of-quota Claude checks failed in 2.36.0, because Claude Haiku 4.5 refuses the reasoning setting those checks sent. It is no longer sent to that model.
* Gemini 4 Hydrogen can be chosen under Settings, AI Models, and Search-grounded calls on it fall back the same way as on Gemini 3 when a key's plan cannot ground.

= 2.36.0 =
* New: AI Visibility asks at the plan your buyers are actually on. A free ChatGPT account is answered by a different model from a Plus one, and a free account past its daily allowance drops to a smaller model again — and those answers cite different sources. Choose Consumers or Businesses under "Who are you answering for?" and each plan level is asked and reported on its own line.
* New: the share of your audience on each plan is yours to set, with a tick box to leave a level out altogether. One combined figure sits beside the per-plan lines, worked out from the percentages shown on screen so you can check the arithmetic yourself. It never replaces them.
* New: buyer personas carry their own audience. A homeowner and a distributor sit on different sides of that line, so each persona can be marked Consumer or Business and a run asked as that persona follows it.
* New: "Exactly what each plan asks for" lists the model and the reasoning setting behind every level, for all eight engines, so nothing about how a figure was measured is hidden.
* Changed: the models AI Visibility asks for ChatGPT and Gemini were out of date. ChatGPT now asks GPT-6 Luna, what free and Go accounts get; Gemini asks Flash-Lite, which is all an unpaid Google account has had since 9 October. Both engines' figures will step at this release. Every stored check records the model that answered it, so the change is visible in your CSV export.
* Changed: a plan level is only asked of an engine where it genuinely changes the request, so your daily check cap is not spent on two identical answers.

= 2.35.1 =
* Fixed: on a site whose only AI key was OpenRouter or Perplexity, switching "Auto-generate on save" on or off saved Claude as the AI provider, and every AI action then failed asking for a Claude key. The AI provider menu now saves whichever provider you pick.
* Fixed: "Generate all missing" ran with Claude on those sites and failed on every page. Bulk runs now use the provider you chose, or the one that holds a key.
* OpenRouter can now be chosen for product attribute extraction under Settings, AI Enrichment, and that menu's Inherit option names the provider it will really use.

= 2.35.0 =
* New: OpenRouter. One key, one bill, and your pick of models from Anthropic, OpenAI, Google, DeepSeek, Meta, Mistral, xAI and Perplexity. Paste the key into Settings, or press "Connect with OpenRouter", approve it there, and the key is filled in for you.
* Settings lists a short set of OpenRouter models with roughly what each one costs to write 100 titles or descriptions, from about a fifth of a cent, and says which ones can read images. Any other model OpenRouter carries can still be typed in by ID.
* Two of those options are free. They cost nothing, but OpenRouter limits free models per account, so they suit one page at a time rather than a bulk run across a site.
* OpenRouter writes SEO titles, meta descriptions, image alt text and the plugin's other AI copy. AI Visibility still talks to each engine directly, because a citation check needs that engine's own web search and sources.
* A direct key still wins. On a site holding both an Anthropic, OpenAI, Google or Perplexity key and an OpenRouter key, the direct one is used. OpenRouter requests identify the plugin rather than your site, so your own address and site name are not sent.

= 2.34.0 =
* New: "Finish this page" in the editor. One panel for everything a page needs before it goes out: the SEO title, the meta description, the share image, the featured image, and alt text on the images in the body. Each row says whether it is set and where the value comes from, and fills it by hand or with AI. It opens as a panel in the block editor, from the three-dot menu, and as a box in the classic editor.
* New: AI writes your SEO title. It is saved both to AEO Ultimate and to your SEO plugin's own title field, so you find it where you already look. On a site with no SEO plugin, AEO Ultimate publishes the title itself.
* The share image now falls back to the first image in the page content, after a share image you set and the featured image. A page with pictures in the body and no featured image used to share nothing at all.
* AI image descriptions now work on sites the public internet cannot reach, such as a local or staging site. The picture itself is sent to the AI provider instead of its web address, so the model can see it.
* Every AI action says what it will cost before it runs, and you can tell it to stop asking.
* Fixed: titles and descriptions written in SEOPress were never read, so a page that had both could be reported as missing them, and the AEO Score marked down for it.
* Fixed: AI features assumed Claude whether or not a Claude key was saved. On a site holding a different provider's key, every AI action failed with a message about models rather than about the missing key. Perplexity can now write titles and descriptions as well.

= 2.33.2 =
* Security fix: the MCP endpoint's get_page_content tool returned any post it could resolve from a URL, without checking whether that post was public. Draft, private and password-protected posts were all served in full, and because a post can be addressed as ?p=<id>, they could be found by walking through ID numbers. The tool now serves only published, non-password-protected content, and answers for anything else exactly as it does for a URL that matches nothing. Found during a review of the whole plugin after the 2.33.1 report.
* This only affected sites that had switched the MCP integration on under Settings - MCPs. It is off by default.

= 2.33.1 =
* Security fix: password-protected posts could be read by anyone through the AI knowledge bundle (/okf/) and llms-full.txt. A post password hides the normal page, but those two files were built from a query that checked only whether a post was published, so the full text went out to anyone who asked for it — including AI crawlers. Password-protected posts are now left out of both, as llms.txt and the Markdown twins already did. They are also left out of the XML sitemap, which no longer lists their URLs.
* The /okf/ and llms-full.txt caches are cleared when you update, so a copy saved before the fix is not served afterwards.
* Reported privately by kta1kri (https://github.com/kta1kri). Thank you.

= 2.33.0 =
* New: Company licenses. Add state or professional licenses on the Company page, with the number, issuer and a link to the official record. They go in your Organization schema on every page, on the same entity your SEO plugin uses, so AI tools can read them.
* Fix: on sites where Rank Math is set up as a company, the plugin now leaves the Organization schema to Rank Math instead of publishing a second one.

= 2.32.1 =
* Fix: Lead Attribution added its "AEO attribution" note to every Forminator email, including confirmations sent to visitors. The note now goes only to notifications addressed to fixed email addresses, such as the site owner's copy. It needs Forminator 1.57 or later; on older versions the note is left out.

= 2.32.0 =
* New: Google Reviews page. Connect your Google Business Profile to see new reviews in WordPress and reply from there, even when Google's own emails go to someone else. A menu badge and Dashboard notices show what is waiting, and email alerts go to the addresses you choose: every review, 3 stars or lower only, or none.
* New: Draft with AI writes a reply for you to edit. Nothing is posted until you click Post reply.
* New: Connect with Google. Connect Search Console, Analytics and Business Profile with one click instead of creating your own Google Cloud project. Your reports still come straight from Google to your site. A service account or your own Google Cloud app still works under Advanced. Google is still reviewing the app, so you may see its "hasn't verified this app" screen; click Advanced to continue.
* Google reviews stay out of your site's Review and AggregateRating schema, which still comes only from reviews collected on your own site.

= 2.31.0 =
* New: Lead Attribution module (Modules → Lead Attribution, off by default). Every form entry, email-link click and phone-link tap gets one tier: Confirmed AI (the visit came from ChatGPT, Gemini, Perplexity, Claude, Copilot, Meta AI or another engine's link), Correlated AI (an AI assistant fetched that page shortly before a direct visit landed on it), Self-reported AI (from a "How did you hear about us?" answer) or Earlier AI visit (the visitor's first visit came from an AI engine). Each lead is counted once, with the evidence.
* New: Lead Attribution reads Gravity Forms, Contact Form 7, WPForms, Forminator and HubSpot form entries when the form accepts them, and adds an "AEO attribution" line to the notification email sent to you (never to the visitor). Other forms are recorded when the visitor submits.
* Fixed: with most modules on, the TWT AEO menu that opens on hover was taller than the screen and its last items could not be reached. It now fits the window and scrolls.
* Fixed: AI Visibility counted an answer as naming you when it only said there is no recognized tool or business by your name.

= 2.30.9 =
* Fixed: with AI Ready's Rate Limiting on (the default), Googlebot and the AI crawlers (GPTBot, OAI-SearchBot, ClaudeBot, PerplexityBot and the rest) were turned away with "429 Too Many Requests" after 60 pages an hour from one address, which can slow Google's crawling and keep AI crawlers from reading your site. Ordinary pages are now limited only for a crawler you give its own per-bot limit; the global cap applies to the agent endpoints, as the screen says. Blocking a crawler works as before.
* Improved: AI Ready's Rate Limiting and Per-Bot Controls text says what each limit covers, and the per-bot boxes no longer show the global number as if it were set.

= 2.30.8 =
* Fixed: installing Yoast SEO or Rank Math removed the meta descriptions saved in AEO Ultimate. AEO Ultimate steps aside for them, but they had none of their own (Yoast) or used an automatic excerpt (Rank Math). Pages with no description typed in the SEO plugin now get the one saved here, through the SEO plugin's own tag, so there is still exactly one.
* Fixed: with Yoast SEO or Rank Math active, the share title, description and image chosen in Social Graph were replaced by the SEO plugin's automatic ones. They are now handed to the SEO plugin for any page where nothing is set in it.
* Fixed: AEO Ultimate stepped aside as soon as Rank Math was installed, but Rank Math writes no tags until its setup wizard is finished or skipped, so pages had no description or share tags at all in between.
* New: Schema Detector's Conflicts tab lists everything AEO Ultimate writes, which other plugin writes the same thing, and a switch for each, so every output can be given one owner.
* New: AI Visibility results list the directories and review sites the engines cited or named (Yelp, Angi, BBB, Google Business Profile and more), with sign-up links, and mark the ones you already have a profile on.
* New: Listing Copy Kit tab on Local Pack: your name, address, phone, hours, descriptions and profiles ready to copy into directory sign-up forms, plus website links tagged for the directory you are filling in.
* Changed: Local Pack's Apple listing link now points to Apple Business Connect, which replaced Apple Maps Connect.
* Improved: the meta description is no longer shown as a conflict when an SEO plugin is active, because AEO Ultimate does not write a second tag; the Social Graph notice now says what is handed over.

Older releases (2.30.7 and earlier) are listed in full in changelog.txt, bundled with the plugin and readable at [the plugin's developer page](https://wordpress.org/plugins/twt-aeo-ultimate/#developers).

== Upgrade Notice ==

= 2.44.0 =
Get an exclamation mark in the menu when a page publishes FAQ schema twice, with where each copy comes from. Needs the FAQ Detector module.

= 2.43.1 =
FAQs built with WordPress Details blocks are now read, so FAQ schema carries the questions visitors see on the page.

= 2.43.0 =
Edit every page's SEO title and meta description from one list on the AEO Dashboard, write the missing ones with AI in bulk, or ask Claude to do it. Also fixes saved titles that never showed and the Claude connector's hourly limit.

= 2.42.0 =
Important fix: saving Local Pack's NAP Audit or Output Settings tab no longer erases your business profile. More saved keys are encrypted. New: Update Notes, stale claim and price checks, Google AI Overviews in AI Visibility, YouTube Questions (beta).

= 2.41.0 =
AI Visibility can now ask about your service pages, by service and by town, and run them on their own for a baseline.

= 2.40.1 =
Command Center's AI Search panel now shows your live AI Overviews and AI Mode figures.

= 2.40.0 =
Adds Google's AI Overviews and AI Mode data from Search Console to the AI Visibility page.

= 2.39.0 =
Adds two checks from Google's December 2026 rater guidelines: modified dates that run ahead of the content, and answers buried below filler. Schema and sitemap dates now follow meaningful content changes.

= 2.38.2 =
Restores WebSite, WebPage and Organization schema that 2.38.0 could drop on sites running an SEO plugin that prints no schema.

= 2.38.1 =
Restores WebSite, WebPage and Organization schema that 2.38.0 could drop on sites running an SEO plugin that prints no schema.

= 2.38.0 =
The classic SEO basics on every page with no setup, a Writing check as you type, and a clean stack with Yoast: one schema graph, one description, nothing written twice.

= 2.37.0 =
Adds Qwen as a ninth AI Visibility engine on your own Alibaba Cloud key, from any region, and Qwen models to the OpenRouter list.

= 2.36.1 =
AI Visibility now asks Gemini 4 Hydrogen, Google's new default, for Gemini, so Gemini's figures will step. Also fixes out-of-quota Claude checks failing.

= 2.36.0 =
AI Visibility now asks at free, paid and out-of-quota plan levels and reports each on its own line. The ChatGPT and Gemini probe models are brought up to date, so those two engines' figures will step at this release.

= 2.35.1 =
Fixes AI features failing on sites whose only key is OpenRouter or Perplexity, and lets you choose OpenRouter in the AI provider menu. Update if you use OpenRouter.

= 2.35.0 =
New: OpenRouter. One key and one bill for models from Anthropic, OpenAI, Google, DeepSeek, Meta, Mistral, xAI and Perplexity, including free options. Connect it in one click or paste a key.

= 2.34.0 =
A new "Finish this page" panel in the editor for the SEO title, meta description, share image, featured image and image alt text. Also fixes AI features failing on sites whose saved key was not Claude, and SEOPress titles and descriptions never being read.

= 2.33.2 =
Security fix for the MCP endpoint, which could return draft, private and password-protected posts. Update now if you turned the MCP integration on.

= 2.33.1 =
Security fix: password-protected posts could be read by anyone through the /okf/ knowledge bundle and llms-full.txt. Please update now if you use post passwords.

= 2.33.0 =
New Company licenses: tell AI tools your company is licensed, with the number and a link to the official record. Also stops a duplicate Organization schema on Rank Math company sites.

= 2.32.1 =
Fixes Lead Attribution's note appearing in Forminator emails sent to visitors. It now goes only to the site owner's copy.

= 2.32.0 =
New Google Reviews page: see new reviews in WordPress, get alerts and reply from there. Plus Connect with Google: connect Search Console, Analytics and Business Profile without a Google Cloud project.

= 2.31.0 =
New Lead Attribution module shows which form leads, email clicks and phone taps AI assistants sent you. Also fixes the hover menu being cut off when most modules are on.

= 2.30.9 =
Stops the default rate limit from turning away Googlebot and AI crawlers after 60 pages an hour. Recommended for every site.

= 2.30.8 =
Fixes lost meta descriptions and share tags after installing Yoast SEO or Rank Math, adds a Conflicts tab table for giving each output one owner, the directories the AI engines used, and a Listing Copy Kit.

= 2.30.7 =
Video tutorials on eight screens, an llms.txt that leads with your main pages, AI input recommended in content signals, sharper RAG Engine passages, and Command Center fixes for Bing and Search Console.

= 2.30.5 =
Google Business links now save, the Claude connector can read Google Analytics, Search Console and Bing reports, and Local Pack keeps working next to plugins that replace WordPress's wp object.

= 2.30.4 =
The Claude connector now works on hosts that strip the Authorization header (common with PHP as CGI on cPanel).

= 2.30.3 =
Claude connector tool descriptions reworded for the Claude connector directory. No change to how the connector works.

= 2.30.2 =
Corrects the description of the Claude connector's undo tool.

= 2.30.1 =
Shows the connection key you need to connect Claude on the web and mobile.

= 2.30.0 =
Use your AEO data in Claude: an optional, admin-only connector with 36 tools and six ready-made analyses. Changes are off by default, always previewed first, logged and reversible.

= 2.29.0 =
Warns about indexed pages Google has stopped crawling before they drop out of the index, checks your whole site over time instead of only recent pages, and reports pages Google has forgotten.

= 2.28.1 =
AI Visibility now asks every engine you hold a key for, lets you add and reword questions, and asks "Is this you?" about cited listings that carry your name, re-scoring past runs for free.

= 2.28.0 =
Adds Muse (Meta AI) and DeepSeek to AI Visibility, a search location for each run, Markdown versions of your pages, and FAQ schema drift detection. RAG Engine matching is tighter and follow-ups about your business are grouped by topic.

= 2.27.0 =
Lets your own AI assistant read your AEO data through WordPress Abilities (WordPress 6.9+, read-only, administrators only), and keeps noindexed and checkout pages out of llms.txt.

= 2.26.0 =
Adds buyer personas, follow-up questions, conversation follow-through and CSV export to AI Visibility, and fixes Gemini answers being cut short. Gemini cited and named rates may rise after updating because full answers are now read.

= 2.25.0 =
Adds the RAG Engine: upload your documents and see which searches and AI answers they could win you. Also required before September 27, 2026 if you use Perplexity and are updating from 2.23.0 or earlier: Perplexity retires its Sonar API that day.

= 2.24.0 =
Required before September 27, 2026 if you use Perplexity: Perplexity retires its Sonar API that day, and older versions of this plugin will stop getting Perplexity answers. Also adds a model picker for Claude, OpenAI and Gemini, with support for GPT-6 and Gemini 3.x.

= 2.23.0 =
Fixes AI Visibility runs ignoring allocation changes once a question list was saved, and adds Chunk View (off by default): see how AI retrieval splits your pages into passages and which passages fall apart out of context.

= 2.22.0 =
AI Visibility now shows the exact passage where each engine named your company or brands, so you see how you were mentioned, not just that you were. Also fixes stored checks dropping owned-profile citation data; re-run a visibility run after updating.

= 2.21.0 =
New Bot View screen: see any page the way no-JS AI crawlers (GPTBot, ClaudeBot, PerplexityBot) see it: what schema is visible, what is JavaScript-locked, and what hidden script data could be promoted into server-rendered schema.

= 2.20.1 =
Recommended for all sites: fixes FAQ schema publishing headings as fake questions, unicode corruption in stored schema, and a robots.txt issue that could make Google reject indexing requests. Adds duplicate meta description detection with an inline AI fix.

= 2.20.0 =
Adds machine-readable trust signals for AI search: per-post content provenance (digitalSourceType), ProfilePage schema on author archives, AI-drafted contextual authority statements for authors, and correct per-language schema on WPML/Polylang sites.

= 2.19.0 =
Critical for WooCommerce stores connected to Google Merchant Center: Google retired the Content API on August 18, 2026, breaking all Merchant Center features; this release moves to the Merchant API. Also adds machine-recognizable author credentials and citation-board fixes.

= 2.17.0 =
Adds AI Visibility, a citation engine that asks ChatGPT, Gemini, Claude, Perplexity, Grok and Le Chat what shoppers ask and records whether you were cited, named or absent. Adds an OKF bundle at /okf/. Fixes an upgrade bug that left new default-on modules switched off.

= 2.12.1 =
Fixes a critical error on servers without the PHP libsodium extension, where storing or reading a saved key or token could take a page down. Also fixes a fatal error on the Not Indexed page. Recommended for all sites.

= 2.12.0 =
Fixes a PHP fatal error that could prevent the Author Entity (E-E-A-T) admin page from loading. Recommended for all sites using author profiles.

= 2.11.0 =
Adds the unified Knowledge Graph: pages that output multiple schema types now ship one connected `@graph` (a cross-referenced entity spine) instead of scattered JSON-LD blocks, with duplicate Organization output consolidated. Single-schema pages are unchanged.

= 2.10.0 =
Adds the Smart 404 Rescue module: self-healing internal links, hacker-probe filtering, and Gemini-grounded external-link detection that auto-creates 301s, all without a bloated 404 log table.

= 2.9.1 =
Adds Google's newly recommended merchant-listing fields (priceValidUntil, sale validFrom/validThrough, and product category) plus a one-click AI resolver for the official Google Product Category (CategoryCode) to WooCommerce Product schema.

= 2.9.0 =
Initial public release on WordPress.org.
